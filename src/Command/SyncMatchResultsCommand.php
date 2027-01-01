<?php

namespace App\Command;

use App\Entity\Matches;
use App\Service\ApiFootballService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync-match-results',
    description: 'Sync match scores and status for past matches not yet marked finished. Dry-run only unless --execute is passed.',
)]
class SyncMatchResultsCommand extends Command
{
    private const TEAM_ALIASES = [
        'Barcelona' => ['Barcelona', 'FC Barcelona', 'Barça'],
        'Real Madrid' => ['Real Madrid', 'Real Madrid CF'],
        'Betis' => ['Real Betis', 'Betis'],
        'Valencia' => ['Valencia', 'Valencia CF'],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private ApiFootballService $apiFootballService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Actually persist changes. Without this flag, runs in dry-run mode.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = !$input->getOption('execute');

        $io->title($dryRun ? 'Sync Match Results (DRY-RUN)' : 'Sync Match Results (EXECUTE)');

        $repo = $this->em->getRepository(Matches::class);

        // Matches whose match time is more than 2 hours ago AND status is NULL or not 'finished'
        // Scores are ignored here because 0-0 is a valid placeholder for not-yet-played matches.
        $cutoff = new \DateTime('-2 hours');

        $matches = $repo->createQueryBuilder('m')
            ->where('m.matchTime < :cutoff')
            ->andWhere('(m.status IS NULL OR m.status <> :status)')
            ->setParameter('cutoff', $cutoff->format('Y-m-d H:i:s'))
            ->setParameter('status', 'finished')
            ->getQuery()
            ->getResult();

        $io->text(sprintf('Found %d match(es) without final score/status (stored >2h ago).', count($matches)));

        if (count($matches) === 0) {
            $io->success('No matches to sync.');
            return Command::SUCCESS;
        }

        $season = (int) date('Y');
        $io->text('Fetching API events with timezone=Africa/Tunis...');

        // Collect unique dates from matches needing sync
        $matchDates = [];
        foreach ($matches as $match) {
            $mt = $match->getMatchTime();
            if ($mt instanceof \DateTimeInterface) {
                $matchDates[] = $mt->format('Y-m-d');
            }
        }
        $matchDates = array_unique($matchDates);

        $apiIndex = [];
        foreach ($matchDates as $date) {
            $dateEvents = $this->apiFootballService->getEventsMatches($season, 'Africa/Tunis', $date, $date);
            foreach ($dateEvents as $event) {
                $apiIndex[] = [
                    'date'   => $event['match_date'] ?? null,
                    'home'   => $event['match_hometeam_name'] ?? null,
                    'away'   => $event['match_awayteam_name'] ?? null,
                    'time'   => $event['match_time'] ?? null,
                    'status' => $event['match_status'] ?? null,
                    'hs'     => $event['match_hometeam_score'] ?? null,
                    'as'     => $event['match_awayteam_score'] ?? null,
                ];
            }
        }

        if (empty($apiIndex)) {
            $io->warning('No API events returned. Cannot sync.');
            return Command::SUCCESS;
        }

        $updated = 0;
        $skipped = 0;
        $noApiMatch = 0;
        $ambiguous = 0;
        $notFinished = 0;

        foreach ($matches as $match) {
            $dbTeamA = $match->getTeamAName();
            $dbTeamB = $match->getTeamBName();
            $dbDate  = $match->getMatchTime();

            if (!$dbTeamA || !$dbTeamB || !$dbDate) {
                $io->text(sprintf('  <fg=yellow>SKIP</fg=yellow> Match #%d: missing team names or date.', $match->getId()));
                $skipped++;
                continue;
            }

            $dbDateStr = $dbDate->format('Y-m-d');

            $candidates = [];
            foreach ($apiIndex as $apiEvent) {
                if ($apiEvent['date'] !== $dbDateStr) {
                    continue;
                }

                $apiHome = $apiEvent['home'];
                $apiAway = $apiEvent['away'];

                if ($this->teamsMatch($dbTeamA, $dbTeamB, $apiHome, $apiAway)) {
                    $candidates[] = $apiEvent;
                }
            }

            if (count($candidates) === 0) {
                $io->text(sprintf('  <fg=red>NO API MATCH</fg=red> Match #%d: %s vs %s on %s.', $match->getId(), $dbTeamA, $dbTeamB, $dbDateStr));
                $noApiMatch++;
                continue;
            }

            if (count($candidates) > 1) {
                $io->text(sprintf('  <fg=yellow>AMBIGUOUS</fg=yellow> Match #%d: %s vs %s on %s (%d API candidates). Skipping.', $match->getId(), $dbTeamA, $dbTeamB, $dbDateStr, count($candidates)));
                $ambiguous++;
                continue;
            }

            $apiEvent = $candidates[0];
            $apiStatus = strtolower((string) ($apiEvent['status'] ?? ''));
            $apiHs     = $apiEvent['hs'] ?? null;
            $apiAs     = $apiEvent['as'] ?? null;

            // Only save if API reports finished with both scores
            if ($apiStatus !== 'finished' || $apiHs === null || $apiAs === null || $apiHs === '' || $apiAs === '') {
                $io->text(sprintf('  <fg=yellow>NOT FINISHED</fg=yellow> Match #%d: %s vs %s on %s (status=%s, hs=%s, as=%s). Skipping.', $match->getId(), $dbTeamA, $dbTeamB, $dbDateStr, $apiStatus ?: 'null', var_export($apiHs, true), var_export($apiAs, true)));
                $notFinished++;
                continue;
            }

            $scoreA = (int) $apiHs;
            $scoreB = (int) $apiAs;

            $oldScoreStr = sprintf('%d - %d', $match->getScoreTeamA() ?? '?', $match->getScoreTeamB() ?? '?');
            $newScoreStr = sprintf('%d - %d', $scoreA, $scoreB);

            $io->text(sprintf('  <fg=green>UPDATE</fg=green> Match #%d: %s vs %s | %s → %s', $match->getId(), $dbTeamA, $dbTeamB, $oldScoreStr, $newScoreStr));

            if (!$dryRun) {
                $match->setScoreTeamA($scoreA);
                $match->setScoreTeamB($scoreB);
                $match->setStatus('finished');
                $updated++;
            }
        }

        if (!$dryRun && $updated > 0) {
            $this->em->flush();
            $io->success(sprintf('Synced %d match result(s).', $updated));
        } elseif ($dryRun) {
            $io->info('Dry-run complete. No changes saved. Use --execute to persist.');
        } else {
            $io->info('No changes needed.');
        }

        $io->text(sprintf('Summary: %d updated, %d skipped (not finished), %d skipped (missing/ambiguous/no match).', $updated, $notFinished, $skipped + $ambiguous + $noApiMatch));

        return Command::SUCCESS;
    }

    private function teamsMatch(string $dbA, string $dbB, ?string $apiHome, ?string $apiAway): bool
    {
        if (!$apiHome || !$apiAway) {
            return false;
        }

        $aAliases = $this->resolveAliases($dbA);
        $bAliases = $this->resolveAliases($dbB);

        $homeLower = strtolower($apiHome);
        $awayLower = strtolower($apiAway);

        if ($this->namesMatch($dbA, $aAliases, $homeLower) && $this->namesMatch($dbB, $bAliases, $awayLower)) {
            return true;
        }

        if ($this->namesMatch($dbA, $aAliases, $awayLower) && $this->namesMatch($dbB, $bAliases, $homeLower)) {
            return true;
        }

        return false;
    }

    private function resolveAliases(string $name): array
    {
        if (isset(self::TEAM_ALIASES[$name])) {
            return array_merge([$name], self::TEAM_ALIASES[$name]);
        }
        return [$name];
    }

    private function namesMatch(string $dbName, array $aliases, string $apiNameLower): bool
    {
        $dbLower = strtolower($dbName);
        if ($dbLower === $apiNameLower) {
            return true;
        }
        foreach ($aliases as $alias) {
            if (strtolower($alias) === $apiNameLower) {
                return true;
            }
        }
        return false;
    }
}