<?php

namespace App\Controller;

use App\Repository\EventRepository;
use App\Repository\MatchesRepository;
use App\Repository\ReservationRepository;
use App\Repository\TournoiRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Repository\UserRepository;
use App\Entity\Reservation;


use App\Entity\Team;
use App\Entity\Tournoi;
use Doctrine\ORM\EntityManagerInterface;
use App\Controller\TeamManagerCheckerController;
use App\Service\ApiFootballService;
use App\Service\ApiFootballService2;
use App\Service\ClubLogoService;
use App\Service\PlayerPhotoService;

use SebastianBergmann\Environment\Console;
use Symfony\Component\Security\Core\Security;
use App\Entity\Ranking;
use App\Entity\TeamRequest;
use App\Entity\User;
use Doctrine\ORM\EntityManager;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
final class FrontOfficeController extends AbstractController
{
    private $entityManager;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    #[Route('/front/dashboard/dash', name: 'app_front_office')]
    public function index(Security $security, EntityManagerInterface $em, ClubLogoService $clubLogoService): Response
    {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);

        // Matches: next future match & recent finished matches with real scores
        $allMatches = $em->getRepository(\App\Entity\Matches::class)->findBy([], ['matchTime' => 'ASC']);
        $now = new \DateTime();
        $nextMatch = null;
        $recentResults = [];
        $upcomingMatches = [];

        foreach ($allMatches as $match) {
            $matchTime = $match->getMatchTime();
            $status = strtolower((string) $match->getStatus());
            if ($matchTime && $matchTime > $now && $status !== 'finished') {
                if ($nextMatch === null) {
                    $nextMatch = $match;
                }
                $upcomingMatches[] = $match;
            } elseif ($status === 'finished' && $match->getScoreTeamA() !== null && $match->getScoreTeamB() !== null) {
                $recentResults[] = $match;
            }
        }
        $recentResults = array_reverse($recentResults);
        $recentResults = array_slice($recentResults, 0, 3);
        $upcomingMatches = array_slice($upcomingMatches, 0, 3);

        // Kickoff time as ISO 8601 in Africa/Tunis for the countdown
        $nextMatchIso = null;
        $mt = $nextMatch ? $nextMatch->getMatchTime() : null;
        if ($mt instanceof \DateTime) {
            $mt = clone $mt;
        }
        if ($mt instanceof \DateTimeInterface) {
            $nextMatchIso = $mt->setTimezone(new \DateTimeZone('Africa/Tunis'))->format('c');
        } else {
            $nextMatchIso = null;
        }

        // Rankings sorted by points DESC
        $rankings = $em->getRepository(Ranking::class)->findBy([], ['points' => 'DESC']);

        // Real non-deleted products
        $products = $em->getRepository(\App\Entity\Product::class)->findAll();

        $logoMatches = $recentResults;
        if ($nextMatch !== null) {
            $logoMatches[] = $nextMatch;
        }
        $teamLogos = $clubLogoService->getLogosForMatches($logoMatches);
        foreach ($rankings as $rk) {
            $rkTeam = $rk->getTeam();
            if ($rkTeam && $rkTeam->getNom() && !isset($teamLogos[$rkTeam->getNom()])) {
                $local = $clubLogoService->findLocalLogo($rkTeam->getNom());
                if ($local !== null) {
                    $teamLogos[$rkTeam->getNom()] = $local;
                } elseif ($rkTeam->getLogoPath()) {
                    $parts = explode('/', str_replace('\\', '/', $rkTeam->getLogoPath()));
                    $teamLogos[$rkTeam->getNom()] = $this->generateUrl('app_image', ['subdirectory' => 'teams', 'filename' => end($parts)]);
                }
            }
        }

        return $this->render('front_office_dashboard/index.html.twig', [
            'controller_name' => 'FrontOfficeController',
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
            'nextMatch' => $nextMatch,
            'nextMatchIso' => $nextMatchIso,
            'rankings' => $rankings,
            'recentResults' => $recentResults,
            'upcomingMatches' => $upcomingMatches,
            'teamLogos' => $teamLogos,
            'products' => $products,
        ]);
    }

    #[Route('/front/dashboard/home1', name: 'app_home1')]
    public function home1(Security $security): Response
    {
        if (!$security->getUser()) {
            return $this->redirectToRoute('app_login');
        }

        return $this->redirectToRoute('app_front_office');
    }

    private function getTeamRequestsData(?User $user, EntityManagerInterface $em): array
    {
        if (!$user) {
            return ['teamRequests' => [], 'playerRequests' => []];
        }

        $team = $user->getTeam();

        // only users with ROLE_ORGANIZER see team requests
        $teamRequests = [];
        if ($this->isGranted('ROLE_ORGANIZER') && $team) {
            $teamRequests = $em->getRepository(TeamRequest::class)->findBy([
                'team' => $team,
                'status' => 'pending',
            ]);
        }

        // only users with ROLE_PLAYER see their own requests
        $playerRequests = [];
        if ($this->isGranted('ROLE_PLAYER')) {
            $playerRequests = $em->getRepository(TeamRequest::class)->findBy([
                'player' => $user,
                'status' => 'pending',
            ]);
        }

        return [
            'teamRequests' => $teamRequests,
            'playerRequests' => $playerRequests,
        ];
    }
    #[Route('/front/dashboard/team', name: 'app_team', methods: ['GET', 'POST'])]
    public function team(
        Request $request,
        Security $security,
        TeamManagerCheckerController $teamManagerChecker,
        ApiFootballService2 $api_football,
        ClubLogoService $clubLogoService,
        PlayerPhotoService $playerPhotoService,
        EntityManagerInterface $entityManager
    ): Response {
        /** @var User $user */
        $user = $security->getUser();
        if (!$user) {
            return $this->json(['error' => 'User not authenticated'], 401);
        }

        $data = $this->getTeamRequestsData($user, $entityManager);

        $team = $user->getTeam();
        $search = trim((string) $request->query->get('q', ''));
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = 12;
        $players = [];
        $teamsWithStatus = [];
        $topLeagues = [];
        $organizerTeams = [];
        $totalTeams = 0;
        $totalPages = 1;

        if ($request->isMethod('GET')) {
            if ($team) {
                $players = $this->entityManager->getRepository(User::class)->findBy([
                    'team' => $team,
                    'role' => 'player'
                ], ['position' => 'ASC']);
            }

            $teams = $this->entityManager->getRepository(Team::class)->findAll();

            // Paginated + searchable teams list for organizers
            $teamQb = $entityManager->getRepository(Team::class)->createQueryBuilder('tm')
                ->orderBy('tm.nom', 'ASC')
                ->addOrderBy('tm.id', 'DESC');

            if ($search !== '') {
                $teamQb->andWhere('LOWER(tm.nom) LIKE :q')
                    ->setParameter('q', '%' . mb_strtolower($search) . '%');
            }

            $countQb = clone $teamQb;
            $totalTeams = (int) $countQb
                ->select('COUNT(tm.id)')
                ->resetDQLPart('orderBy')
                ->getQuery()
                ->getSingleScalarResult();

            $totalPages = max(1, (int) ceil($totalTeams / $perPage));
            if ($page > $totalPages) {
                $page = $totalPages;
            }

            $organizerTeams = $teamQb
                ->setFirstResult(($page - 1) * $perPage)
                ->setMaxResults($perPage)
                ->getQuery()
                ->getResult();

            $season = (int) date('Y');
            try {
                $topLeagues = $api_football->getTop5Leagues($season);
            } catch (\Exception $e) {
                $topLeagues = [];
            }

            // Filter to only include teams with managers
            $teamsWithManagers = array_filter($teams, function ($t) use ($teamManagerChecker) {
                return $teamManagerChecker->hasTeamManager($t);
            });
            $teamsWithStatus = array_map(function ($t) use ($teamManagerChecker) {
                return [
                    'team' => $t,
                    'hasManager' => $teamManagerChecker->hasTeamManager($t)
                ];
            }, $teamsWithManagers);
        }
        if ($request->isMethod('POST')) {
            try {
                // 1. Fix form field names (Symfony converts hyphens to underscores)
                $data = [
                    'name' => $request->request->get('team_name'), // Match corrected name
                    'category' => $request->request->get('team_category'),
                    'players' => $request->request->get('team_players'),
                    'mode' => $request->request->get('team_mode'),
                ];

                // 2. Proper file handling
                $logoFile = $request->files->get('team_logo'); // Match corrected name

                // Debugging
                dump("Processed data:", $data);
                dump("Logo file:", $logoFile);

                // 3. Validation
                if (
                    empty($data['name']) || empty($data['category']) ||
                    empty($data['players']) || empty($data['mode'])
                ) {
                    throw new \Exception('All fields are required');
                }

                if (!is_numeric($data['players']) || $data['players'] < 1 || $data['players'] > 30) {
                    throw new \Exception('Number of players must be between 1 and 30');
                }

                // 4. Create team entity
                $team = new Team();
                $team->setNom($data['name']);
                $team->setCategorie($data['category']);
                $team->setNombreJoueurs((int) $data['players']);

                // 5. Correct game mode handling
                $team->setModeJeu($data['mode']); // Use direct value from form

                // 6. File upload handling
                if ($logoFile instanceof UploadedFile) {
                    $newFilename = $this->handleFileUpload($logoFile);
                    $team->setLogoPath($newFilename);
                }

                // 7. Persistence
                $entityManager->persist($team);
                $user->setTeam($team);
                $entityManager->flush();

                // 8. Response handling
                if ($request->isXmlHttpRequest()) {
                    return new JsonResponse([
                        'success' => true,
                        'redirectUrl' => $this->generateUrl('app_team')
                    ]);
                }

                return $this->redirectToRoute('app_team');

            } catch (\Exception $e) {
                // Error handling
                if ($request->isXmlHttpRequest()) {
                    return new JsonResponse([
                        'success' => false,
                        'error' => $e->getMessage()
                    ], 400);
                }

                $this->addFlash('error', $e->getMessage());
                return $this->redirectToRoute('app_team');
            }
        }

        $teamLogos = [];
        foreach (array_merge($organizerTeams, $teams ?? []) as $tmItem) {
            if ($tmItem instanceof Team && $tmItem->getNom()) {
                $local = $clubLogoService->findLocalLogo($tmItem->getNom());
                if ($local !== null) {
                    $teamLogos[$tmItem->getNom()] = $local;
                }
            }
        }

        $playerPhotos = [];
        foreach ($players as $pl) {
            if ($pl instanceof User && $pl->getId()) {
                $fn = trim((string) $pl->getFirstname());
                $ln = trim((string) $pl->getLastname());
                $full = ($fn !== '' && $ln !== '' && mb_strtolower($fn) === mb_strtolower($ln)) ? $fn : trim($fn . ' ' . $ln);
                $localPhoto = $full !== '' ? $playerPhotoService->findLocalPhoto($full) : null;
                if ($localPhoto !== null) {
                    $playerPhotos[$pl->getId()] = $localPhoto;
                } elseif ($pl->getProfilepicture()) {
                    $parts = explode('/', str_replace('\\', '/', $pl->getProfilepicture()));
                    $playerPhotos[$pl->getId()] = $this->generateUrl('app_image', [
                        'subdirectory' => 'players',
                        'filename' => end($parts),
                    ]);
                }
            }
        }

        return $this->render('front_office_dashboard/team.html.twig', [
            'teamsWithStatus' => $teamsWithStatus,
            'organizerTeams' => $organizerTeams,
            'teamLogos' => $teamLogos,
            'playerPhotos' => $playerPhotos,
            'totalTeams' => $totalTeams,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'search' => $search,
            'topLeagues' => $topLeagues,
            'players' => $players,
            'currentTeam' => $team,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    private function handleFileUpload($file)
    {
        // Generate a unique filename
        $newFilename = md5(uniqid()) . '.' . $file->guessExtension();
        $uploadDir = 'C:/xampp/htdocs/img/teams/';

        // Ensure the upload directory exists
        if (!file_exists($uploadDir)) {
            if (!mkdir($uploadDir, 0777, true)) {
                throw new \RuntimeException('Failed to create upload directory: ' . $uploadDir);
            }
        }

        // Move the file to the upload directory
        $file->move($uploadDir, $newFilename);
        return $newFilename;
    }
    #[Route('/front/dashboard/team/{id}', name: 'app_team_details')]
    public function team_details(int $id, Security $security, EntityManagerInterface $em): Response
    {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);

        return $this->render('front_office_dashboard/team-details.html.twig', [
            'team' => null, // TODO: Fetch team data from database
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    #[Route('/front/dashboard/history', name: 'app_history')]
    public function history(): Response
    {
        return $this->render('front_office_dashboard/history.html.twig');
    }

    #[Route('/front/dashboard/event', name: 'app_event')]
    public function event(): Response
    {
        return $this->render('front_office_dashboard/event.html.twig');
    }

    /* #[Route('/front/dashboard/event/{id}', name: 'app_event_details')]
     public function event_details(int $id): Response
     {
         return $this->render('front_office_dashboard/event-details.html.twig', [
             'event' => null // TODO: Fetch team data from database
         ]);
     }
    */

    #[Route('/front/dashboard/error', name: 'app_error')]
    public function error(): Response
    {
        return $this->render('front_office_dashboard/error.html.twig');
    }

    #[Route('/front/dashboard/match_schedule', name: 'app_match_schedule')]
    public function match_schedule(): Response
    {
        return $this->render('front_office_dashboard/match-schedule.html.twig');
    }

    #[Route('/front/dashboard/match_result', name: 'app_match_result')]
    public function match_result(): Response
    {
        return $this->render('front_office_dashboard/match-result.html.twig');
    }

    #[Route('/front/dashboard/gallery', name: 'app_gallery')]
    public function gallery(): Response
    {
        return $this->render('front_office_dashboard/gallery.html.twig');
    }

    #[Route('/front/dashboard/sponsored', name: 'app_sponsored')]
    public function sponsored(): Response
    {
        return $this->render('front_office_dashboard/sponsored.html.twig');
    }

    #[Route('/front/dashboard/awards', name: 'app_awards')]
    public function awards(): Response
    {
        return $this->render('front_office_dashboard/awards.html.twig');
    }

    #[Route('/front/dashboard/home2', name: 'app_home2')]
    public function home2(): Response
    {
        return $this->render('front_office_dashboard/index-two.html.twig');
    }

    #[Route('/front/dashboard/home3', name: 'app_home3')]
    public function home3(): Response
    {
        return $this->render('front_office_dashboard/index-three.html.twig');
    }

    #[Route('/front/dashboard/checkout', name: 'app_checkout')]
    public function checkout(
        Request $request,
        ManagerRegistry $doctrine,
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();
        $data = $this->getTeamRequestsData($user, $em);
        $session = $request->getSession();
        $cart = $session->get('cart', []);

        // Get cart items for the order summary
        $cartItems = [];
        $cartTotal = 0;

        $productRepo = $doctrine->getRepository(\App\Entity\Product::class);
        foreach ($cart as $productId => $quantity) {
            $product = $productRepo->find($productId);
            if ($product) {
                $cartItems[] = [
                    'product' => $product,
                    'quantity' => $quantity
                ];
                $cartTotal += $product->getPriceproduct() * $quantity;
            }
        }

        return $this->render('front_office_dashboard/checkout.html.twig', [
            'cart_items' => $cartItems,
            'cart_total' => $cartTotal,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    #[Route('/front/dashboard/checkout/process', name: 'app_shop_checkout_process', methods: ['POST'])]
    public function checkoutProcess(Request $request, ManagerRegistry $doctrine, \App\Service\EmailService $emailService = null): Response
    {
        $session = $request->getSession();
        $cart = $session->get('cart', []);

        if (empty($cart)) {
            $this->addFlash('error', 'Your cart is empty');
            return $this->redirectToRoute('app_shop');
        }

        // Get form data
        $homeAddress = $request->request->get('homeaddress');
        $phoneNum = $request->request->get('phonenum');
        $email = $request->request->get('email');
        $stripeToken = $request->request->get('stripeToken');

        // Validate form data
        if (empty($homeAddress) || empty($phoneNum) || empty($email)) {
            $this->addFlash('error', 'Please fill in all required fields');
            return $this->redirectToRoute('app_checkout');
        }

        // Process the order
        $entityManager = $doctrine->getManager();
        $productRepo = $doctrine->getRepository(\App\Entity\Product::class);
        $user = $this->getUser();


        // Calculate total amount
        $totalAmount = 0;
        foreach ($cart as $productId => $quantity) {
            $product = $productRepo->find($productId);
            if ($product) {
                $totalAmount += $product->getPriceproduct() * $quantity;

                // Create order record for each product
                $order = new \App\Entity\Order();

                // Set user if available
                if ($user) {
                    $order->setUser($user);
                }

                $order->setDate(new \DateTime());
                $order->setQuantityOrder($quantity);
                $order->setProduct($product);
                $order->setStatus('paid'); // Assuming payment is successful
                $order->setTotalAmount($product->getPriceproduct() * $quantity);
                $order->setPhone((int) $phoneNum);
                $order->setAddress($homeAddress);

                $entityManager->persist($order);
            }
        }

        $entityManager->flush();

        // Clear the cart after successful order
        $session->remove('cart');

        // Send confirmation email
        try {
            // Get the last created order to send the email
            $lastOrder = null;
            foreach ($entityManager->getRepository(\App\Entity\Order::class)->findBy(
                ['date' => new \DateTime()],
                ['id' => 'DESC'],
                1
            ) as $o) {
                $lastOrder = $o;
                break;
            }

            if ($lastOrder && $emailService) {
                // Send the order confirmation email using the injected service
                $emailService->sendOrderConfirmation($lastOrder, $email);
            } else {
                // Fallback to file-based email if no order is found or no email service
                $emailContent = "Thank you for your order!\n\n";
                $emailContent .= "Order Details:\n";
                $emailContent .= "Total Amount: $" . number_format($totalAmount, 2) . "\n";
                $emailContent .= "Delivery Address: $homeAddress\n";
                $emailContent .= "Phone Number: $phoneNum\n";

                // Save email to file instead of sending via SMTP
                $emailFilePath = $this->getParameter('kernel.project_dir') . '/var/emails/';
                if (!is_dir($emailFilePath)) {
                    mkdir($emailFilePath, 0777, true);
                }

                $filename = 'order_confirmation_' . time() . '_' . uniqid() . '.txt';
                file_put_contents($emailFilePath . $filename, $emailContent);
            }
        } catch (\Exception $e) {
            // Log email error but don't stop the order process
            $logDir = $this->getParameter('kernel.project_dir') . '/var/log';
            if (!is_dir($logDir)) {
                mkdir($logDir, 0777, true);
            }

            file_put_contents(
                $logDir . '/email_errors.log',
                date('Y-m-d H:i:s') . ' - Error sending email: ' . $e->getMessage() . "\n",
                FILE_APPEND
            );
        }

        $this->addFlash('success', 'Your order has been placed successfully!');
        return $this->redirectToRoute('app_shop_cart');
    }

    #[Route('/front/dashboard/cart', name: 'app_cart')]
    public function cart(EntityManagerInterface $entityManager, Security $security): Response
    { /** @var User $user */
        $user = $security->getUser();
        $data = $this->getTeamRequestsData($user, $entityManager);
        return $this->render('front_office_dashboard/cart.html.twig', [
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);


    }



    #[Route('/front/dashboard/score', name: 'app_score')]
    public function score(Request $request, EntityManagerInterface $entityManager, Security $security, ClubLogoService $clubLogoService): Response
    {
        /** @var User|null $user */
        $user = $security->getUser();
        $team = null;
        $leagueId = null;
        $rankings = [];
        $tournaments = [];
        $isOrganizer = false;

        $data = $this->getTeamRequestsData($user, $entityManager);

        if ($user instanceof User) {
            $role = strtolower((string) $user->getRole());
            $isOrganizer = ($role === 'organizer') || in_array('ROLE_ORGANIZER', $user->getRoles(), true);
            $team = $user->getTeam();

            if ($isOrganizer) {
                if ($team && $team->getId()) {
                    $teamNameNorm = mb_strtolower(trim((string) $team->getNom()));
                    $tournaments = $entityManager->getRepository(Tournoi::class)
                        ->createQueryBuilder('t')
                        ->where(
                            't.id IN (SELECT IDENTITY(m.tournoi) FROM App\Entity\Matches m WHERE LOWER(m.teamAName) = :teamName OR LOWER(m.teamBName) = :teamName)
                             OR t.id IN (SELECT IDENTITY(r2.tournoi) FROM App\Entity\Ranking r2 LEFT JOIN r2.team rt WHERE r2.team = :team OR LOWER(rt.nom) = :teamName)'
                        )
                        ->setParameter('team', $team)
                        ->setParameter('teamName', $teamNameNorm)
                        ->orderBy('t.nom', 'ASC')
                        ->getQuery()
                        ->getResult();
                } else {
                    $tournaments = $entityManager->getRepository(Tournoi::class)
                        ->createQueryBuilder('t')
                        ->orderBy('t.nom', 'ASC')
                        ->getQuery()
                        ->getResult();
                }

                $allowedIds = array_map(fn(Tournoi $t) => $t->getId(), $tournaments);
                $requestedLeagueId = $request->query->getInt('tournoi', 0);
                if ($requestedLeagueId > 0 && in_array($requestedLeagueId, $allowedIds, true)) {
                    $leagueId = $requestedLeagueId;
                } elseif (count($tournaments) > 0) {
                    $leagueId = $tournaments[0]->getId();
                }
            } elseif ($team && $team->getTournoi()) {
                $leagueId = $team->getTournoi()->getId();
            }

            if ($leagueId) {
                $rankings = $entityManager->getRepository(Ranking::class)
                    ->createQueryBuilder('r')
                    ->leftJoin('r.team', 't')
                    ->join('r.tournoi', 'tournament')
                    ->where('tournament.id = :leagueId')
                    ->setParameter('leagueId', $leagueId)
                    ->orderBy('r.points', 'DESC')
                    ->addOrderBy('r.goal_difference', 'DESC')
                    ->addOrderBy('r.position', 'ASC')
                    ->getQuery()
                    ->getResult();
            }
        }

        $teamLogos = [];
        foreach ($rankings as $rk) {
            $rkTeam = $rk->getTeam();
            if ($rkTeam && $rkTeam->getNom()) {
                $local = $clubLogoService->findLocalLogo($rkTeam->getNom());
                if ($local !== null) {
                    $teamLogos[$rkTeam->getNom()] = $local;
                } elseif ($rkTeam->getLogoPath()) {
                    $parts = explode('/', str_replace('\\', '/', $rkTeam->getLogoPath()));
                    $teamLogos[$rkTeam->getNom()] = $this->generateUrl('app_image', ['subdirectory' => 'teams', 'filename' => end($parts)]);
                }
            }
        }

        return $this->render('front_office_dashboard/score.html.twig', [
            'rankings' => $rankings,
            'teamLogos' => $teamLogos,
            'userTeam' => $team,
            'currentLeagueId' => $leagueId,
            'tournaments' => $tournaments,
            'isOrganizer' => $isOrganizer,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    #[Route('/front/dashboard/player/{id}', name: 'app_player_details')]
    public function playerDetails(int $id, Security $security, EntityManagerInterface $em, PlayerPhotoService $playerPhotoService): Response
    {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);

        $player = $this->entityManager->getRepository(User::class)->find($id);
        $playerPhoto = null;
        if ($player instanceof User) {
            $fn = trim((string) $player->getFirstname());
            $ln = trim((string) $player->getLastname());
            $full = ($fn !== '' && $ln !== '' && mb_strtolower($fn) === mb_strtolower($ln)) ? $fn : trim($fn . ' ' . $ln);
            $playerPhoto = $full !== '' ? $playerPhotoService->findLocalPhoto($full) : null;
            if ($playerPhoto === null && $player->getProfilepicture()) {
                $parts = explode('/', str_replace('\\', '/', $player->getProfilepicture()));
                $playerPhoto = $this->generateUrl('app_image', [
                    'subdirectory' => 'players',
                    'filename' => end($parts),
                ]);
            }
        }

        return $this->render('front_office_dashboard/player-details.html.twig', [
            'player' => $player,
            'playerPhoto' => $playerPhoto,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    #[Route('/front/dashboard/category/{id}', name: 'app_category_details')]
    public function categoryDetails(int $id): Response
    {
        return $this->render('front_office_dashboard/category-details.html.twig', [
            'category' => null // TODO: Fetch category data from database
        ]);
    }

    #[Route('/front/dashboard/blog', name: 'app_blog_front')]
    public function blog(): Response
    {
        return $this->render('front_office_dashboard/blog.html.twig');
    }

    #[Route('/front/dashboard/blog/{id}', name: 'app_blog_front_details')]
    public function blogDetails(int $id): Response
    {
        return $this->render('front_office_dashboard/blog-details.html.twig', [
            'blog' => null // TODO: Fetch blog data from database
        ]);
    }

    #[Route('/front/dashboard/about', name: 'app_about')]
    public function about(): Response
    {
        return $this->render('front_office_dashboard/about.html.twig');

    }

    /*#[Route('/front/dashboard/shop', name: 'app_shop')]
    public function shop(): Response
    {
        return $this->render('front_office_dashboard/shop.html.twig', [
            'products' => [], // TODO: Fetch products from database
            'currentPage' => 1,
            'totalPages' => 1
        ]);
    }
    */

    #[Route('/front/dashboard/product/{id}', name: 'app_product_details')]
    public function productDetails(int $id): Response
    {
        return $this->render('front_office_dashboard/product-details.html.twig', [
            'product' => null // TODO: Fetch product data from database
        ]);
    }

    #[Route('/front/dashboard/thank_you', name: 'app_thank_you')]
    public function thank_you(
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();
        $data = $this->getTeamRequestsData($user, $em);
        return $this->render('front_office_dashboard/thank-you.html.twig', [
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);

    }

    #[Route('/front/dashboard/account', name: 'app_account')]
    public function account(): Response
    {
        return $this->render('front_office_dashboard/account.html.twig');
    }



    #[Route('/front/dashboard/faq', name: 'app_faq')]
    public function faq(): Response
    {
        return $this->render('front_office_dashboard/faq.html.twig');
    }
    // src/Controller/FrontOfficeController.php

    #[Route('/front/dashboard/matches', name: 'app_front_matches', methods: ['GET'])]
    public function matches(
        Request $request,
        MatchesRepository $matchesRepository,
        ApiFootballService $apiFootballService,
        ClubLogoService $clubLogoService,
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);
        // 1) Distinct stored team names from matches (A-Z, without loading Team entities)
        $teamRows = $em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT name FROM (
             SELECT teamAName AS name FROM matches WHERE teamAName IS NOT NULL AND teamAName <> ''
             UNION
             SELECT teamBName AS name FROM matches WHERE teamBName IS NOT NULL AND teamBName <> ''
         ) t ORDER BY name ASC"
        );
        $availableTeams = array_values(array_filter(array_map('trim', $teamRows), fn(string $n) => $n !== ''));

        // 2) Get filters & pagination
        $teamFilter = trim((string) $request->query->get('team', ''));
        $statusFilter = trim((string) $request->query->get('status', ''));
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = 12;

        if ($request->query->has('selected_team')) {
            $selectedTeam = trim((string) $request->query->get('selected_team', ''));
        } else {
            $selectedTeam = '';
            if ($user instanceof User) {
                try {
                    $userTeamEntity = $user->getTeam();
                    if ($userTeamEntity && $userTeamEntity->getNom()) {
                        $candidate = trim($userTeamEntity->getNom());
                        if (in_array($candidate, $availableTeams, true)) {
                            $selectedTeam = $candidate;
                        }
                    }
                } catch (\Doctrine\ORM\EntityNotFoundException) {
                    $selectedTeam = '';
                }
            }
        }

        // 3) Local matches query (use stored teamAName/teamBName so matches with broken Team FKs are included)
        $qb = $matchesRepository->createQueryBuilder('m')
            ->leftJoin('m.tournoi', 'tr')
            ->addSelect('tr');

        if ($selectedTeam !== '') {
            $qb->andWhere('LOWER(m.teamAName) = :selectedTeam OR LOWER(m.teamBName) = :selectedTeam')
                ->setParameter('selectedTeam', mb_strtolower($selectedTeam));
        }

        if ($teamFilter !== '') {
            $qb->andWhere('LOWER(m.teamAName) LIKE :team OR LOWER(m.teamBName) LIKE :team')
                ->setParameter('team', '%' . mb_strtolower($teamFilter) . '%');
        }

        if ($statusFilter !== '') {
            $qb->andWhere('LOWER(m.status) = :status')
                ->setParameter('status', mb_strtolower($statusFilter));
        }

        $countQb = clone $qb;
        $totalMatches = (int) $countQb
            ->select('COUNT(m.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();

        $totalPages = max(1, (int) ceil($totalMatches / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $this->applyMatchDateOrdering($qb);

        $localMatches = $qb
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        // 3) Fetch API matches safely (never break page if key missing or API fails)
        $season = (int) date('Y');
        $apiMatches = [];
        $apiUnavailable = false;
        $apiKey = $_ENV['API_FOOTBALL_KEY'] ?? $_SERVER['API_FOOTBALL_KEY'] ?? '';

        if (trim((string) $apiKey) === '') {
            $apiUnavailable = true;
        } else {
            try {
                $allLeagues = $apiFootballService->getLeagues($season);
                if (empty($allLeagues)) {
                    $apiUnavailable = true;
                } else {
                    /** @var int[] $topLeagueIds */
                    $topLeagueIds = $this->getParameter('top_league_ids');
                    $filteredLeagues = $this->filterTopLeagues($allLeagues, $topLeagueIds);

                    foreach ($filteredLeagues as $league) {
                        $fixtures = $apiFootballService->getEvents((int) $league['league_id'], $season);
                        foreach ($fixtures as $fixture) {
                            if (isset($fixture['match_id'])) {
                                $apiMatches[] = $fixture;
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                $apiMatches = [];
                $apiUnavailable = true;
            }
        }

        // 4) Apply team/status filters to API matches too
        if (!$apiUnavailable && ($teamFilter !== '' || $statusFilter !== '')) {
            $normalizedStatus = strtoupper($statusFilter);
            $apiMatches = array_filter($apiMatches, function (array $match) use ($teamFilter, $normalizedStatus) {
                $teamMatch = true;
                $statusMatch = true;

                if ($teamFilter !== '') {
                    $teamMatch =
                        stripos($match['match_hometeam_name'] ?? '', $teamFilter) !== false ||
                        stripos($match['match_awayteam_name'] ?? '', $teamFilter) !== false;
                }

                if ($normalizedStatus !== '') {
                    $apiStatus = match ($match['match_status'] ?? '') {
                        'FT', 'AET', 'FT_PEN' => 'FINISHED',
                        'NS', 'TBA', 'CANC',
                        'PST', 'SUSP', 'INT',
                        'ABD', 'AWD', 'WO' => 'UPCOMING',
                        '1H', '2H', 'HT',
                        'ET', 'P', 'BT', 'LIVE' => 'LIVE',
                        default => null,
                    };
                    $statusMatch = ($apiStatus === $normalizedStatus);
                }

                return $teamMatch && $statusMatch;
            });
            $apiMatches = array_values($apiMatches);
        }

        $teamLogos = $clubLogoService->getLogosForMatches($localMatches);

        // 5) Render
        if ($request->isXmlHttpRequest()) {
            return $this->render('front_office_dashboard/_matches_container.html.twig', [
                'matches' => $localMatches,
                'teamLogos' => $teamLogos,
                'totalMatches' => $totalMatches,
                'page' => $page,
                'totalPages' => $totalPages,
                'teamFilter' => $teamFilter,
                'selectedTeam' => $selectedTeam,
                'statusFilter' => $statusFilter,
                'apiMatches' => $apiMatches,
                'apiUnavailable' => $apiUnavailable,
            ]);
        }

        return $this->render('front_office_dashboard/matches.html.twig', [
            'matches' => $localMatches,
            'teamLogos' => $teamLogos,
            'totalMatches' => $totalMatches,
            'page' => $page,
            'totalPages' => $totalPages,
            'teamFilter' => $teamFilter,
            'selectedTeam' => $selectedTeam,
            'availableTeams' => $availableTeams,
            'statusFilter' => $statusFilter,
            'apiMatches' => $apiMatches,
            'apiUnavailable' => $apiUnavailable,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }



    // #[Route('/front/dashboard/matches', name: 'app_front_matches')]
    // public function matches(
    //     MatchesRepository  $matchesRepo,
    //     ApiFootballService $api
    // ): Response {
    //     // 1) your local DB matches
    //     $localMatches = $matchesRepo->findBy([], ['matchTime' => 'DESC']);

    //     // 2) pick a season
    //     $season = 2024;

    //     // 3) get all leagues for that season
    //     $allLeagues = $api->getLeagues($season);

    //     // 4) filter to just the ones you want
    //     $wanted = [
    //         'Premier League',
    //         'La Liga',
    //         'Bundesliga',
    //         'Serie A',
    //         'Ligue 1',
    //         'Tunisian Ligue Professionnelle 1',
    //         'Tunisian Cup',
    //         'UEFA Champions League',
    //         'UEFA Europa League',
    //         'UEFA Europa Conference League',
    //     ];

    //     $filteredLeagues = array_filter(
    //         $allLeagues,
    //         fn(array $L) => in_array($L['league_name'], $wanted, true)
    //     );

    //     // 5) for each league, fetch *only* its matches
    //     $apiMatches = [];
    //     foreach ($filteredLeagues as $L) {
    //         $leagueId = (int) $L['league_id'];
    //         $fixtures = $api->getEvents($leagueId, $season);

    //         // only keep the ones that are actually arrays
    //         foreach ($fixtures as $f) {
    //             if (is_array($f) && isset($f['match_id'])) {
    //                 $apiMatches[] = $f;
    //             }
    //         }
    //     }

    //     // 6) render both local + API
    //     return $this->render('front_office_dashboard/matches.html.twig', [
    //         'matches'    => $localMatches,
    //         'apiMatches' => $apiMatches,
    //         'season'     => $season,
    //     ]);
    // }

    #[Route('/front/dashboard/api-match/{matchId}', name: 'app_front_api_match_show', methods: ['GET'])]
    public function showApiMatch(
        int $matchId,
        ApiFootballService $api,
        ClubLogoService $clubLogoService,
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();
        $data = $this->getTeamRequestsData($user, $em);
        $match = null;
        $homeTeam = [];
        $awayTeam = [];
        $apiUnavailable = false;

        try {
            // 1) fetch the single match
            $match = $api->getEventById($matchId);
            if (empty($match)) {
                $apiUnavailable = true;
                $match = null;
            } else {
                // 2) fetch each team's full info
                if (!empty($match['match_hometeam_id'])) {
                    $homeTeam = $api->getTeamById((int) $match['match_hometeam_id']);
                }
                if (!empty($match['match_awayteam_id'])) {
                    $awayTeam = $api->getTeamById((int) $match['match_awayteam_id']);
                }
            }
        } catch (\Throwable) {
            $apiUnavailable = true;
            $match = null;
            $homeTeam = [];
            $awayTeam = [];
        }

        $contextData = $match ? [
            'teamA' => $match['match_hometeam_name'] ?? '',
            'teamB' => $match['match_awayteam_name'] ?? '',
            'date' => trim(($match['match_date'] ?? '') . ' ' . ($match['match_time'] ?? '')),
            'status' => $match['match_status'] ?? '',
            'league' => $match['league_name'] ?? ''
        ] : [];

        return $this->render('front_office_dashboard/api-match-details.html.twig', [
            'match' => $match,
            'homeTeam' => $homeTeam,
            'awayTeam' => $awayTeam,
            'localBadgeA' => $match ? $clubLogoService->findLocalLogo((string) ($match['match_hometeam_name'] ?? '')) : null,
            'localBadgeB' => $match ? $clubLogoService->findLocalLogo((string) ($match['match_awayteam_name'] ?? '')) : null,
            'apiUnavailable' => $apiUnavailable,
            'contextType' => 'api_match',
            'contextId' => $match['match_id'] ?? $matchId,
            'contextData' => $contextData,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }


    // src/Controller/FrontOfficeController.php
    #[Route('/front/dashboard/tournois', name: 'app_front_tournois')]
    public function tournois(
        Request $request,
        TournoiRepository $tournoiRepo,
        ApiFootballService $api,
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);

        // 1) Local tournaments with GET filters & server-side pagination (12 per page)
        $search = trim((string) $request->query->get('q', ''));
        $sport = trim((string) $request->query->get('sport', ''));
        $format = trim((string) $request->query->get('format', ''));
        $status = trim((string) $request->query->get('status', ''));
        $page = max(1, $request->query->getInt('page', 1));
        $limit = 12;

        $result = $tournoiRepo->findFilteredPaginated(
            $search !== '' ? $search : null,
            $sport !== '' ? $sport : null,
            $format !== '' ? $format : null,
            $status !== '' ? $status : null,
            $page,
            $limit
        );
        $tournois = $result['items'];
        $totalTournois = $result['total'];
        $totalPages = max(1, (int) ceil($totalTournois / $limit));
        $filterOptions = $tournoiRepo->getFilterOptions();

        // 2) Fetch top leagues for the current season using the shared ordered ID list
        $season = (int) date('Y');
        /** @var int[] $topLeagueIds */
        $topLeagueIds = $this->getParameter('top_league_ids');
        $externalLeagues = [];
        try {
            $all = $api->getLeagues($season);
            $externalLeagues = $this->filterTopLeagues($all, $topLeagueIds);
        } catch (\Throwable) {
            $externalLeagues = [];
        }

        // 5) render!
        return $this->render('front_office_dashboard/tournois.html.twig', [
            'tournois' => $tournois,
            'totalTournois' => $totalTournois,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'filters' => [
                'q' => $search,
                'sport' => $sport,
                'format' => $format,
                'status' => $status,
            ],
            'filterOptions' => $filterOptions,
            'externalLeagues' => $externalLeagues,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }


    private function applyMatchDateOrdering(\Doctrine\ORM\QueryBuilder $qb): void
    {
        $todayStart = new \DateTimeImmutable('today 00:00:00');
        $epoch = new \DateTimeImmutable('1970-01-01 00:00:00');

        $qb->addSelect('CASE WHEN m.matchTime >= :todayStart THEN 0 ELSE 1 END AS HIDDEN matchBucket')
            ->addSelect('CASE WHEN m.matchTime >= :todayStart THEN m.matchTime ELSE :epoch END AS HIDDEN upcomingSort')
            ->addSelect('CASE WHEN m.matchTime < :todayStart THEN m.matchTime ELSE :epoch END AS HIDDEN pastSort')
            ->setParameter('todayStart', $todayStart)
            ->setParameter('epoch', $epoch)
            ->orderBy('matchBucket', 'ASC')
            ->addOrderBy('upcomingSort', 'ASC')
            ->addOrderBy('pastSort', 'DESC')
            ->addOrderBy('m.id', 'DESC');
    }

    /**
     * Filter API leagues to the configured IDs in exact order, keeping only the latest/current season once per ID.
     *
     * @param array<int, array<string, mixed>> $allLeagues
     * @param int[] $orderedIds
     * @return array<int, array<string, mixed>>
     */
    private function filterTopLeagues(array $allLeagues, array $orderedIds): array
    {
        $byId = [];
        foreach ($allLeagues as $league) {
            $id = (int) ($league['league_id'] ?? 0);
            if ($id <= 0 || !in_array($id, $orderedIds, true)) {
                continue;
            }
            $season = (string) ($league['league_season'] ?? '');
            if (!isset($byId[$id]) || strcmp($season, (string) ($byId[$id]['league_season'] ?? '')) > 0) {
                $byId[$id] = $league;
            }
        }

        $ordered = [];
        foreach ($orderedIds as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    #[Route('/front/dashboard/tournois/{id}', name: 'app_front_tournoi_show', methods: ['GET'])]
    public function showTournoi(
        int $id,
        Request $request,
        TournoiRepository $tournoiRepo,
        MatchesRepository $matchesRepo,
        ClubLogoService $clubLogoService,
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);
        $tournoi = $tournoiRepo->find($id);
        if (!$tournoi) {
            throw $this->createNotFoundException("Tournament #{$id} not found.");
        }

        $page = max(1, $request->query->getInt('page', 1));
        $limit = 12;

        $totalMatches = (int) $matchesRepo->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.tournoi = :tournoi')
            ->setParameter('tournoi', $tournoi)
            ->getQuery()
            ->getSingleScalarResult();

        $matchesQb = $matchesRepo->createQueryBuilder('m')
            ->where('m.tournoi = :tournoi')
            ->setParameter('tournoi', $tournoi);
        $this->applyMatchDateOrdering($matchesQb);

        $matches = $matchesQb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $totalPages = max(1, (int) ceil($totalMatches / $limit));
        $teamLogos = $clubLogoService->getLogosForMatches($matches);

        return $this->render('front_office_dashboard/tournoi-matches.html.twig', [
            'tournoi' => $tournoi,
            'matches' => $matches,
            'teamLogos' => $teamLogos,
            'totalMatches' => $totalMatches,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }
    // #[Route('/front/dashboard/matches/{id}', name: 'app_front_match_show', methods: ['GET'])]
    // public function showFrontMatch(int $id, MatchesRepository $matchesRepo): Response
    // {
    //     $match = $matchesRepo->find($id);
    //     if (!$match) {
    //         throw $this->createNotFoundException("Match #{$id} not found.");
    //     }

    //     return $this->render('front_office_dashboard/match-details.html.twig', [
    //         'match' => $match,
    //     ]);
    // }
    #[Route('/front/dashboard/matches/{id}', name: 'app_front_match_show', methods: ['GET'])]
    public function showFrontMatch(
        int $id,
        MatchesRepository $matchesRepo,
        UserRepository $userRepo,
        ClubLogoService $clubLogoService,
        PlayerPhotoService $playerPhotoService,
        Security $security,
        EntityManagerInterface $em,

    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);
        // 1) load match
        $match = $matchesRepo->find($id);
        if (!$match) {
            throw $this->createNotFoundException("Match #{$id} not found.");
        }

        // 2) load players (role = 'player' only) for each team (guard against missing team FK rows)
        $homeUsers = [];
        $awayUsers = [];
        try {
            $homeTeam = $match->getTeamA();
            if ($homeTeam) {
                $homeUsers = $userRepo->createQueryBuilder('u')
                    ->where('u.team = :team')
                    ->andWhere('LOWER(u.role) = :role')
                    ->setParameter('team', $homeTeam)
                    ->setParameter('role', 'player')
                    ->orderBy('u.id', 'ASC')
                    ->getQuery()
                    ->getResult();
            }
        } catch (\Doctrine\ORM\EntityNotFoundException) {
            $homeUsers = [];
        }
        try {
            $awayTeam = $match->getTeamB();
            if ($awayTeam) {
                $awayUsers = $userRepo->createQueryBuilder('u')
                    ->where('u.team = :team')
                    ->andWhere('LOWER(u.role) = :role')
                    ->setParameter('team', $awayTeam)
                    ->setParameter('role', 'player')
                    ->orderBy('u.id', 'ASC')
                    ->getQuery()
                    ->getResult();
            }
        } catch (\Doctrine\ORM\EntityNotFoundException) {
            $awayUsers = [];
        }

        $homeRoster = $this->normalizeDbPlayers($homeUsers, $playerPhotoService);
        if (empty($homeRoster)) {
            $homeRoster = $this->applyLocalPlayerPhotos($clubLogoService->getSquadForMatchTeam($match, (string) $match->getTeamAName(), false), $playerPhotoService);
        }

        $awayRoster = $this->normalizeDbPlayers($awayUsers, $playerPhotoService);
        if (empty($awayRoster)) {
            $awayRoster = $this->applyLocalPlayerPhotos($clubLogoService->getSquadForMatchTeam($match, (string) $match->getTeamBName(), false), $playerPhotoService);
        }

        $homeSquad = $this->buildSquadPreview($homeRoster, false);
        $awaySquad = $this->buildSquadPreview($awayRoster, true);
        $teamLogos = $clubLogoService->getLogosForMatches([$match]);

        $contextData = [
            'teamA' => $match->getTeamAName() ?: 'TBD',
            'teamB' => $match->getTeamBName() ?: 'TBD',
            'date' => $match->getMatchTime() ? $match->getMatchTime()->format('Y-m-d H:i') : '',
            'status' => $match->getStatus(),
            'tournament' => $match->getTournoi()?->getNom()
        ];

        return $this->render('front_office_dashboard/match-details.html.twig', [
            'match' => $match,
            'teamLogos' => $teamLogos,
            'playersHome' => $homeSquad['pitch'],
            'playersAway' => $awaySquad['pitch'],
            'remainingHome' => $homeSquad['remaining'],
            'remainingAway' => $awaySquad['remaining'],
            'isOfficialLineup' => false,
            'contextType' => 'local_match',
            'contextId' => $match->getId(),
            'contextData' => $contextData,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    /**
     * @param User[] $users
     * @return array<int, array{id: int|null, name: string, position: string, photo: string}>
     */
    private function normalizeDbPlayers(array $users, PlayerPhotoService $playerPhotoService): array
    {
        $list = [];
        foreach ($users as $u) {
            if (!$u instanceof User) {
                continue;
            }
            $fn = trim((string) $u->getFirstname());
            $ln = trim((string) $u->getLastname());
            if ($fn !== '' && $ln !== '' && mb_strtolower($fn) === mb_strtolower($ln)) {
                $fullName = $fn;
            } else {
                $fullName = trim($fn . ' ' . $ln) ?: 'Player';
            }

            $photo = $playerPhotoService->findLocalPhoto($fullName) ?? '';
            if ($photo === '' && $u->getProfilepicture()) {
                $parts = explode('/', str_replace('\\', '/', $u->getProfilepicture()));
                $photo = $this->generateUrl('app_image', [
                    'subdirectory' => 'players',
                    'filename' => end($parts),
                ]);
            }

            $list[] = [
                'id' => $u->getId(),
                'name' => $fullName,
                'position' => (string) $u->getPosition(),
                'photo' => $photo,
            ];
        }

        return $list;
    }

    /**
     * Prefer local synced player photo files for squad entries (no API calls).
     *
     * @param array<int, array{name: string, position: string, photo: string}> $squad
     * @return array<int, array{name: string, position: string, photo: string}>
     */
    private function applyLocalPlayerPhotos(array $squad, PlayerPhotoService $playerPhotoService): array
    {
        foreach ($squad as &$p) {
            $local = $playerPhotoService->findLocalPhoto((string) ($p['name'] ?? ''));
            if ($local !== null) {
                $p['photo'] = $local;
            }
        }
        unset($p);
        return $squad;
    }

    /**
     * @param array<int, array{id?: int|null, name: string, position?: string, photo?: string}> $players
     */
    private function buildSquadPreview(array $players, bool $bottomHalf): array
    {
        if (empty($players)) {
            return ['pitch' => [], 'remaining' => []];
        }

        $buckets = [
            'Goalkeepers' => [],
            'Defenders' => [],
            'Midfielders' => [],
            'Forwards' => [],
            'Other' => [],
        ];

        foreach ($players as $p) {
            $fullName = trim((string) ($p['name'] ?? '')) ?: 'Player';
            $parts = preg_split('/\s+/', $fullName);
            $short = count($parts) > 1 ? end($parts) : $fullName;
            if (mb_strlen($short) > 12) {
                $short = mb_substr($short, 0, 11) . '…';
            }

            $posRaw = strtolower(trim((string) ($p['position'] ?? '')));
            if (str_contains($posRaw, 'goal') || $posRaw === 'gk') {
                $cat = 'Goalkeepers';
            } elseif (str_contains($posRaw, 'defend') || $posRaw === 'df') {
                $cat = 'Defenders';
            } elseif (str_contains($posRaw, 'midfield') || $posRaw === 'mf') {
                $cat = 'Midfielders';
            } elseif (str_contains($posRaw, 'forward') || str_contains($posRaw, 'attack') || str_contains($posRaw, 'strik') || $posRaw === 'fw') {
                $cat = 'Forwards';
            } else {
                $cat = 'Other';
            }

            $buckets[$cat][] = [
                'id' => $p['id'] ?? null,
                'name' => $fullName,
                'shortName' => $short,
                'position' => $cat === 'Other' ? '' : rtrim($cat, 's'),
                'photo' => (string) ($p['photo'] ?? ''),
            ];
        }

        $pick = static function (array &$source, int $count): array {
            return array_splice($source, 0, $count);
        };

        // 4-3-3: 1 GK, 4 DEF, 3 MID, 3 FWD
        $gk = $pick($buckets['Goalkeepers'], 1);
        $def = $pick($buckets['Defenders'], 4);
        $mid = $pick($buckets['Midfielders'], 3);
        $fwd = $pick($buckets['Forwards'], 3);

        // Fill any missing formation slots from remaining pool so up to 11 players are shown
        $poolOrder = ['Other', 'Midfielders', 'Defenders', 'Forwards', 'Goalkeepers'];
        $fillSlot = static function (array &$target, int $needed) use (&$buckets, $poolOrder): void {
            while (count($target) < $needed) {
                $added = false;
                foreach ($poolOrder as $k) {
                    if (!empty($buckets[$k])) {
                        $target[] = array_shift($buckets[$k]);
                        $added = true;
                        break;
                    }
                }
                if (!$added) {
                    break;
                }
            }
        };

        $fillSlot($gk, 1);
        $fillSlot($def, 4);
        $fillSlot($mid, 3);
        $fillSlot($fwd, 3);

        $rows = [
            ['players' => $gk, 'y' => $bottomHalf ? 92 : 8, 'xs' => [50]],
            ['players' => $def, 'y' => $bottomHalf ? 81 : 19, 'xs' => [14, 38, 62, 86]],
            ['players' => $mid, 'y' => $bottomHalf ? 69 : 31, 'xs' => [22, 50, 78]],
            ['players' => $fwd, 'y' => $bottomHalf ? 57 : 43, 'xs' => [22, 50, 78]],
        ];

        $pitch = [];
        foreach ($rows as $row) {
            foreach ($row['players'] as $idx => $p) {
                if (!isset($row['xs'][$idx])) {
                    continue;
                }
                $p['x'] = $row['xs'][$idx];
                $p['y'] = $row['y'];
                $pitch[] = $p;
            }
        }

        $remaining = array_filter($buckets, fn(array $list) => count($list) > 0);

        return [
            'pitch' => $pitch,
            'remaining' => $remaining,
        ];
    }

    // src/Controller/FrontOfficeController.php
    #[Route('/front/dashboard/league/{leagueId}/{season}/fixtures', name: 'app_front_league_fixtures')]
    public function leagueFixtures(
        int $leagueId,
        int $season,
        Request $request,
        ApiFootballService $api,
        Security $security,
        EntityManagerInterface $em
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);

        $apiFixtures = [];
        $apiUnavailable = false;
        $leagueName = null;

        try {
            $leagueInfo = $api->getLeagueBySeason($leagueId, $season);
            $leagueName = $leagueInfo['league_name'] ?? null;
        } catch (\Throwable) {
            $leagueName = null;
        }

        try {
            $raw = $api->getEvents($leagueId, $season);
            $apiFixtures = array_values($raw);
            if (empty($apiFixtures)) {
                $apiUnavailable = true;
            }
        } catch (\Throwable) {
            $apiFixtures = [];
            $apiUnavailable = true;
            $apiError = true;
        }

        // Order: upcoming first (soonest first), then past (newest first)
        $now = time();
        usort($apiFixtures, function ($a, $b) use ($now) {
            $dtA = strtotime(($a['match_date'] ?? '') . ' ' . ($a['match_time'] ?? '00:00:00')) ?: 0;
            $dtB = strtotime(($b['match_date'] ?? '') . ' ' . ($b['match_time'] ?? '00:00:00')) ?: 0;
            $aUp = $dtA >= $now;
            $bUp = $dtB >= $now;
            if ($aUp && !$bUp) {
                return -1;
            }
            if (!$aUp && $bUp) {
                return 1;
            }
            if ($aUp && $bUp) {
                return $dtA <=> $dtB;
            }
            return $dtB <=> $dtA;
        });

        // Paginate: 12 per page
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = 12;
        $total = count($apiFixtures);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $fixtures = array_slice($apiFixtures, ($page - 1) * $perPage, $perPage);

        return $this->render('front_office_dashboard/league-fixtures.html.twig', [
            'fixtures' => $fixtures,
            'leagueId' => $leagueId,
            'season' => $season,
            'leagueName' => $leagueName,
            'apiUnavailable' => $apiUnavailable,
            'apiError' => $apiError ?? false,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    #[Route('/front/dashboard/events', name: 'app_event_front')]
    public function event_front(Request $request, EventRepository $eventRepository, Security $security, EntityManagerInterface $em): Response
    {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);

        $now = new \DateTime();
        $qb = $eventRepository->createQueryBuilder('e')
            ->where('LOWER(e.status) = :active OR LOWER(e.status) = :actif')
            ->setParameter('active', 'active')
            ->setParameter('actif', 'actif');

        $allEvents = $qb->getQuery()->getResult();

        // Upcoming first (soonest first), then past (newest first)
        usort($allEvents, function ($a, $b) use ($now) {
            $da = $a->getStartTime() ?: $a->getCreatedAt();
            $db = $b->getStartTime() ?: $b->getCreatedAt();
            $ta = $da instanceof \DateTime ? $da->getTimestamp() : 0;
            $tb = $db instanceof \DateTime ? $db->getTimestamp() : 0;
            $aUp = $ta >= $now->getTimestamp();
            $bUp = $tb >= $now->getTimestamp();
            if ($aUp && !$bUp) return -1;
            if (!$aUp && $bUp) return 1;
            if ($aUp && $bUp) return $ta <=> $tb;
            return $tb <=> $ta;
        });

        // Paginate: 12 per page
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = 12;
        $total = count($allEvents);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $events = array_slice($allEvents, ($page - 1) * $perPage, $perPage);

        return $this->render('front_office_dashboard/events.html.twig', [
            'events' => $events,
            'totalEvents' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }


    #[Route('/front/dashboard/event/{id}', name: 'app_event_details')]
    public function event_details(int $id, EventRepository $eventRepository, ReservationRepository $reservationRepository, Security $security, EntityManagerInterface $em): Response
    {
        /** @var User|null $user */
        $user = $security->getUser();

        $data = $this->getTeamRequestsData($user, $em);
        $event = $eventRepository->find($id);

        if (!$event) {
            throw $this->createNotFoundException('L\'événement demandé n\'existe pas');
        }

        // Check if user is registered for this event
        $isRegistered = false;
        $user = $this->getUser();
        if ($user) {
            $reservation = $reservationRepository->findOneBy([
                'event' => $event,
                'user' => $user
            ]);
            $isRegistered = ($reservation !== null);
        }



        return $this->render('front_office_dashboard/event-details-new.html.twig', [
            'event' => $event,
            'register_path' => $this->generateUrl('app_event_register', ['id' => $id]),
            'cancel_registration_path' => $this->generateUrl('app_event_cancel', ['id' => $id]),
            'is_registered' => $isRegistered,

            'teamRequests' => $data['teamRequests'],
            'playerRequests' => $data['playerRequests'],
        ]);
    }

    #[Route('/front/dashboard/event/{id}/register', name: 'app_event_register', methods: ['POST'])]
    public function event_register(int $id, Request $request, EventRepository $eventRepository, EntityManagerInterface $entityManager): Response
    {
        // Check if user is logged in
        $user = $this->getUser();
        if (!$user) {
            return $this->redirectToRoute('app_home');
        }

        // CSRF protection
        if (!$this->isCsrfTokenValid('register' . $id, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_event_details', ['id' => $id]);
        }

        $event = $eventRepository->find($id);
        if (!$event) {
            throw $this->createNotFoundException('L\'événement demandé n\'existe pas');
        }

        // Create a new reservation
        $reservation = new Reservation();
        $reservation->setEvent($event);
        $reservation->setUser($user);
        $reservation->setDate(new \DateTime());
        $reservation->setStatus('pending');

        // Add comment if provided
        if ($request->request->has('comment')) {
            $comment = $request->request->get('comment');
            if (!empty($comment)) {
                $reservation->setComment($comment);
            }
        }

        $entityManager->persist($reservation);
        $entityManager->flush();

        $this->addFlash('success', 'Votre réservation a été enregistrée avec succès.');
        return $this->redirectToRoute('app_event_details', ['id' => $id]);
    }

    #[Route('/front/dashboard/event/{id}/cancel', name: 'app_event_cancel', methods: ['POST'])]
    public function event_cancel(int $id, Request $request, ReservationRepository $reservationRepository, EntityManagerInterface $entityManager): Response
    {
        // Check if user is logged in
        $user = $this->getUser();
        if (!$user) {
            return $this->redirectToRoute('app_home');
        }

        // CSRF protection
        if (!$this->isCsrfTokenValid('cancel' . $id, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_event_details', ['id' => $id]);
        }

        // Find the user's reservation for this event
        $reservation = $reservationRepository->findOneBy([
            'event' => $id,
            'user' => $user->getId()
        ]);

        if (!$reservation) {
            $this->addFlash('error', 'Vous n\'êtes pas inscrit à cet événement.');
            return $this->redirectToRoute('app_event_details', ['id' => $id]);
        }

        // Remove the reservation
        $entityManager->remove($reservation);
        $entityManager->flush();

        $this->addFlash('success', 'Votre inscription à l\'événement a été annulée avec succès.');
        return $this->redirectToRoute('app_event_details', ['id' => $id]);
    }


}
