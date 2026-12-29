<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use App\Repository\MatchesRepository;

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
    public function players(): Response
    {
        return $this->render('Home/players.html.twig', [
            'controller_name' => 'HomeController',
        ]);
    }

    #[Route('/blog', name: 'app_blog')]
    public function blog(): Response
    {
        return $this->render('Home/blog.html.twig', [
            'controller_name' => 'HomeController',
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
