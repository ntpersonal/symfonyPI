<?php

namespace App\Service;

use App\Entity\Matches;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class PlayerPhotoService
{
    private const ALLOWED_EXTS = ['png', 'jpg', 'jpeg', 'webp'];
    private const MAX_SIZE = 160;
    private const BATCH_SIZE = 10;

    private string $photoDir;
    private string $projectDir;

    public function __construct(
        private EntityManagerInterface $em,
        private HttpClientInterface $httpClient,
        private ClubLogoService $clubLogoService,
        KernelInterface $kernel
    ) {
        $this->projectDir = $kernel->getProjectDir();
        $this->photoDir = $this->projectDir . '/public/uploads/player-photos';
    }

    /**
     * Return local synced photo URL (/uploads/player-photos/...) if present on disk, otherwise null.
     */
    public function findLocalPhoto(string $playerName): ?string
    {
        $slug = $this->slugify($this->normalizeName($playerName));
        if ($slug === '') {
            return null;
        }

        foreach (self::ALLOWED_EXTS as $ext) {
            $path = $this->photoDir . '/' . $slug . '.' . $ext;
            if (is_file($path) && filesize($path) > 0) {
                return '/uploads/player-photos/' . $slug . '.' . $ext;
            }
        }

        return null;
    }

    /**
     * Collect and download/resize player photos for all DB players and match club squads.
     *
     * @param callable|null $onProgress fn(int $processed, int $total, string $label): void
     * @return array{downloaded: int, skipped: int, failed: string[], total: int}
     */
    public function syncAllPhotos(?callable $onProgress = null): array
    {
        if (!is_dir($this->photoDir)) {
            mkdir($this->photoDir, 0775, true);
        }

        $candidates = []; // slug => ['name' => string, 'source' => string]

        // 1) All players in the database
        $dbPlayers = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('LOWER(u.role) = :role')
            ->setParameter('role', 'player')
            ->getQuery()
            ->getResult();

        foreach ($dbPlayers as $u) {
            if (!$u instanceof User) {
                continue;
            }
            $name = $this->dedupeName((string) $u->getFirstname(), (string) $u->getLastname());
            $pic = trim((string) $u->getProfilepicture());
            if ($name === '' || $pic === '') {
                continue;
            }
            $slug = $this->slugify($this->normalizeName($name));
            if ($slug !== '' && !isset($candidates[$slug])) {
                $candidates[$slug] = ['name' => $name, 'source' => $pic];
            }
        }

        // 2) All squads of clubs appearing in our matches
        $matches = $this->em->getRepository(Matches::class)->findAll();
        $seenTeamKeys = [];
        foreach ($matches as $match) {
            if (!$match instanceof Matches) {
                continue;
            }
            $tournoiId = $match->getTournoi()?->getId() ?? 0;
            foreach ([$match->getTeamAName(), $match->getTeamBName()] as $teamName) {
                $teamName = trim((string) $teamName);
                if ($teamName === '') {
                    continue;
                }
                $key = $tournoiId . ':' . mb_strtolower($teamName);
                if (isset($seenTeamKeys[$key])) {
                    continue;
                }
                $seenTeamKeys[$key] = true;

                $squad = $this->clubLogoService->getSquadForMatchTeam($match, $teamName);
                foreach ($squad as $p) {
                    $pName = trim((string) ($p['name'] ?? ''));
                    $pPhoto = trim((string) ($p['photo'] ?? ''));
                    if ($pName === '' || $pPhoto === '') {
                        continue;
                    }
                    $slug = $this->slugify($this->normalizeName($pName));
                    if ($slug !== '' && !isset($candidates[$slug])) {
                        $candidates[$slug] = ['name' => $pName, 'source' => $pPhoto];
                    }
                }
            }
        }

        $total = count($candidates);
        $processed = 0;
        $downloaded = 0;
        $skipped = 0;
        $failed = [];

        $remoteQueue = [];

        foreach ($candidates as $slug => $item) {
            if ($this->findLocalPhoto($item['name']) !== null) {
                $skipped++;
                $processed++;
                if ($onProgress) {
                    $onProgress($processed, $total, $item['name']);
                }
                continue;
            }

            $src = $item['source'];
            if (preg_match('#^https?://#i', $src)) {
                $remoteQueue[$slug] = $item;
            } else {
                $ok = $this->copyLocalSource($src, $slug);
                if ($ok) {
                    $downloaded++;
                } else {
                    $failed[] = $item['name'];
                }
                $processed++;
                if ($onProgress) {
                    $onProgress($processed, $total, $item['name']);
                }
            }
        }

        // Download remote photos in small parallel batches
        $chunks = array_chunk($remoteQueue, self::BATCH_SIZE, true);
        foreach ($chunks as $batch) {
            $responses = [];
            foreach ($batch as $slug => $item) {
                try {
                    $responses[$slug] = $this->httpClient->request('GET', $item['source'], [
                        'timeout' => 10,
                    ]);
                } catch (\Throwable) {
                    $failed[] = $item['name'];
                    $processed++;
                    if ($onProgress) {
                        $onProgress($processed, $total, $item['name']);
                    }
                }
            }

            foreach ($responses as $slug => $response) {
                $item = $batch[$slug];
                try {
                    if ($response->getStatusCode() !== 200) {
                        $failed[] = $item['name'];
                    } else {
                        $bytes = $response->getContent();
                        $contentType = strtolower($response->getHeaders()['content-type'][0] ?? '');
                        if ($this->saveResizedImage($bytes, $slug, $contentType, $item['source'])) {
                            $downloaded++;
                        } else {
                            $failed[] = $item['name'];
                        }
                    }
                } catch (\Throwable) {
                    $failed[] = $item['name'];
                }
                $processed++;
                if ($onProgress) {
                    $onProgress($processed, $total, $item['name']);
                }
            }
        }

        return [
            'downloaded' => $downloaded,
            'skipped'    => $skipped,
            'failed'     => $failed,
            'total'      => $total,
        ];
    }

    private function copyLocalSource(string $src, string $slug): bool
    {
        $filename = basename(str_replace('\\', '/', $src));
        $paths = [
            $src,
            $this->projectDir . '/public/uploads/players/' . $filename,
            $this->projectDir . '/public/uploads/profile/' . $filename,
            'C:/xampp/htdocs/img/players/' . $filename,
            'C:/xampp/htdocs/img/profile_pictures/' . $filename,
        ];

        foreach ($paths as $candidatePath) {
            if (is_file($candidatePath) && filesize($candidatePath) > 0) {
                $bytes = @file_get_contents($candidatePath);
                if ($bytes !== false && $bytes !== '') {
                    return $this->saveResizedImage($bytes, $slug, '', $candidatePath);
                }
            }
        }

        return false;
    }

    private function saveResizedImage(string $bytes, string $slug, string $contentType, string $urlOrPath): bool
    {
        if ($bytes === '') {
            return false;
        }

        if (extension_loaded('gd')) {
            $img = @imagecreatefromstring($bytes);
            if ($img !== false) {
                $w = imagesx($img);
                $h = imagesy($img);
                if ($w > self::MAX_SIZE || $h > self::MAX_SIZE) {
                    $scale = min(self::MAX_SIZE / $w, self::MAX_SIZE / $h);
                    $nw = max(1, (int) round($w * $scale));
                    $nh = max(1, (int) round($h * $scale));
                    $dst = imagecreatetruecolor($nw, $nh);
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
                    imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                    imagedestroy($img);
                    $img = $dst;
                }

                $ext = $this->guessExt($contentType, $urlOrPath);
                $target = $this->photoDir . '/' . $slug . '.' . $ext;
                $saved = match ($ext) {
                    'png'  => imagepng($img, $target, 6),
                    'webp' => function_exists('imagewebp') ? imagewebp($img, $target, 82) : imagejpeg($img, $this->photoDir . '/' . $slug . '.jpg', 85),
                    default => imagejpeg($img, $target, 85),
                };
                imagedestroy($img);
                if ($saved) {
                    return true;
                }
            }
        }

        $ext = $this->guessExt($contentType, $urlOrPath);
        return file_put_contents($this->photoDir . '/' . $slug . '.' . $ext, $bytes) !== false;
    }

    private function guessExt(string $contentType, string $urlOrPath): string
    {
        $ext = match (true) {
            str_contains($contentType, 'png')  => 'png',
            str_contains($contentType, 'webp') => 'webp',
            str_contains($contentType, 'jpeg'), str_contains($contentType, 'jpg') => 'jpg',
            default => strtolower(pathinfo((string) parse_url($urlOrPath, PHP_URL_PATH), PATHINFO_EXTENSION)),
        };

        return in_array($ext, self::ALLOWED_EXTS, true) ? $ext : 'jpg';
    }

    private function dedupeName(string $fn, string $ln): string
    {
        $fn = trim($fn);
        $ln = trim($ln);
        if ($fn !== '' && $ln !== '' && mb_strtolower($fn) === mb_strtolower($ln)) {
            return $fn;
        }
        return trim($fn . ' ' . $ln);
    }

    private function slugify(string $normalized): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', $normalized);
        return trim((string) $slug, '-');
    }

    private function normalizeName(string $name): string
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
