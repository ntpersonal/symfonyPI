<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_team_lineup_slot')]
#[ORM\UniqueConstraint(name: 'uniq_fantasy_lineup_slot_player', columns: ['lineup_id', 'fantasy_player_id'])]
class FantasyTeamLineupSlot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: FantasyTeamLineup::class)]
    #[ORM\JoinColumn(name: 'lineup_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyTeamLineup $lineup;

    #[ORM\ManyToOne(targetEntity: FantasyPlayer::class)]
    #[ORM\JoinColumn(name: 'fantasy_player_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyPlayer $fantasyPlayer;

    #[ORM\Column(name: 'is_starter', type: 'boolean')]
    private bool $isStarter = true;

    #[ORM\Column(name: 'bench_order', type: 'smallint', nullable: true)]
    private ?int $benchOrder = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLineup(): FantasyTeamLineup
    {
        return $this->lineup;
    }

    public function setLineup(FantasyTeamLineup $lineup): static
    {
        $this->lineup = $lineup;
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

    public function isStarter(): bool
    {
        return $this->isStarter;
    }

    public function setIsStarter(bool $isStarter): static
    {
        $this->isStarter = $isStarter;
        return $this;
    }

    public function getBenchOrder(): ?int
    {
        return $this->benchOrder;
    }

    public function setBenchOrder(?int $benchOrder): static
    {
        $this->benchOrder = $benchOrder;
        return $this;
    }
}
