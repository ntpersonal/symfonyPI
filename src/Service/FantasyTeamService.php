<?php

namespace App\Service;

use App\Entity\FantasyPlayer;
use App\Entity\FantasyRound;
use App\Entity\FantasyTeam;
use App\Entity\FantasyTeamLineup;
use App\Entity\FantasyTeamLineupSlot;
use App\Entity\Matches;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class FantasyTeamService
{
    public const STARTER_COUNT = 11;
    public const MAX_BENCH = 7;

    public const STARTER_POSITION_LIMITS = [
        'GK'  => [1, 1],
        'DEF' => [3, 5],
        'MID' => [2, 5],
        'FWD' => [1, 3],
    ];

    public const GAME_PLANS = [
        FantasyTeamLineup::PLAN_ATTACK,
        FantasyTeamLineup::PLAN_BALANCED,
        FantasyTeamLineup::PLAN_DEFEND,
    ];

    public const POSITION_ORDER = ['GK' => 0, 'DEF' => 1, 'MID' => 2, 'FWD' => 3];

    public function __construct(
        private EntityManagerInterface $em,
        private ClubLogoService $clubLogoService,
        private PlayerPhotoService $playerPhotoService
    ) {
    }

    /**
     * Match a club name (e.g. "Arsenal") to the exact fantasy_player.team_name (e.g. "Arsenal FC")
     * using ClubLogoService's exact + explicit alias table (no fuzzy matching).
     */
    public function resolveFantasyClubName(string $teamName): ?string
    {
        $candidates = $this->clubLogoService->getNameCandidates($teamName);
        if (empty($candidates)) {
            return null;
        }

        $distinctClubs = $this->em->getRepository(FantasyPlayer::class)
            ->createQueryBuilder('fp')
            ->select('DISTINCT fp.teamName')
            ->where("fp.teamName <> ''")
            ->getQuery()
            ->getSingleColumnResult();

        $normalizedMap = [];
        foreach ($distinctClubs as $club) {
            $norm = $this->clubLogoService->normalizeName((string) $club);
            if ($norm !== '') {
                $normalizedMap[$norm] = (string) $club;
            }
        }

        foreach ($candidates as $candidate) {
            if (isset($normalizedMap[$candidate])) {
                return $normalizedMap[$candidate];
            }
        }

        return null;
    }

    /**
     * Load all fantasy_player rows belonging to the manager's club.
     *
     * @return array{clubName: string|null, players: FantasyPlayer[]}
     */
    public function getClubSquad(string $teamName): array
    {
        $resolvedClub = $this->resolveFantasyClubName($teamName);
        if ($resolvedClub === null) {
            return ['clubName' => null, 'players' => []];
        }

        /** @var FantasyPlayer[] $players */
        $players = $this->em->getRepository(FantasyPlayer::class)->findBy(['teamName' => $resolvedClub]);
        usort($players, function (FantasyPlayer $a, FantasyPlayer $b): int {
            $pa = self::POSITION_ORDER[strtoupper(trim($a->getPosition()))] ?? 99;
            $pb = self::POSITION_ORDER[strtoupper(trim($b->getPosition()))] ?? 99;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            return strcasecmp($a->getName(), $b->getName());
        });

        return ['clubName' => $resolvedClub, 'players' => $players];
    }

    /**
     * Find the next upcoming fixture for a Team from matches using stored teamAName/teamBName.
     * Never loads potentially missing Team relations.
     */
    public function getNextFixtureForTeam(Team $team, ?\DateTimeImmutable $now = null): ?Matches
    {
        $teamName = trim((string) $team->getNom());
        $candidates = $this->clubLogoService->getNameCandidates($teamName);
        if (empty($candidates)) {
            return null;
        }

        $now ??= new \DateTimeImmutable();

        $qb = $this->em->getRepository(Matches::class)->createQueryBuilder('m')
            ->leftJoin('m.tournoi', 't')->addSelect('t')
            ->where('m.matchTime >= :now')
            ->setParameter('now', $now)
            ->orderBy('m.matchTime', 'ASC');

        $orParts = [];
        foreach ($candidates as $idx => $candidate) {
            $param = 'cand_' . $idx;
            $orParts[] = "LOWER(m.teamAName) = :{$param} OR LOWER(m.teamBName) = :{$param}";
            $qb->setParameter($param, $candidate);
        }
        $qb->andWhere('(' . implode(' OR ', $orParts) . ')');

        $matches = $qb->setMaxResults(1)->getQuery()->getResult();
        return $matches[0] ?? null;
    }

    public function fixtureBelongsToTeam(Matches $fixture, Team $team): bool
    {
        $candidates = $this->clubLogoService->getNameCandidates((string) $team->getNom());
        if (empty($candidates)) {
            return false;
        }

        $nameA = $this->clubLogoService->normalizeName((string) $fixture->getTeamAName());
        $nameB = $this->clubLogoService->normalizeName((string) $fixture->getTeamBName());

        return in_array($nameA, $candidates, true) || in_array($nameB, $candidates, true);
    }

    public function isFixtureLocked(Matches $fixture, ?\DateTimeImmutable $now = null): bool
    {
        $matchTime = $fixture->getMatchTime();
        if (!$matchTime) {
            return false;
        }
        $now ??= new \DateTimeImmutable();
        return $matchTime <= $now;
    }

    public function buildRoundName(Matches $fixture): string
    {
        $teamA = trim((string) $fixture->getTeamAName()) ?: 'TBD';
        $teamB = trim((string) $fixture->getTeamBName()) ?: 'TBD';
        $name = sprintf('MD-%d: %s vs %s', (int) $fixture->getId(), $teamA, $teamB);
        return mb_substr($name, 0, 80);
    }

    public function findRoundForFixture(Matches $fixture): ?FantasyRound
    {
        $prefix = 'MD-' . (int) $fixture->getId() . ':%';
        return $this->em->getRepository(FantasyRound::class)
            ->createQueryBuilder('r')
            ->where('r.name LIKE :prefix')
            ->setParameter('prefix', $prefix)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Pure validation helper (usable in read-only tests with no DB writes).
     *
     * @param FantasyPlayer[] $starters
     * @param FantasyPlayer[] $bench
     * @return array{valid: bool, errors: string[], starterCounts: array<string, int>, benchCount: int}
     */
    public function validateLineup(
        string $resolvedClubName,
        array $starters,
        array $bench,
        ?int $captainId,
        ?int $viceCaptainId,
        string $gamePlan
    ): array {
        $errors = [];
        $clubNorm = $this->clubLogoService->normalizeName($resolvedClubName);

        if (!in_array($gamePlan, self::GAME_PLANS, true)) {
            $errors[] = 'Invalid game plan. Choose Attack, Balanced, or Defend.';
        }

        $seenIds = [];
        $starterIds = [];
        $starterCounts = ['GK' => 0, 'DEF' => 0, 'MID' => 0, 'FWD' => 0];
        $uniqueStarters = [];

        foreach ($starters as $p) {
            if (!$p instanceof FantasyPlayer) {
                continue;
            }
            $pid = $p->getId() ?? spl_object_id($p);
            if (isset($seenIds[$pid])) {
                $errors[] = sprintf('Duplicate player "%s" in starting XI.', $p->getName());
                continue;
            }
            $seenIds[$pid] = true;
            $starterIds[$pid] = true;
            $uniqueStarters[] = $p;

            if ($this->clubLogoService->normalizeName($p->getTeamName()) !== $clubNorm) {
                $errors[] = sprintf('Player "%s" does not belong to %s.', $p->getName(), $resolvedClubName);
            }

            $pos = strtoupper(trim($p->getPosition()));
            if (!isset($starterCounts[$pos])) {
                $errors[] = sprintf('Invalid position "%s" for %s.', $pos, $p->getName());
            } else {
                $starterCounts[$pos]++;
            }
        }

        if (count($uniqueStarters) !== self::STARTER_COUNT) {
            $errors[] = sprintf('Starting XI must have exactly %d players (currently %d).', self::STARTER_COUNT, count($uniqueStarters));
        }

        foreach (self::STARTER_POSITION_LIMITS as $pos => [$min, $max]) {
            $count = $starterCounts[$pos] ?? 0;
            if ($count < $min || $count > $max) {
                if ($min === $max) {
                    $errors[] = sprintf('Starting XI must have exactly %d %s (currently %d).', $min, $pos, $count);
                } else {
                    $errors[] = sprintf('Starting XI must have %d-%d %s (currently %d).', $min, $max, $pos, $count);
                }
            }
        }

        $uniqueBench = [];
        foreach ($bench as $p) {
            if (!$p instanceof FantasyPlayer) {
                continue;
            }
            $pid = $p->getId() ?? spl_object_id($p);
            if (isset($seenIds[$pid])) {
                $errors[] = sprintf('Player "%s" cannot be selected more than once.', $p->getName());
                continue;
            }
            $seenIds[$pid] = true;
            $uniqueBench[] = $p;

            if ($this->clubLogoService->normalizeName($p->getTeamName()) !== $clubNorm) {
                $errors[] = sprintf('Bench player "%s" does not belong to %s.', $p->getName(), $resolvedClubName);
            }
        }

        if (count($uniqueBench) > self::MAX_BENCH) {
            $errors[] = sprintf('Bench can have at most %d players (currently %d).', self::MAX_BENCH, count($uniqueBench));
        }

        if ($captainId === null || $captainId <= 0) {
            $errors[] = 'Please choose a captain from the starting XI.';
        } elseif (!isset($starterIds[$captainId])) {
            $errors[] = 'Captain must be in the starting XI.';
        }

        if ($viceCaptainId !== null && $viceCaptainId > 0) {
            if (!isset($starterIds[$viceCaptainId])) {
                $errors[] = 'Vice-captain must be in the starting XI.';
            } elseif ($captainId !== null && $viceCaptainId === $captainId) {
                $errors[] = 'Captain and vice-captain must be different players.';
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'starterCounts' => $starterCounts,
            'benchCount' => count($uniqueBench),
        ];
    }

    /**
     * Load saved lineup data for a user and fixture, or null if none exists yet.
     *
     * @return array<string, mixed>|null
     */
    public function getLineupDataForFixture(User $user, Matches $fixture): ?array
    {
        $team = $this->em->getRepository(FantasyTeam::class)->findOneBy(['user' => $user]);
        if (!$team) {
            return null;
        }

        $round = $this->findRoundForFixture($fixture);
        if (!$round) {
            return null;
        }

        $lineup = $this->em->getRepository(FantasyTeamLineup::class)->findOneBy([
            'fantasyTeam' => $team,
            'round' => $round,
        ]);
        if (!$lineup) {
            return null;
        }

        $slots = $this->em->getRepository(FantasyTeamLineupSlot::class)
            ->createQueryBuilder('s')
            ->innerJoin('s.fantasyPlayer', 'fp')->addSelect('fp')
            ->where('s.lineup = :lineup')
            ->setParameter('lineup', $lineup)
            ->getQuery()
            ->getResult();

        $starterIds = [];
        $benchItems = [];
        foreach ($slots as $slot) {
            if (!$slot instanceof FantasyTeamLineupSlot) {
                continue;
            }
            $pid = $slot->getFantasyPlayer()->getId();
            if ($pid === null) {
                continue;
            }
            if ($slot->isStarter()) {
                $starterIds[] = $pid;
            } else {
                $benchItems[] = [
                    'order' => $slot->getBenchOrder() ?? 99,
                    'id' => $pid,
                ];
            }
        }
        usort($benchItems, fn(array $a, array $b) => $a['order'] <=> $b['order']);

        return [
            'id' => $lineup->getId(),
            'gamePlan' => $lineup->getGamePlan(),
            'captainId' => $lineup->getCaptain()?->getId(),
            'viceCaptainId' => $lineup->getViceCaptain()?->getId(),
            'starterIds' => $starterIds,
            'benchIds' => array_column($benchItems, 'id'),
            'lockedAt' => $lineup->getLockedAt()?->format('Y-m-d H:i'),
        ];
    }

    /**
     * Save the manager's Match Day line-up in a single DB transaction.
     * Creates FantasyTeam and FantasyRound for the fixture if they don't exist yet.
     *
     * @param int[] $starterIds
     * @param int[] $benchIds
     * @return array{success: bool, status?: int, errors?: string[], lineup?: array<string, mixed>}
     */
    public function saveLineup(
        User $user,
        Team $team,
        Matches $fixture,
        array $starterIds,
        array $benchIds,
        ?int $captainId,
        ?int $viceCaptainId,
        string $gamePlan
    ): array {
        if ($this->isFixtureLocked($fixture)) {
            return [
                'success' => false,
                'status' => 423,
                'errors' => ['This fixture has already kicked off. Line-ups are locked.'],
            ];
        }

        if (!$this->fixtureBelongsToTeam($fixture, $team)) {
            return [
                'success' => false,
                'status' => 403,
                'errors' => ['This fixture does not belong to your club.'],
            ];
        }

        $resolvedClub = $this->resolveFantasyClubName((string) $team->getNom());
        if ($resolvedClub === null) {
            return [
                'success' => false,
                'status' => 422,
                'errors' => [sprintf('No Premier League squad found for "%s".', (string) $team->getNom())],
            ];
        }

        $cleanStarterIds = array_values(array_filter(array_map('intval', $starterIds), fn($id) => $id > 0));
        $cleanBenchIds = array_values(array_filter(array_map('intval', $benchIds), fn($id) => $id > 0));
        $allIds = array_values(array_unique(array_merge($cleanStarterIds, $cleanBenchIds)));

        $playerRows = empty($allIds)
            ? []
            : $this->em->getRepository(FantasyPlayer::class)->findBy(['id' => $allIds]);

        $playerMap = [];
        foreach ($playerRows as $p) {
            if ($p instanceof FantasyPlayer && $p->getId() !== null) {
                $playerMap[$p->getId()] = $p;
            }
        }

        if (count($playerMap) !== count($allIds)) {
            return [
                'success' => false,
                'status' => 422,
                'errors' => ['One or more selected players could not be found.'],
            ];
        }

        $starters = array_map(fn($id) => $playerMap[$id], $cleanStarterIds);
        $bench = array_map(fn($id) => $playerMap[$id], $cleanBenchIds);

        $gamePlan = strtolower(trim($gamePlan));
        $check = $this->validateLineup($resolvedClub, $starters, $bench, $captainId, $viceCaptainId, $gamePlan);
        if (!$check['valid']) {
            return [
                'success' => false,
                'status' => 422,
                'errors' => $check['errors'],
            ];
        }

        $captain = ($captainId && isset($playerMap[$captainId])) ? $playerMap[$captainId] : null;
        $viceCaptain = ($viceCaptainId && isset($playerMap[$viceCaptainId])) ? $playerMap[$viceCaptainId] : null;

        $this->em->beginTransaction();
        try {
            $fantasyTeam = $this->em->getRepository(FantasyTeam::class)->findOneBy(['user' => $user]);
            if (!$fantasyTeam) {
                $fantasyTeam = new FantasyTeam();
                $fantasyTeam->setUser($user);
                $fantasyTeam->setName(mb_substr(trim((string) $team->getNom()) ?: 'My Club', 0, 120));
                $fantasyTeam->setBudgetRemaining(100.0);
                $fantasyTeam->setTotalPoints(0);
            }
            $fantasyTeam->setCaptain($captain);
            $this->em->persist($fantasyTeam);

            $round = $this->findRoundForFixture($fixture);
            if (!$round) {
                $round = new FantasyRound();
                $round->setName($this->buildRoundName($fixture));
                $round->setTournoi($fixture->getTournoi());
                $matchTime = $fixture->getMatchTime();
                $round->setLockAt($matchTime ? \DateTimeImmutable::createFromInterface($matchTime) : new \DateTimeImmutable('+1 day'));
                $round->setIsScored(false);
                $this->em->persist($round);
            }

            $lineup = $this->em->getRepository(FantasyTeamLineup::class)->findOneBy([
                'fantasyTeam' => $fantasyTeam,
                'round' => $round,
            ]);
            if (!$lineup) {
                $lineup = new FantasyTeamLineup();
                $lineup->setFantasyTeam($fantasyTeam);
                $lineup->setRound($round);
            }
            $lineup->setGamePlan($gamePlan);
            $lineup->setCaptain($captain);
            $lineup->setViceCaptain($viceCaptain);
            $this->em->persist($lineup);

            $this->em->flush();

            $existingSlots = $this->em->getRepository(FantasyTeamLineupSlot::class)->findBy(['lineup' => $lineup]);
            foreach ($existingSlots as $slot) {
                $this->em->remove($slot);
            }
            $this->em->flush();

            foreach ($starters as $player) {
                $slot = new FantasyTeamLineupSlot();
                $slot->setLineup($lineup);
                $slot->setFantasyPlayer($player);
                $slot->setIsStarter(true);
                $slot->setBenchOrder(null);
                $this->em->persist($slot);
            }

            foreach (array_values($bench) as $idx => $player) {
                $slot = new FantasyTeamLineupSlot();
                $slot->setLineup($lineup);
                $slot->setFantasyPlayer($player);
                $slot->setIsStarter(false);
                $slot->setBenchOrder($idx + 1);
                $this->em->persist($slot);
            }

            $this->em->flush();
            $this->em->commit();

            return [
                'success' => true,
                'lineup' => [
                    'id' => $lineup->getId(),
                    'gamePlan' => $lineup->getGamePlan(),
                    'captainId' => $captain?->getId(),
                    'viceCaptainId' => $viceCaptain?->getId(),
                    'starterIds' => $cleanStarterIds,
                    'benchIds' => $cleanBenchIds,
                ],
            ];
        } catch (\Throwable) {
            $this->em->rollback();
            return [
                'success' => false,
                'status' => 500,
                'errors' => ['Could not save your line-up. Please try again.'],
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializePlayer(FantasyPlayer $p): array
    {
        $localPhoto = $this->playerPhotoService->findLocalPhoto($p->getName());
        return [
            'id' => $p->getId(),
            'apiPlayerKey' => $p->getApiPlayerKey(),
            'name' => $p->getName(),
            'position' => strtoupper(trim($p->getPosition())),
            'teamName' => $p->getTeamName(),
            'photo' => $localPhoto ?: $p->getPhoto(),
        ];
    }
}
