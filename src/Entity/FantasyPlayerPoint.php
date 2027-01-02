<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_player_point')]
#[ORM\UniqueConstraint(name: 'uniq_fantasy_round_player_match', columns: ['round_id', 'fantasy_player_id', 'api_match_id'])]
class FantasyPlayerPoint
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: FantasyRound::class)]
    #[ORM\JoinColumn(name: 'round_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyRound $round;

    #[ORM\ManyToOne(targetEntity: FantasyPlayer::class)]
    #[ORM\JoinColumn(name: 'fantasy_player_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyPlayer $fantasyPlayer;

    #[ORM\Column(name: 'api_match_id', type: 'string', length: 64)]
    private string $apiMatchId = '';

    #[ORM\Column(type: 'integer')]
    private int $points = 0;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $breakdown = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRound(): FantasyRound
    {
        return $this->round;
    }

    public function setRound(FantasyRound $round): static
    {
        $this->round = $round;
        return $this;
    }

    public function getFantasyPlayer(): FantasyPlayer
    {
        return $this->fantasyPlayer;
    }

    public function setFantasyPlayer(FantasyPlayer $fantasyPlayer): static
    {
        $this->fantasyPlayer = $fantasyPlayer;
        return $this;
    }

    public function getApiMatchId(): string
    {
        return $this->apiMatchId;
    }

    public function setApiMatchId(string $apiMatchId): static
    {
        $this->apiMatchId = $apiMatchId;
        return $this;
    }

    public function getPoints(): int
    {
        return $this->points;
    }

    public function setPoints(int $points): static
    {
        $this->points = $points;
        return $this;
    }

    public function getBreakdown(): ?array
    {
        return $this->breakdown;
    }

    public function setBreakdown(?array $breakdown): static
    {
        $this->breakdown = $breakdown;
        return $this;
    }
}
