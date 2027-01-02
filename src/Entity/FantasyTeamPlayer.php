<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_team_player')]
#[ORM\UniqueConstraint(name: 'uniq_fantasy_team_player', columns: ['fantasy_team_id', 'fantasy_player_id'])]
class FantasyTeamPlayer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: FantasyTeam::class)]
    #[ORM\JoinColumn(name: 'fantasy_team_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyTeam $fantasyTeam;

    #[ORM\ManyToOne(targetEntity: FantasyPlayer::class)]
    #[ORM\JoinColumn(name: 'fantasy_player_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyPlayer $fantasyPlayer;

    #[ORM\Column(name: 'position_slot', type: 'string', length: 10)]
    private string $positionSlot = 'MID';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFantasyTeam(): FantasyTeam
    {
        return $this->fantasyTeam;
    }

    public function setFantasyTeam(FantasyTeam $fantasyTeam): static
    {
        $this->fantasyTeam = $fantasyTeam;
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

    public function getPositionSlot(): string
    {
        return $this->positionSlot;
    }

    public function setPositionSlot(string $positionSlot): static
    {
        $this->positionSlot = $positionSlot;
        return $this;
    }
}
