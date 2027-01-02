<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Team;
use App\Entity\TeamRequest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Core\Security;
use App\Entity\User;
use App\Controller\TeamManagerCheckerController;
use Psr\Log\LoggerInterface;
final class TeamRequestController extends AbstractController
{
    #[Route('/team/{id}/request-join', name: 'team_request_join', methods: ['POST'])]
    #[IsGranted('ROLE_PLAYER')]
    public function requestJoin(
        Team $team,
        EntityManagerInterface $em,
        HubInterface $hub,
        Security $security,
        LoggerInterface $logger,
    ): Response {
        /** @var User $user */
        $user = $security->getUser();
        
        // Check if request already exists
        $existingRequest = $em->getRepository(TeamRequest::class)->findOneBy([
            'player' => $user,
            'team' => $team,
            'status' => 'pending'
        ]);
        
        if ($existingRequest) {
            return $this->json(['error' => 'Request already sent', 'message' => 'Request already sent'], 409);
        }
        
        // Create new request
        $request = new TeamRequest();
        $request->setPlayer($user??null);
        $request->setTeam($team);
        $request->setStatus('pending');
        $request->setCreatedAt(new \DateTime());
        
        $em->persist($request);
        $em->flush();
        
        // Notify team manager via Mercure (non-blocking if hub is down)
        $playerPic = trim((string) $user->getProfilepicture());
        $playerAvatar = $playerPic !== ''
            ? '/uploads/profile/' . ltrim($playerPic, '/')
            : '/assets/images/default-avatar.png';

        $update = new Update(
            ['/team/'.$team->getId().'/requests', '/user/'.$user->getId().'/notifications'],
            json_encode([
                'type' => 'team_join_request',
                'message' => $user->getFirstname().' '.$user->getLastname().' wants to join your team',
                'requestId' => $request->getId(),
                'teamId' => $team->getId(),
                'playerId' => $user->getId(),
                'playerAvatar' => $playerAvatar,
            ])
        );
        $this->tryPublish($hub, $update, $logger, 'team_join_request');
        
        return $this->json(['success' => true]);
    }
    
    #[Route('/team-request/{id}/accept', name: 'team_request_accept', methods: ['POST'])]
    #[IsGranted('ROLE_ORGANIZER')]
    public function acceptRequest(
        TeamRequest $request,
        EntityManagerInterface $em,
        HubInterface $hub,
        Security $security, 
        TeamManagerCheckerController $checker,
        LoggerInterface $logger,
    ): Response {
        /** @var User $currentUser */
        $currentUser = $security->getUser();
        $team = $request->getTeam();
        
        // Verify current user is team manager using TeamManagerCheckerController
        if (!$checker->isTeamManager($team, $currentUser)) {
            return $this->json(['error' => 'Unauthorized – You are not the team manager'], 403);
        }

        
        // Update request status
        $request->setStatus('accepted');
        $request->setProccedAt(new \DateTime());
        
        // Add player to team
        $player = $request->getPlayer();
        $player->setTeam($team);
        
        $em->flush();
        
        // Notify player via Mercure (non-blocking if hub is down)
        $update = new Update(
            ['/user/'.$player->getId().'/notifications'],
            json_encode([
                'type' => 'team_join_accepted',
                'message' => 'Your request to join '.$team->getNom().' has been accepted',
                'teamId' => $team->getId()
            ])
        );
        $this->tryPublish($hub, $update, $logger, 'team_join_accepted');
        
        return $this->json([
            'success' => true,
            'id' => $request->getId(),
            'status' => 'accepted',
        ]);
    }
    
    #[Route('/team-request/{id}/reject', name: 'team_request_reject', methods: ['POST'])]
    #[IsGranted('ROLE_ORGANIZER')]
    public function rejectRequest(
        TeamRequest $request,
        EntityManagerInterface $em,
        HubInterface $hub,
        Security $security,
        TeamManagerCheckerController $teamManagerChecker,
        LoggerInterface $logger,
    ): Response {
        /** @var User $currentUser */
        $currentUser = $security->getUser();
        $team = $request->getTeam();
        
        // Verify current user is team manager using TeamManagerCheckerController
        if (!$teamManagerChecker->isTeamManager($team, $currentUser)) {
            return $this->json(['error' => 'Unauthorized - You are not the team manager'], 403);
        }
        
        $request->setStatus('rejected');
        $request->setProccedAt(new \DateTime());
        $em->flush();
        
        // Notify player (non-blocking if hub is down)
        $update = new Update(
            ['/user/'.$request->getPlayer()->getId().'/notifications'],
            json_encode([
                'type' => 'team_join_rejected',
                'message' => 'Your request to join '.$team->getNom().' has been rejected',
                'teamId' => $team->getId()  // Added teamId for consistency with accept
            ])
        );
        $this->tryPublish($hub, $update, $logger, 'team_join_rejected');
        
        return $this->json([
            'success' => true,
            'id' => $request->getId(),
            'status' => 'rejected',
        ]);
    }

    #[Route('/notifications/list', name: 'app_notifications_list', methods: ['GET'])]
    public function listNotifications(
        Request $request,
        EntityManagerInterface $em,
        Security $security,
    ): Response {
        /** @var User|null $user */
        $user = $security->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], 401);
        }

        $filter = strtolower((string) $request->query->get('filter', 'all')) === 'pending' ? 'pending' : 'all';
        $limit = 20;
        $cursorRaw = trim((string) $request->query->get('cursor', ''));
        $cursorDate = null;
        $cursorId = null;

        if ($cursorRaw !== '' && str_contains($cursorRaw, '|')) {
            [$tsPart, $idPart] = explode('|', $cursorRaw, 2);
            if (is_numeric($tsPart) && is_numeric($idPart)) {
                $cursorDate = (new \DateTime())->setTimestamp((int) $tsPart);
                $cursorId = (int) $idPart;
            }
        }

        $isOrganizer = $this->isGranted('ROLE_ORGANIZER');
        $isPlayer = $this->isGranted('ROLE_PLAYER');
        $team = $isOrganizer ? $user->getTeam() : null;

        if (!$isPlayer && (!$isOrganizer || !$team)) {
            return $this->json([
                'items' => [],
                'pendingCount' => 0,
                'hasMore' => false,
                'nextCursor' => null,
            ]);
        }

        $repo = $em->getRepository(TeamRequest::class);

        // COUNT query for pending badge (never loads all rows)
        $countQb = $repo->createQueryBuilder('r')->select('COUNT(r.id)');
        if ($isOrganizer) {
            $countQb->where('r.team = :team')->setParameter('team', $team);
        } else {
            $countQb->where('r.player = :player')->setParameter('player', $user);
        }
        $countQb->andWhere('LOWER(r.status) = :pending')->setParameter('pending', 'pending');
        $pendingCount = (int) $countQb->getQuery()->getSingleScalarResult();

        // Paginated list with eager joins on team & player (zero N+1)
        $qb = $repo->createQueryBuilder('r')
            ->leftJoin('r.team', 't')->addSelect('t')
            ->leftJoin('r.player', 'p')->addSelect('p')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults($limit + 1);

        if ($isOrganizer) {
            $qb->where('r.team = :team')->setParameter('team', $team);
        } else {
            $qb->where('r.player = :player')->setParameter('player', $user);
        }

        if ($filter === 'pending') {
            $qb->andWhere('LOWER(r.status) = :pending')->setParameter('pending', 'pending');
        }

        if ($cursorDate !== null && $cursorId !== null) {
            $qb->andWhere('(r.createdAt < :cursorDate OR (r.createdAt = :cursorDate AND r.id < :cursorId))')
                ->setParameter('cursorDate', $cursorDate)
                ->setParameter('cursorId', $cursorId);
        }

        $rows = $qb->getQuery()->getResult();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $todayStr = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $yesterdayStr = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');

        $items = [];
        foreach ($rows as $row) {
            $createdAt = $row->getCreatedAt();
            $dateStr = $createdAt ? $createdAt->format('Y-m-d') : '';
            $group = match (true) {
                $dateStr === $todayStr => 'Today',
                $dateStr === $yesterdayStr => 'Yesterday',
                default => 'Earlier',
            };

            $rowTeam = $row->getTeam();
            $rowPlayer = $row->getPlayer();
            $logoPath = $rowTeam ? (string) $rowTeam->getLogoPath() : '';
            $logoUrl = null;
            if ($logoPath !== '') {
                $parts = explode('/', str_replace('\\', '/', $logoPath));
                $logoUrl = $this->generateUrl('app_image', [
                    'subdirectory' => 'teams',
                    'filename' => end($parts),
                ]);
            }

            $playerPic = $rowPlayer ? trim((string) $rowPlayer->getProfilepicture()) : '';
            $playerAvatarUrl = $playerPic !== '' ? '/uploads/profile/' . ltrim($playerPic, '/') : null;

            $status = strtolower((string) ($row->getStatus() ?: 'pending'));
            $playerName = $rowPlayer ? trim($rowPlayer->getFirstname() . ' ' . $rowPlayer->getLastname()) : 'Player';
            $teamName = $rowTeam ? (string) $rowTeam->getNom() : 'Team';

            $items[] = [
                'id' => $row->getId(),
                'group' => $group,
                'name' => $isOrganizer ? $playerName : $teamName,
                'message' => $isOrganizer ? ('Wants to join ' . $teamName) : 'Join request',
                'status' => $status,
                'logo' => $isOrganizer ? $playerAvatarUrl : $logoUrl,
                'avatar' => $isOrganizer ? $playerAvatarUrl : null,
                'isPlayerAvatar' => $isOrganizer,
                'time' => $createdAt ? $createdAt->format('H:i') : '',
                'canAct' => $isOrganizer && $status === 'pending',
                'acceptUrl' => $isOrganizer ? $this->generateUrl('team_request_accept', ['id' => $row->getId()]) : null,
                'rejectUrl' => $isOrganizer ? $this->generateUrl('team_request_reject', ['id' => $row->getId()]) : null,
            ];
        }

        $nextCursor = null;
        if ($hasMore && !empty($rows)) {
            $last = end($rows);
            $lastTs = $last->getCreatedAt() ? $last->getCreatedAt()->getTimestamp() : 0;
            $nextCursor = $lastTs . '|' . $last->getId();
        }

        return $this->json([
            'items' => $items,
            'pendingCount' => $pendingCount,
            'hasMore' => $hasMore,
            'nextCursor' => $nextCursor,
        ]);
    }

    private function tryPublish(HubInterface $hub, Update $update, LoggerInterface $logger, string $context): void
    {
        try {
            $hub->publish($update);
        } catch (\Throwable $e) {
            $logger->warning('Mercure publish failed (' . $context . '): ' . $e->getMessage());
        }
    }
}
