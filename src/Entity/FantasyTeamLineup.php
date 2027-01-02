<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_team_lineup')]
#[ORM\UniqueConstraint(name: 'uniq_fantasy_lineup_team_round', columns: ['fantasy_team_id', 'round_id'])]
class FantasyTeamLineup
{
    public const PLAN_ATTACK = 'attack';
    public const PLAN_BALANCED = 'balanced';
    public const PLAN_DEFEND = 'defend';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: FantasyTeam::class)]
    #[ORM\JoinColumn(name: 'fantasy_team_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyTeam $fantasyTeam;

    #[ORM\ManyToOne(targetEntity: FantasyRound::class)]
    #[ORM\JoinColumn(name: 'round_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private FantasyRound $round;

    #[ORM\Column(name: 'game_plan', type: 'string', length: 20)]
    private string $gamePlan = self::PLAN_BALANCED;

    #[ORM\ManyToOne(targetEntity: FantasyPlayer::class)]
    #[ORM\JoinColumn(name: 'captain_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?FantasyPlayer $captain = null;

    #[ORM\ManyToOne(targetEntity: FantasyPlayer::class)]
    #[ORM\JoinColumn(name: 'vice_captain_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?FantasyPlayer $viceCaptain = null;

    #[ORM\Column(name: 'locked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lockedAt = null;

    #[ORM\Column(name: 'round_points', type: 'integer', nullable: true)]
    private ?int $roundPoints = null;

    #[ORM\Column(name: 'optimal_points', type: 'integer', nullable: true)]
    private ?int $optimalPoints = null;

    #[ORM\Column(name: 'manager_iq', type: Types::DECIMAL, precision: 5, scale: 1, nullable: true)]
    private ?string $managerIq = null;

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

    public function getRound(): FantasyRound
    {
        return $this->round;
    }

    public function setRound(FantasyRound $round): static
    {
        $this->round = $round;
        return $this;
    }

    public function getGamePlan(): string
    {
        return $this->gamePlan;
    }

    public function setGamePlan(string $gamePlan): static
    {
        $this->gamePlan = $gamePlan;
        return $this;
    }

    public function getCaptain(): ?FantasyPlayer
    {
        return $this->captain;
    }

    public function setCaptain(?FantasyPlayer $captain): static
    {
        $this->captain = $captain;
        return $this;
    }

    public function getViceCaptain(): ?FantasyPlayer
    {
        return $this->viceCaptain;
    }

    public function setViceCaptain(?FantasyPlayer $viceCaptain): static
    {
        $this->viceCaptain = $viceCaptain;
        return $this;
    }

    public function getLockedAt(): ?\DateTimeImmutable
    {
        return $this->lockedAt;
    }

    public function setLockedAt(?\DateTimeImmutable $lockedAt): static
    {
        $this->lockedAt = $lockedAt;
        return $this;
    }

    public function getRoundPoints(): ?int
    {
        return $this->roundPoints;
    }

    public function setRoundPoints(?int $roundPoints): static
    {
        $this->roundPoints = $roundPoints;
        return $this;
    }

    public function getOptimalPoints(): ?int
    {
        return $this->optimalPoints;
    }

    public function setOptimalPoints(?int $optimalPoints): static
    {
        $this->optimalPoints = $optimalPoints;
        return $this;
    }

    public function getManagerIq(): ?float
    {
        return $this->managerIq !== null ? (float) $this->managerIq : null;
    }

    public function setManagerIq(float|string|null $managerIq): static
    {
        $this->managerIq = $managerIq !== null ? number_format((float) $managerIq, 1, '.', '') : null;
        return $this;
    }
}
