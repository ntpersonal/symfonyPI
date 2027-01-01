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
    name: 'app:sync-match-times',
    description: 'Sync kickoff times for matches stored at 00:00 from the API (Africa/Tunis). Dry-run only unless --execute is passed.',
)]
class SyncMatchTimesCommand extends Command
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

        $io->title($dryRun ? 'Sync Match Times (DRY-RUN)' : 'Sync Match Times (EXECUTE)');

        $matches = $this->em->getRepository(Matches::class)
            ->createQueryBuilder('m')
            ->where('m.matchTime IS NOT NULL')
            ->getQuery()
            ->getResult();

        $midnightMatches = [];
        foreach ($matches as $match) {
            $dt = $match->getMatchTime();
            if ($dt && $dt->format('H:i') === '00:00') {
                $midnightMatches[] = $match;
            }
        }

        $io->text(sprintf('Found %d match(es) stored at 00:00.', count($midnightMatches)));

        if (count($midnightMatches) === 0) {
            $io->success('No matches to sync.');
            return Command::SUCCESS;
        }

        $season = (int) date('Y');
        $io->text('Fetching API events with timezone=Africa/Tunis...');

        // Collect unique dates from midnight matches
        $matchDates = [];
        foreach ($midnightMatches as $match) {
            $matchDates[] = $match->getMatchTime()->format('Y-m-d');
        }
        $matchDates = array_unique($matchDates);

        $apiIndex = [];
        foreach ($matchDates as $date) {
            $dateEvents = $this->apiFootballService->getEventsMatches($season, 'Africa/Tunis', $date, $date);
            foreach ($dateEvents as $event) {
                $apiIndex[] = [
                    'date' => $event['match_date'] ?? null,
                    'home' => $event['match_hometeam_name'] ?? null,
                    'away' => $event['match_awayteam_name'] ?? null,
                    'time' => $event['match_time'] ?? null,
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

        foreach ($midnightMatches as $match) {
            $dbTeamA = $match->getTeamAName();
            $dbTeamB = $match->getTeamBName();
            $dbDate = $match->getMatchTime();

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
            $apiTime = $apiEvent['time'] ?? null;

            if (!$apiTime || $apiTime === '00:00:00' || $apiTime === '00:00') {
                $io->text(sprintf('  <fg=yellow>NO TIME</fg=yellow> Match #%d: API returned no valid time for %s vs %s.', $match->getId(), $dbTeamA, $dbTeamB));
                $skipped++;
                continue;
            }

            $oldTimeStr = $dbDate->format('Y-m-d H:i:s');
            $newTime = clone $dbDate;
            $newTime->setTime((int) substr($apiTime, 0, 2), (int) substr($apiTime, 3, 2), 0);
            $newTimeStr = $newTime->format('Y-m-d H:i:s');

            $io->text(sprintf('  <fg=green>UPDATE</fg=green> Match #%d: %s vs %s | %s → %s', $match->getId(), $dbTeamA, $dbTeamB, $oldTimeStr, $newTimeStr));

            if (!$dryRun) {
                $match->setMatchTime($newTime);
                $updated++;
            }
        }

        if (!$dryRun && $updated > 0) {
            $this->em->flush();
            $io->success(sprintf('Synced %d match time(s).', $updated));
        } elseif ($dryRun) {
            $io->info('Dry-run complete. No changes saved. Use --execute to persist.');
        } else {
            $io->info('No changes needed.');
        }

        $io->text(sprintf('Summary: %d updated, %d skipped (missing/ambiguous/no time).', $updated, $skipped + $ambiguous + $noApiMatch));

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
