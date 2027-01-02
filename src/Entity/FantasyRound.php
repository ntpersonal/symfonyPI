<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_round')]
class FantasyRound
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 80)]
    private string $name = '';

    #[ORM\ManyToOne(targetEntity: Tournoi::class)]
    #[ORM\JoinColumn(name: 'tournoi_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Tournoi $tournoi = null;

    #[ORM\Column(name: 'lock_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lockAt;

    #[ORM\Column(name: 'is_scored', type: 'boolean')]
    private bool $isScored = false;

    public function __construct()
    {
        $this->lockAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getTournoi(): ?Tournoi
    {
        return $this->tournoi;
    }

    public function setTournoi(?Tournoi $tournoi): static
    {
        $this->tournoi = $tournoi;
        return $this;
    }

    public function getLockAt(): \DateTimeImmutable
    {
        return $this->lockAt;
    }

    public function setLockAt(\DateTimeImmutable $lockAt): static
    {
        $this->lockAt = $lockAt;
        return $this;
    }

    public function isScored(): bool
    {
        return $this->isScored;
    }

    public function setIsScored(bool $isScored): static
    {
        $this->isScored = $isScored;
        return $this;
    }
}
