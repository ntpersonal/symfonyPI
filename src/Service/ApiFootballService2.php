<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class ApiFootballService2 
{
    private string $apiHost = 'https://apiv3.apifootball.com';

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $apiKey
    ) {}
    
    public function getTeamsByLeague(int $leagueId): array
    {
        $data = $this->getRawTeamsByLeague($leagueId);

        return array_map(function($teamData) {
            return [
                'id' => $teamData['team_key'],
                'name' => $teamData['team_name'],
                'logo' => $teamData['team_badge'],
                'country' => $teamData['team_country'] ?? null,
                'founded' => $teamData['team_founded'] ?? null
            ];
        }, $data);
    }

    public function getRawTeamsByLeague(int $leagueId): array
    {
        $response = $this->httpClient->request(
            'GET',
            "{$this->apiHost}/?action=get_teams&league_id={$leagueId}&APIkey={$this->apiKey}"
        );

        $this->validateResponse($response);
        $data = $response->toArray();

        return is_array($data) && !isset($data['error']) ? $data : [];
    }

    public function getTeamData(int $teamId): ?array
    {
        $response = $this->httpClient->request(
            'GET', 
            "{$this->apiHost}/?action=get_teams&team_id={$teamId}&APIkey={$this->apiKey}"
        );
        
        $this->validateResponse($response);
        $data = $response->toArray();
        
        if (empty($data[0])) {
            return null;
        }
        
        $teamData = $data[0];
        
        // Add player count to the returned data
        $teamData['player_count'] = count($teamData['players'] ?? []);
        
        return $teamData;
    }

    public function getTeamPlayers(int $teamId): array
    {
        $teamData = $this->getTeamData($teamId);
        return $teamData['players'] ?? [];
    }

    public function getTeamFixtures(int $teamId, int $leagueId): array
    {
        $today = date('Y-m-d');
        $nextWeek = date('Y-m-d', strtotime('+7 days'));
        
        $response = $this->httpClient->request(
            'GET', 
            "{$this->apiHost}/?action=get_events&from={$today}&to={$nextWeek}&league_id={$leagueId}&APIkey={$this->apiKey}"
        );
        
        $this->validateResponse($response);
        return $response->toArray();
    }
    public function getTop5Leagues(int $season): array
    {
        $topLeagueIds = [61, 152, 207, 4, 302, 3, 56];
        $uniqueLeagues = [];
    
        try {
            $response = $this->httpClient->request(
                'GET',
                "https://apiv3.apifootball.com/?action=get_leagues&season={$season}&APIkey={$this->apiKey}",
                [
                    'timeout' => 30,
                    'headers' => [
                        'Accept' => 'application/json',
                    ]
                ]
            );
    
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException('API returned status code: '.$response->getStatusCode());
            }
    
            $data = $response->toArray();
            $leagues = [];
    
            foreach ($data as $leagueData) {
                if (!isset($leagueData['league_id'], $leagueData['league_name'])) {
                    continue;
                }
    
                $leagueId = (int)$leagueData['league_id'];
                
                if (in_array($leagueId, $topLeagueIds)) {
                    $leagueName = $leagueData['league_name'];
                    
                    if (!isset($uniqueLeagues[$leagueName])) {
                        $leagues[] = [
                            'id' => $leagueId,
                            'name' => $leagueName,
                            'logo' => $leagueData['league_logo'] ?? null,
                            'country' => $leagueData['country_name'] ?? null
                        ];
                        $uniqueLeagues[$leagueName] = true;
                    }
                }
            }
    
            return $leagues;
    
        } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface $e) {
            throw new \RuntimeException('Transport error: '.$e->getMessage());
        } catch (\Exception $e) {
            throw new \RuntimeException('API request failed: '.$e->getMessage());
        }
    }
    

    public function getLeagueStandings(int $leagueId): array
    {
        $response = $this->httpClient->request(
            'GET', 
            "{$this->apiHost}/?action=get_standings&league_id={$leagueId}&APIkey={$this->apiKey}"
        );
        
        $this->validateResponse($response);
        return $response->toArray();
    }

    private function validateResponse($response): void
    {
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('API request failed with status code: '.$response->getStatusCode());
        }
        
        $contentType = $response->getHeaders()['content-type'][0] ?? '';
        if (strpos($contentType, 'application/json') === false) {
            throw new \RuntimeException('API returned non-JSON response');
        }
    }
}