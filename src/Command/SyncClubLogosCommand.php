<?php

namespace App\Command;

use App\Service\ClubLogoService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync-club-logos',
    description: 'Download club logos for all database tournaments, popup leagues, teams, and matches into local storage.',
)]
class SyncClubLogosCommand extends Command
{
    public function __construct(private ClubLogoService $clubLogoService)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Syncing Club Logos');

        $result = $this->clubLogoService->syncAllLogos();

        $io->success(sprintf(
            'Done. Downloaded: %d | Already local: %d | Failed downloads: %d',
            $result['downloaded'],
            $result['existing'],
            $result['failed']
        ));

        if (!empty($result['missingClubs'])) {
            $io->warning('Clubs in DB/matches with no local logo:');
            $io->listing($result['missingClubs']);
        } else {
            $io->note('All clubs in DB/matches have a local logo.');
        }

        return Command::SUCCESS;
    }
}
