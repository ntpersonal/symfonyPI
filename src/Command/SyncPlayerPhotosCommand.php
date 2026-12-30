<?php

namespace App\Command;

use App\Service\PlayerPhotoService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync-player-photos',
    description: 'Download and resize player photos (max 160px) into public/uploads/player-photos/ for DB players and match squads.',
)]
class SyncPlayerPhotosCommand extends Command
{
    public function __construct(private PlayerPhotoService $playerPhotoService)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Syncing Player Photos');

        $progressBar = null;
        $result = $this->playerPhotoService->syncAllPhotos(function (int $processed, int $total) use (&$progressBar, $output): void {
            if ($progressBar === null) {
                $progressBar = new ProgressBar($output, $total);
                $progressBar->start();
            }
            $progressBar->setProgress($processed);
        });

        if ($progressBar !== null) {
            $progressBar->finish();
            $io->newLine(2);
        }

        $io->success(sprintf(
            'Done. Total: %d | Downloaded: %d | Already local: %d | Failed: %d',
            $result['total'],
            $result['downloaded'],
            $result['skipped'],
            count($result['failed'])
        ));

        if (!empty($result['failed'])) {
            $io->warning('Players whose photo could not be downloaded:');
            $io->listing($result['failed']);
        }

        return Command::SUCCESS;
    }
}
