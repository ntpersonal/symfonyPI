<?php

namespace App\Service;

use GeminiAPI\Client;
use GeminiAPI\Resources\Parts\TextPart;
use App\Repository\MatchesRepository;
use App\Repository\TournoiRepository;
use App\Entity\Tournoi;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;

class ChatService
{
    private Client $client;
    private string $geminiModelId;
    private EntityManagerInterface $em;

    public function __construct(
        string $geminiApiKey,
        string $geminiModelId,
        private MatchesRepository $matchesRepository,
        private ApiFootballService $apiService,
        EntityManagerInterface $em
    ) {
        $this->client = new Client($geminiApiKey);
        $this->geminiModelId = $geminiModelId;
        $this->em = $em;
    }

    public function ask(string $prompt): string
    {
        // Strip personal data before sending to Gemini
        $prompt = $this->sanitizePersonalData($prompt);

        $intent = $this->detectIntent($prompt);

        if ($intent) {
            return $this->handleIntent($intent);
        }

        $systemInstruction = "You are Sportify Assistant, inside a sports management web app. Answer only about Sportify, in the user's language, in under 80 words, in plain text with short numbered steps. No markdown or LaTeX. If you don't know, say so. Never invent features, matches or results.\n\nSportify pages and steps:\n- Teams: /front/dashboard/team — click \"Create New Team\", fill Team Name, Category, Number of Players, Game Mode (Group/Elimination/Combined), optional Team Logo, click \"Create Team\".\n- Tournaments: /front/dashboard/tournois — view tournament schedule.\n- Matches: /front/dashboard/matches — view all matches.\n- Standings: /front/dashboard/score — view point table.\n- Events: /front/dashboard/events — view and register for events.\n- Shop: /front/dashboard/shop — browse and buy products.\n- Complaints: /front/dashboard/reclamation — submit a complaint.";

        $upcoming = $this->getUpcomingMatchesContext();

        $fullPrompt = $systemInstruction . "\n\n" . $upcoming . "\n\nUser question: " . $prompt;

        $response = $this->client
            ->generativeModel($this->geminiModelId)
            ->startChat()
            ->sendMessage(new TextPart($fullPrompt));

        $parts = $response->parts();
        $text = '';
        foreach ($parts as $part) {
            if (method_exists($part, 'getText')) {
                $text .= $part->getText();
            } elseif (is_string($part)) {
                $text .= $part;
            } elseif (isset($part->text)) {
                $text .= $part->text;
            }
        }
        return $text;
    }

    private function sanitizePersonalData(string $text): string
    {
        // Remove email addresses
        $text = preg_replace('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', '[email]', $text);
        // Remove common password-like patterns
        $text = preg_replace('/(password|pass|pwd|secret|token|api[_-]?key)[\s:=]+[\S]+/i', '$1 [redacted]', $text);
        return $text;
    }

    private function getUpcomingMatchesContext(): string
    {
        $now = new \DateTime();
        $qb = $this->matchesRepository->createQueryBuilder('m')
            ->leftJoin('m.tournoi', 't')
            ->addSelect('t')
            ->where('m.matchTime > :now')
            ->setParameter('now', $now)
            ->orderBy('m.matchTime', 'ASC')
            ->setMaxResults(5);

        $matches = $qb->getQuery()->getResult();

        if (empty($matches)) {
            return "Upcoming matches: none scheduled.";
        }

        $lines = ["Upcoming matches (next 5):"];
        foreach ($matches as $m) {
            $time = $m->getMatchTime();
            if ($time) {
                $dateStr = $time->format('M j');
                $timePart = $time->format('H:i') === '00:00' ? 'Time TBC' : $time->format('H:i');
                $timeStr = $dateStr . ': ' . $timePart;
            } else {
                $timeStr = 'Time TBC';
            }
            $venue = $m->getLocationMatch() ?: 'Venue TBC';
            $competition = $m->getTournoi() ? $m->getTournoi()->getNom() ?: 'Competition TBC' : 'Competition TBC';
            $teamA = $m->getTeamAName() ?: ($m->getTeamA() ? $m->getTeamA()->getNom() : 'TBD');
            $teamB = $m->getTeamBName() ?: ($m->getTeamB() ? $m->getTeamB()->getNom() : 'TBD');
            $lines[] = sprintf(
                "%s: %s vs %s, %s, %s",
                $timeStr, $teamA, $teamB, $competition, $venue
            );
        }

        return implode("\n", $lines);
    }

    private function detectIntent(string $message): ?array
    {
        $message = strtolower($message);

        $keywords = [
            'how many times',
            'have played against',
            'head to head',
            'matches between',
            'games between',
            'historic matches',
            'confrontation between',
            'history between',
            'meeting between',
            'encounters between',
        ];

        foreach ($keywords as $keyword) {
            if (strpos($message, $keyword) !== false) {
                // Tournament case
                if (preg_match('/between (.+) and (.+) in (.+)/i', $message, $matches)) {
                    return [
                        'intent' => 'match_history',
                        'teamA' => trim($matches[1]),
                        'teamB' => trim($matches[2]),
                        'tournament' => trim($matches[3]),
                    ];
                }
                if (preg_match('/(.+) have played against (.+) in (.+)/i', $message, $matches)) {
                    return [
                        'intent' => 'match_history',
                        'teamA' => trim($matches[1]),
                        'teamB' => trim($matches[2]),
                        'tournament' => trim($matches[3]),
                    ];
                }
                // Normal case
                if (preg_match('/between (.+) and (.+)/i', $message, $matches)) {
                    return [
                        'intent' => 'match_history',
                        'teamA' => trim($matches[1]),
                        'teamB' => trim($matches[2]),
                        'tournament' => null,
                    ];
                }
                if (preg_match('/(.+) have played against (.+)/i', $message, $matches)) {
                    return [
                        'intent' => 'match_history',
                        'teamA' => trim($matches[1]),
                        'teamB' => trim($matches[2]),
                        'tournament' => null,
                    ];
                }
            }
        }

        return null;
    }

    private function handleIntent(array $intent): string
    {
        if ($intent['intent'] !== 'match_history') {
            return "❓ Sorry, I don't understand your request.";
        }

        $teamA = $intent['teamA'];
        $teamB = $intent['teamB'];
        $tournament = $intent['tournament'] ?? null;

        // Search local matches
        $qb = $this->matchesRepository->createQueryBuilder('m')
            ->join('m.teamA', 'a')
            ->join('m.teamB', 'b')
            ->leftJoin('m.tournoi', 't')
            ->where('LOWER(a.nom) LIKE :teamA AND LOWER(b.nom) LIKE :teamB')
            ->setParameters(new ArrayCollection([
                'teamA' => '%' . strtolower($teamA) . '%',
                'teamB' => '%' . strtolower($teamB) . '%',
            ]));

        if ($tournament) {
            $qb->andWhere('LOWER(t.nom) LIKE :tournament')
               ->setParameter('tournament', '%' . strtolower($tournament) . '%');
        }

        $localMatches = $qb->getQuery()->getResult();
        $localCount = count($localMatches);

        // Search API matches
        $apiCount = 0;
        $currentYear = (int)date('Y');

        for ($year = $currentYear; $year >= 2015; $year--) {
            $events = $this->apiService->getEventsMatches($year);
            foreach ($events as $event) {
                $home = strtolower($event['match_hometeam_name'] ?? '');
                $away = strtolower($event['match_awayteam_name'] ?? '');
                $league = strtolower($event['league_name'] ?? '');

                $teamsMatch = (
                    ($home === strtolower($teamA) && $away === strtolower($teamB)) ||
                    ($home === strtolower($teamB) && $away === strtolower($teamA))
                );

                $leagueMatch = true;
                if ($tournament) {
                    $leagueMatch = stripos($league, strtolower($tournament)) !== false;
                }

                if ($teamsMatch && $leagueMatch) {
                    $apiCount++;
                }
            }
        }

        $total = $localCount + $apiCount;

        return "**$teamA** and **$teamB** have played **$total times" .
               ($tournament ? " in the **$tournament**" : '') .
               "**.\n- Local matches: $localCount\n- External matches (API): $apiCount";
    }
}
