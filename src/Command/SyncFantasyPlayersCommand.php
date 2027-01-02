<?php

namespace App\Command;

use App\Entity\FantasyPlayer;
use App\Entity\Team;
use App\Service\ApiFootballService2;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync-fantasy-players',
    description: 'Import Premier League (league 152) fantasy players from get_teams. Dry-run by default; pass --execute to save.',
)]
class SyncFantasyPlayersCommand extends Command
{
    private const PREMIER_LEAGUE_ID = 152;

    public function __construct(
        private ApiFootballService2 $apiFootball,
        private EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Persist players to the fantasy_player table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $execute = (bool) $input->getOption('execute');

        $teamsData = $this->apiFootball->getRawTeamsByLeague(self::PREMIER_LEAGUE_ID);
        if (empty($teamsData)) {
            $io->error('No teams returned from API for league ' . self::PREMIER_LEAGUE_ID);
            return Command::FAILURE;
        }

        // Index local Team rows by normalized name without modifying team or user tables
        $localTeams = [];
        foreach ($this->em->getRepository(Team::class)->findAll() as $t) {
            $norm = $this->norm((string) $t->getNom());
            if ($norm !== '') {
                $localTeams[$norm] = $t;
            }
        }

        $repo = $execute ? $this->em->getRepository(FantasyPlayer::class) : null;
        $prepared = [];
        $created = 0;
        $updated = 0;

        foreach ($teamsData as $teamRow) {
            $teamName = trim((string) ($teamRow['team_name'] ?? ''));
            $localTeam = $localTeams[$this->norm($teamName)] ?? null;

            foreach ($teamRow['players'] ?? [] as $p) {
                $apiKey = trim((string) ($p['player_key'] ?? ''));
                $name = trim((string) ($p['player_name'] ?? ''));
                if ($apiKey === '' || $name === '') {
                    continue;
                }

                $position = $this->mapPosition((string) ($p['player_type'] ?? ''));
                $price = $this->computePrice($position, (string) ($p['player_rating'] ?? ''));
                $photo = trim((string) ($p['player_image'] ?? '')) ?: null;

                $prepared[$apiKey] = [
                    'key' => $apiKey,
                    'name' => $name,
                    'position' => $position,
                    'team' => $localTeam,
                    'teamName' => $teamName,
                    'price' => $price,
                    'photo' => $photo,
                ];
            }
        }

        if ($execute && $repo !== null) {
            foreach ($prepared as $item) {
                $entity = $repo->findOneBy(['apiPlayerKey' => $item['key']]);
                if (!$entity) {
                    $entity = new FantasyPlayer();
                    $entity->setApiPlayerKey($item['key']);
                    $created++;
                } else {
                    $updated++;
                }

                $entity->setName($item['name'])
                    ->setPosition($item['position'])
                    ->setTeam($item['team'])
                    ->setTeamName($item['teamName'])
                    ->setPrice($item['price'])
                    ->setPhoto($item['photo']);

                $this->em->persist($entity);
            }
            $this->em->flush();
        }

        // Price spread & sample valid 11 check (1 GK, 4 DEF, 4 MID, 2 FWD; max 3 per club; <= 100.0)
        $prices = array_column($prepared, 'price');
        sort($prices);
        $min = $prices ? $prices[0] : 0.0;
        $max = $prices ? end($prices) : 0.0;
        $avg = $prices ? array_sum($prices) / count($prices) : 0.0;

        $slots = ['GK' => 1, 'DEF' => 4, 'MID' => 4, 'FWD' => 2];
        $clubCount = [];
        $picked = [];
        $byPos = ['GK' => [], 'DEF' => [], 'MID' => [], 'FWD' => []];
        foreach ($prepared as $item) {
            $byPos[$item['position']][] = $item;
        }
        foreach ($byPos as &$list) {
            usort($list, fn($a, $b) => $a['price'] <=> $b['price']);
        }
        unset($list);

        foreach ($slots as $pos => $need) {
            $taken = 0;
            foreach ($byPos[$pos] as $cand) {
                $c = $clubCount[$cand['teamName']] ?? 0;
                if ($c >= 3) {
                    continue;
                }
                $picked[] = $cand;
                $clubCount[$cand['teamName']] = $c + 1;
                $taken++;
                if ($taken >= $need) {
                    break;
                }
            }
        }
        $xiCost = array_sum(array_column($picked, 'price'));

        $io->text(sprintf(
            '%s | players=%d | created=%d updated=%d | price min=%.1f avg=%.1f max=%.1f | cheapest valid 11 (%d players)=%.1f (fits 100: %s)',
            $execute ? 'EXECUTED' : 'DRY RUN',
            count($prepared),
            $created,
            $updated,
            $min,
            $avg,
            $max,
            count($picked),
            $xiCost,
            ($xiCost <= 100.0 && count($picked) === 11) ? 'YES' : 'NO'
        ));

        return Command::SUCCESS;
    }

    private function mapPosition(string $raw): string
    {
        $p = strtolower(trim($raw));
        return match (true) {
            str_contains($p, 'goal') || $p === 'gk' => 'GK',
            str_contains($p, 'defend') || $p === 'df' => 'DEF',
            str_contains($p, 'forward') || str_contains($p, 'attack') || str_contains($p, 'strik') || $p === 'fw' => 'FWD',
            default => 'MID',
        };
    }

    private function computePrice(string $position, string $ratingRaw): float
    {
        $fallback = match ($position) {
            'GK' => 4.5,
            'DEF' => 5.0,
            'MID' => 6.0,
            'FWD' => 6.5,
            default => 5.5,
        };

        $rating = is_numeric($ratingRaw) ? (float) $ratingRaw : 0.0;
        if ($rating <= 0.0) {
            return $fallback;
        }

        // Map API rating (typically 5.5..8.5) into 4.0..14.0 game price rounded to 0.5
        $base = match ($position) {
            'GK' => 4.0,
            'DEF' => 4.5,
            'MID' => 5.5,
            'FWD' => 6.0,
            default => 5.0,
        };
        $scaled = $base + (($rating - 5.5) * 2.2);
        $rounded = round($scaled * 2) / 2;
        return max(4.0, min(14.0, $rounded));
    }

    private function norm(string $name): string
    {
        $clean = mb_strtolower(trim($name), 'UTF-8');
        $clean = strtr($clean, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);
        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }
}
