<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use App\Repository\MatchesRepository;
use App\Repository\TeamRepository;
use App\Repository\UserRepository;

class HomeController extends AbstractController
{
    #[Route('/home', name: 'app_home')]
    public function index(): Response
    {
        return $this->render('Home/index.html.twig', [
            'controller_name' => 'HomeController',
        ]);
    }
    

    #[Route('/matches', name: 'app_matches')]
    public function matches(MatchesRepository $matchesRepository): Response
    {
        $allMatches = $matchesRepository->findBy([], ['matchTime' => 'ASC']);
        $now = new \DateTime();

        $upcomingMatches = [];
        $completedMatches = [];
        $nextMatch = null;

        foreach ($allMatches as $match) {
            $matchTime = $match->getMatchTime();
            if ($matchTime && $matchTime > $now && $match->getStatus() !== 'Finished') {
                $upcomingMatches[] = $match;
                if ($nextMatch === null) {
                    $nextMatch = $match;
                }
            } elseif ($match->getStatus() === 'Finished' && $match->getScoreTeamA() !== null && $match->getScoreTeamB() !== null) {
                $completedMatches[] = $match;
            }
        }

        return $this->render('Home/matches.html.twig', [
            'controller_name' => 'HomeController',
            'nextMatch' => $nextMatch,
            'upcomingMatches' => $upcomingMatches,
            'completedMatches' => $completedMatches,
        ]);
    }

    #[Route('/players', name: 'app_players')]
    public function players(Request $request, UserRepository $userRepository, TeamRepository $teamRepository): Response
    {
        $search = trim((string) $request->query->get('q', ''));
        $rawTeam = $request->query->get('team', '');
        $teamId = ($rawTeam !== '' && ctype_digit((string) $rawTeam)) ? (int) $rawTeam : null;
        $page = max(1, $request->query->getInt('page', 1));
        $limit = 12;

        $result = $userRepository->findActivePlayersPaginated(
            $search !== '' ? $search : null,
            $teamId,
            $page,
            $limit
        );

        $players = [];
        foreach ($result['items'] as $player) {
            $picture = trim((string) ($player->getProfilepicture() ?? ''));
            $players[] = [
                'name' => trim($player->getFirstname() . ' ' . $player->getLastname()),
                'photo' => $picture !== '' ? 'uploads/profile/' . ltrim($picture, '/') : null,
                'team' => $player->getTeam() ? $player->getTeam()->getNom() : null,
            ];
        }

        $teams = [];
        foreach ($teamRepository->findBy([], ['nom' => 'ASC']) as $team) {
            $teams[] = [
                'id' => $team->getId(),
                'name' => $team->getNom(),
            ];
        }

        $totalPlayers = $result['total'];
        $totalPages = max(1, (int) ceil($totalPlayers / $limit));

        return $this->render('Home/players.html.twig', [
            'players' => $players,
            'teams' => $teams,
            'search' => $search,
            'selectedTeam' => $teamId,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalPlayers' => $totalPlayers,
        ]);
    }

    #[Route('/blog', name: 'app_blog')]
    public function blog(): Response
    {
        return $this->render('Home/blog.html.twig', [
            'articles' => [],
            'currentPage' => 1,
            'totalPages' => 1,
            'hasDetailRoute' => false,
        ]);
    }



    #[Route('/single', name: 'app_single')]
    public function single(): Response
    {
        return $this->render('Home/single.html.twig', [
            'controller_name' => 'HomeController',
        ]);
    }
}
