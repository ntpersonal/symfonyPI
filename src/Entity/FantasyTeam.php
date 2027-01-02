<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_team')]
#[ORM\UniqueConstraint(name: 'uniq_fantasy_team_user', columns: ['user_id'])]
class FantasyTeam
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: 'string', length: 120)]
    private string $name = '';

    #[ORM\Column(name: 'budget_remaining', type: Types::DECIMAL, precision: 5, scale: 1)]
    private string $budgetRemaining = '100.0';

    #[ORM\ManyToOne(targetEntity: FantasyPlayer::class)]
    #[ORM\JoinColumn(name: 'captain_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?FantasyPlayer $captain = null;

    #[ORM\Column(name: 'total_points', type: 'integer')]
    private int $totalPoints = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;
        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function getBudgetRemaining(): float
    {
        return (float) $this->budgetRemaining;
    }

    public function setBudgetRemaining(float|string $budgetRemaining): static
    {
        $this->budgetRemaining = number_format((float) $budgetRemaining, 1, '.', '');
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

    public function getTotalPoints(): int
    {
        return $this->totalPoints;
    }

    public function setTotalPoints(int $totalPoints): static
    {
        $this->totalPoints = $totalPoints;
        return $this;
    }
}
