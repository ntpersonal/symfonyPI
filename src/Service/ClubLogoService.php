<?php

namespace App\Service;

use App\Entity\Matches;
use App\Entity\Team;
use App\Entity\Tournoi;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ClubLogoService
{
    private const CACHE_TTL = 86400; // 24 hours
    private const ALLOWED_EXTS = ['png', 'jpg', 'jpeg', 'webp', 'svg'];

    private const EXPLICIT_ALIASES = [
        'atl. madrid'     => 'atletico de madrid',
        'atletico madrid' => 'atletico de madrid',
        'ath bilbao'      => 'athletic club',
        'ath. bilbao'     => 'athletic club',
        'betis'           => 'real betis',
        'celta vigo'      => 'celta de vigo',
        'deportivo'       => 'deportivo de la coruna',
        'arsenal'         => 'arsenal fc',
        'bournemouth'     => 'afc bournemouth',
        'brighton'        => 'brighton & hove albion',
        'coventry'        => 'coventry city',
        'hull'            => 'hull city',
        'ipswich'         => 'ipswich town',
        'leeds'           => 'leeds united',
        'man united'      => 'manchester united',
        'manchester utd'  => 'manchester united',
        'man city'        => 'manchester city',
        'newcastle'       => 'newcastle united',
        'nottingham'      => 'nottingham forest',
        'tottenham'       => 'tottenham hotspur',
    ];

    private const KNOWN_LEAGUES = [
        'premier league'        => 152,
        'la liga'               => 302,
        'serie a'               => 207,
        'bundesliga'            => 175,
        'ligue 1'               => 168,
        'uefa champions league' => 3,
        'uefa europa league'    => 4,
    ];

    private string $logoDir;

    public function __construct(
        private ApiFootballService2 $apiFootball,
        private ApiFootballService $apiFootballLeagues,
        private CacheItemPoolInterface $cache,
        private EntityManagerInterface $em,
        private UrlGeneratorInterface $urlGenerator,
        private HttpClientInterface $httpClient,
        KernelInterface $kernel
    ) {
        $this->logoDir = $kernel->getProjectDir() . '/public/uploads/club-logos';
    }

    /**
     * Return local synced logo URL (/uploads/club-logos/...) if present on disk, otherwise null.
     */
    public function findLocalLogo(string $teamName): ?string
    {
        $norm = $this->normalizeName($teamName);
        if ($norm === '') {
            return null;
        }

        $candidates = [$norm];
        if (isset(self::EXPLICIT_ALIASES[$norm])) {
            $candidates[] = self::EXPLICIT_ALIASES[$norm];
        }

        foreach ($candidates as $candidate) {
            $slug = $this->slugify($candidate);
            if ($slug === '') {
                continue;
            }
            foreach (self::ALLOWED_EXTS as $ext) {
                $path = $this->logoDir . '/' . $slug . '.' . $ext;
                if (is_file($path) && filesize($path) > 0) {
                    return '/uploads/club-logos/' . $slug . '.' . $ext;
                }
            }
        }

        return null;
    }

    /**
     * Sync club logos for all DB tournament leagues, top popup leagues, and DB teams.
     *
     * @return array{downloaded: int, existing: int, failed: int, missingClubs: string[]}
     */
    public function syncAllLogos(): array
    {
        if (!is_dir($this->logoDir)) {
            mkdir($this->logoDir, 0775, true);
        }

        $leagueIds = [];
        $tournaments = $this->em->getRepository(Tournoi::class)->findAll();
        foreach ($tournaments as $t) {
            if ($t->getNom()) {
                $lid = $this->resolveLeagueId($t->getNom());
                if ($lid !== null) {
                    $leagueIds[$lid] = true;
                }
            }
        }

        try {
            $topLeagues = $this->apiFootball->getTop5Leagues((int) date('Y'));
            foreach ($topLeagues as $tl) {
                if (!empty($tl['id'])) {
                    $leagueIds[(int) $tl['id']] = true;
                }
            }
        } catch (\Throwable) {
        }

        $downloaded = 0;
        $existing = 0;
        $failed = 0;

        foreach (array_keys($leagueIds) as $lid) {
            try {
                $teams = $this->apiFootball->getTeamsByLeague((int) $lid);
            } catch (\Throwable) {
                continue;
            }

            foreach ($teams as $t) {
                $name = trim((string) ($t['name'] ?? ''));
                $url = trim((string) ($t['logo'] ?? ''));
                if ($name === '' || $url === '') {
                    continue;
                }

                if ($this->findLocalLogo($name) !== null) {
                    $existing++;
                    continue;
                }

                $slug = $this->slugify($this->normalizeName($name));
                if ($slug === '') {
                    continue;
                }

                if ($this->downloadLogo($url, $slug)) {
                    $downloaded++;
                } else {
                    $failed++;
                }
            }
        }

        // Check all DB teams & match teams to report which clubs still have no logo
        $missing = [];
        $dbTeams = $this->em->getRepository(Team::class)->findAll();
        foreach ($dbTeams as $team) {
            $name = trim((string) $team->getNom());
            if ($name === '') {
                continue;
            }
            if ($this->findLocalLogo($name) === null && !$team->getLogoPath()) {
                $missing[$name] = true;
            }
        }

        $dbMatches = $this->em->getRepository(Matches::class)->findAll();
        foreach ($dbMatches as $match) {
            foreach ([$match->getTeamAName(), $match->getTeamBName()] as $name) {
                $name = trim((string) $name);
                if ($name === '') {
                    continue;
                }
                if ($this->findLocalLogo($name) === null) {
                    $missing[$name] = true;
                }
            }
        }

        $missingList = array_keys($missing);
        sort($missingList);

        return [
            'downloaded'   => $downloaded,
            'existing'     => $existing,
            'failed'       => $failed,
            'missingClubs' => $missingList,
        ];
    }

    /**
     * Build a [teamName => logoUrl] map for a list of Matches entities.
     * Local synced files are checked first, then stored DB paths, then already-cached API URLs (no live API calls).
     *
     * @param Matches[] $matches
     * @return array<string, string>
     */
    public function getLogosForMatches(array $matches): array
    {
        $logos = [];
        $leagueIds = [];
        $storedByName = $this->loadStoredTeamLogos();

        foreach ($matches as $match) {
            if (!$match instanceof Matches) {
                continue;
            }

            foreach (['getTeamA' => $match->getTeamAName(), 'getTeamB' => $match->getTeamBName()] as $getter => $name) {
                $nameKey = trim((string) $name);
                if ($nameKey === '' || isset($logos[$nameKey])) {
                    continue;
                }

                $localUrl = $this->findLocalLogo($nameKey);
                if ($localUrl !== null) {
                    $logos[$nameKey] = $localUrl;
                    continue;
                }

                $storedLogo = $this->extractStoredTeamLogo($match, $getter);
                if ($storedLogo !== null) {
                    $logos[$nameKey] = $storedLogo;
                    continue;
                }

                $norm = $this->normalizeName($nameKey);
                if (isset($storedByName[$norm])) {
                    $logos[$nameKey] = $storedByName[$norm];
                }
            }

            $tournoi = $match->getTournoi();
            if ($tournoi && $tournoi->getNom()) {
                $normLeague = $this->normalizeName($tournoi->getNom());
                if (isset(self::KNOWN_LEAGUES[$normLeague])) {
                    $leagueIds[self::KNOWN_LEAGUES[$normLeague]] = true;
                }
            }
        }

        // Only read already-cached league logo maps (never make live API calls while rendering)
        if (!empty($leagueIds)) {
            $apiMap = [];
            foreach (array_keys($leagueIds) as $lid) {
                $item = $this->cache->getItem('sportify_club_logos_league_' . (int) $lid);
                if ($item->isHit()) {
                    $cached = $item->get();
                    if (is_array($cached)) {
                        $apiMap += $cached;
                    }
                }
            }

            if (!empty($apiMap)) {
                foreach ($matches as $match) {
                    if (!$match instanceof Matches) {
                        continue;
                    }
                    foreach ([$match->getTeamAName(), $match->getTeamBName()] as $name) {
                        $nameKey = trim((string) $name);
                        if ($nameKey === '' || isset($logos[$nameKey])) {
                            continue;
                        }
                        $resolved = $this->lookupInMap($nameKey, $apiMap);
                        if ($resolved !== null) {
                            $logos[$nameKey] = $resolved;
                        }
                    }
                }
            }
        }

        return $logos;
    }

    /**
     * Fetch cached (24h) squad list [['name' => ..., 'position' => ..., 'photo' => ...], ...]
     * for a team in a match's league from get_teams. Returns [] if unavailable or unmatched.
     *
     * @return array<int, array{name: string, position: string, photo: string}>
     */
    public function getSquadForMatchTeam(Matches $match, string $teamName, bool $allowApiCall = true): array
    {
        $teamKey = trim($teamName);
        if ($teamKey === '') {
            return [];
        }

        $tournoi = $match->getTournoi();
        if (!$tournoi || !$tournoi->getNom()) {
            return [];
        }

        $normLeague = $this->normalizeName($tournoi->getNom());
        $leagueId = $allowApiCall
            ? $this->resolveLeagueId($tournoi->getNom())
            : (self::KNOWN_LEAGUES[$normLeague] ?? null);

        if ($leagueId === null) {
            return [];
        }

        if (!$allowApiCall) {
            $item = $this->cache->getItem('sportify_club_squads_league_' . $leagueId);
            if (!$item->isHit()) {
                return [];
            }
            $squadMap = $item->get();
        } else {
            $squadMap = $this->getLeagueSquadMap($leagueId);
        }

        if (!is_array($squadMap) || empty($squadMap)) {
            return [];
        }

        $resolved = $this->lookupInMap($teamKey, $squadMap);
        return is_array($resolved) ? $resolved : [];
    }

    private function downloadLogo(string $url, string $slug): bool
    {
        try {
            $response = $this->httpClient->request('GET', $url, ['timeout' => 15]);
            if ($response->getStatusCode() !== 200) {
                return false;
            }
            $content = $response->getContent();
            if ($content === '') {
                return false;
            }

            $contentType = strtolower($response->getHeaders()['content-type'][0] ?? '');
            $ext = match (true) {
                str_contains($contentType, 'png')  => 'png',
                str_contains($contentType, 'webp') => 'webp',
                str_contains($contentType, 'svg')  => 'svg',
                str_contains($contentType, 'jpeg'), str_contains($contentType, 'jpg') => 'jpg',
                default => strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION)),
            };
            if (!in_array($ext, self::ALLOWED_EXTS, true)) {
                $ext = 'png';
            }

            return file_put_contents($this->logoDir . '/' . $slug . '.' . $ext, $content) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, array<int, array{name: string, position: string, photo: string}>>
     */
    private function getLeagueSquadMap(int $leagueId): array
    {
        $item = $this->cache->getItem('sportify_club_squads_league_' . $leagueId);
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }

        try {
            $teams = $this->apiFootball->getRawTeamsByLeague($leagueId);
            $map = [];
            foreach ($teams as $t) {
                $name = trim((string) ($t['team_name'] ?? ''));
                if ($name === '' || empty($t['players']) || !is_array($t['players'])) {
                    continue;
                }
                $players = [];
                foreach ($t['players'] as $p) {
                    $pName = trim((string) ($p['player_name'] ?? ''));
                    if ($pName === '') {
                        continue;
                    }
                    $players[] = [
                        'name'     => $pName,
                        'position' => trim((string) ($p['player_type'] ?? '')),
                        'photo'    => trim((string) ($p['player_image'] ?? '')),
                    ];
                }
                if (!empty($players)) {
                    $map[$this->normalizeName($name)] = $players;
                }
            }

            if (!empty($map)) {
                $item->set($map);
                $item->expiresAfter(self::CACHE_TTL);
                $this->cache->save($item);
            }

            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    private function extractStoredTeamLogo(Matches $match, string $getter): ?string
    {
        try {
            $team = $match->$getter();
            if ($team instanceof Team && $team->getLogoPath()) {
                return $this->buildStoredLogoUrl($team->getLogoPath());
            }
        } catch (EntityNotFoundException) {
            return null;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function loadStoredTeamLogos(): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT nom, LogoPath FROM team WHERE LogoPath IS NOT NULL AND LogoPath <> ''"
        );
        $map = [];
        foreach ($rows as $row) {
            $norm = $this->normalizeName((string) ($row['nom'] ?? ''));
            $path = trim((string) ($row['LogoPath'] ?? ''));
            if ($norm !== '' && $path !== '') {
                $map[$norm] = $this->buildStoredLogoUrl($path);
            }
        }
        return $map;
    }

    private function buildStoredLogoUrl(string $logoPath): string
    {
        $parts = explode('/', str_replace('\\', '/', $logoPath));
        $filename = end($parts);
        return $this->urlGenerator->generate('app_image', [
            'subdirectory' => 'teams',
            'filename'     => $filename,
        ]);
    }

    private function resolveLeagueId(string $tournamentName): ?int
    {
        $norm = $this->normalizeName($tournamentName);
        if (isset(self::KNOWN_LEAGUES[$norm])) {
            return self::KNOWN_LEAGUES[$norm];
        }

        $leaguesMap = $this->getLeaguesNameToIdMap();
        return $leaguesMap[$norm] ?? null;
    }

    /**
     * @return array<string, int>
     */
    private function getLeaguesNameToIdMap(): array
    {
        $item = $this->cache->getItem('sportify_api_leagues_map');
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }

        try {
            $leagues = $this->apiFootballLeagues->getLeagues((int) date('Y'));
            $map = [];
            foreach ($leagues as $league) {
                if (!empty($league['league_name']) && !empty($league['league_id'])) {
                    $norm = $this->normalizeName((string) $league['league_name']);
                    if (!isset($map[$norm])) {
                        $map[$norm] = (int) $league['league_id'];
                    }
                }
            }
            if (!empty($map)) {
                $item->set($map);
                $item->expiresAfter(self::CACHE_TTL);
                $this->cache->save($item);
            }
            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private function getLeagueLogoMap(int $leagueId): array
    {
        $item = $this->cache->getItem('sportify_club_logos_league_' . $leagueId);
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }

        try {
            $teams = $this->apiFootball->getTeamsByLeague($leagueId);
            $map = [];
            foreach ($teams as $t) {
                $name = trim((string) ($t['name'] ?? ''));
                $logo = trim((string) ($t['logo'] ?? ''));
                if ($name !== '' && $logo !== '') {
                    $map[$this->normalizeName($name)] = $logo;
                }
            }
            if (!empty($map)) {
                $item->set($map);
                $item->expiresAfter(self::CACHE_TTL);
                $this->cache->save($item);
            }
            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * One shared exact+alias name-matching function for both logos and squads.
     *
     * @param array<string, mixed> $map
     */
    private function lookupInMap(string $teamName, array $map): mixed
    {
        $norm = $this->normalizeName($teamName);
        if (isset($map[$norm])) {
            return $map[$norm];
        }
        if (isset(self::EXPLICIT_ALIASES[$norm])) {
            $alias = self::EXPLICIT_ALIASES[$norm];
            if (isset($map[$alias])) {
                return $map[$alias];
            }
        }
        return null;
    }

    private function slugify(string $normalized): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', $normalized);
        return trim((string) $slug, '-');
    }

    /**
     * Resolve a club name through the shared explicit alias table (both directions).
     *
     * @return string[] Normalized candidate names
     */
    public function getNameCandidates(string $teamName): array
    {
        $norm = $this->normalizeName($teamName);
        if ($norm === '') {
            return [];
        }

        $candidates = [$norm];
        if (isset(self::EXPLICIT_ALIASES[$norm])) {
            $candidates[] = self::EXPLICIT_ALIASES[$norm];
        }
        foreach (self::EXPLICIT_ALIASES as $short => $canonical) {
            if ($canonical === $norm && !in_array($short, $candidates, true)) {
                $candidates[] = $short;
            }
        }

        return $candidates;
    }

    public function normalizeName(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return '';
        }

        $clean = mb_strtolower($trimmed, 'UTF-8');
        $clean = strtr($clean, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss',
        ]);
        $clean = preg_replace('/\s+/', ' ', $clean);
        return trim((string) $clean);
    }
}
