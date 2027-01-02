<?php

namespace App\Controller;

use App\Entity\Matches;
use App\Entity\TeamRequest;
use App\Entity\User;
use App\Service\ClubLogoService;
use App\Service\FantasyTeamService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Security;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class FantasyController extends AbstractController
{
    #[Route('/fantasy', name: 'app_fantasy', methods: ['GET'])]
    public function index(
        EntityManagerInterface $em,
        FantasyTeamService $fantasyService,
        ClubLogoService $clubLogoService,
        Security $security
    ): Response {
        /** @var User $user */
        $user = $security->getUser();
        $notifData = $this->getTeamRequestsData($user, $em);

        $team = $user->getTeam();
        if (!$this->isGranted('ROLE_ORGANIZER') || !$team) {
            return $this->render('fantasy/index.html.twig', [
                'accessDeniedMessage' => 'Only team managers can set a line-up.',
                'teamRequests' => $notifData['teamRequests'],
                'playerRequests' => $notifData['playerRequests'],
            ]);
        }

        $clubData = $fantasyService->getClubSquad((string) $team->getNom());
        $resolvedClub = $clubData['clubName'];
        $squad = array_map([$fantasyService, 'serializePlayer'], $clubData['players']);

        $fixture = $fantasyService->getNextFixtureForTeam($team);
        $savedLineup = $fixture ? $fantasyService->getLineupDataForFixture($user, $fixture) : null;
        $isLocked = $fixture ? $fantasyService->isFixtureLocked($fixture) : false;

        $fixtureData = null;
        if ($fixture) {
            $homeName = trim((string) $fixture->getTeamAName());
            $awayName = trim((string) $fixture->getTeamBName());
            $fixtureData = [
                'id' => $fixture->getId(),
                'homeName' => $homeName,
                'awayName' => $awayName,
                'homeLogo' => $clubLogoService->findLocalLogo($homeName),
                'awayLogo' => $clubLogoService->findLocalLogo($awayName),
                'matchTime' => $fixture->getMatchTime(),
                'location' => trim((string) $fixture->getLocationMatch()),
                'tournament' => $fixture->getTournoi()?->getNom() ?? '',
                'isLocked' => $isLocked,
            ];
        }

        return $this->render('fantasy/index.html.twig', [
            'accessDeniedMessage' => null,
            'managerTeam' => $team,
            'resolvedClub' => $resolvedClub,
            'squad' => $squad,
            'fixture' => $fixtureData,
            'savedLineup' => $savedLineup,
            'isLocked' => $isLocked,
            'starterCount' => FantasyTeamService::STARTER_COUNT,
            'maxBench' => FantasyTeamService::MAX_BENCH,
            'starterLimits' => FantasyTeamService::STARTER_POSITION_LIMITS,
            'teamRequests' => $notifData['teamRequests'],
            'playerRequests' => $notifData['playerRequests'],
        ]);
    }

    #[Route('/fantasy/save', name: 'app_fantasy_save', methods: ['POST'])]
    public function save(
        Request $request,
        EntityManagerInterface $em,
        FantasyTeamService $fantasyService,
        Security $security
    ): JsonResponse {
        /** @var User $user */
        $user = $security->getUser();
        $team = $user->getTeam();

        if (!$this->isGranted('ROLE_ORGANIZER') || !$team) {
            return $this->json([
                'success' => false,
                'errors' => ['Only team managers can set a line-up.'],
            ], 403);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['success' => false, 'errors' => ['Invalid JSON payload.']], 400);
        }

        $token = (string) ($payload['_csrf_token'] ?? $request->headers->get('X-CSRF-TOKEN', ''));
        if (!$this->isCsrfTokenValid('fantasy_lineup_save', $token)) {
            return $this->json(['success' => false, 'errors' => ['Invalid CSRF token.']], 400);
        }

        $matchId = isset($payload['matchId']) && is_numeric($payload['matchId']) ? (int) $payload['matchId'] : 0;
        $fixture = $matchId > 0 ? $em->getRepository(Matches::class)->find($matchId) : null;
        if (!$fixture instanceof Matches) {
            return $this->json(['success' => false, 'errors' => ['Fixture not found.']], 404);
        }

        $starterIds = is_array($payload['starterIds'] ?? null) ? $payload['starterIds'] : [];
        $benchIds = is_array($payload['benchIds'] ?? null) ? $payload['benchIds'] : [];
        $captainId = isset($payload['captainId']) && is_numeric($payload['captainId']) ? (int) $payload['captainId'] : null;
        $viceCaptainId = isset($payload['viceCaptainId']) && is_numeric($payload['viceCaptainId']) ? (int) $payload['viceCaptainId'] : null;
        $gamePlan = (string) ($payload['gamePlan'] ?? 'balanced');

        $result = $fantasyService->saveLineup(
            $user,
            $team,
            $fixture,
            $starterIds,
            $benchIds,
            $captainId,
            $viceCaptainId,
            $gamePlan
        );

        if (!$result['success']) {
            return $this->json([
                'success' => false,
                'errors' => $result['errors'] ?? ['Could not save line-up.'],
            ], $result['status'] ?? 422);
        }

        return $this->json([
            'success' => true,
            'message' => 'Match Day line-up saved!',
            'lineup' => $result['lineup'],
        ]);
    }

    private function getTeamRequestsData(?User $user, EntityManagerInterface $em): array
    {
        if (!$user) {
            return ['teamRequests' => [], 'playerRequests' => []];
        }

        $team = $user->getTeam();
        $teamRequests = [];
        if ($this->isGranted('ROLE_ORGANIZER') && $team) {
            $teamRequests = $em->getRepository(TeamRequest::class)->findBy([
                'team' => $team,
                'status' => 'pending',
            ]);
        }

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
}
