<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fantasy_player')]
#[ORM\UniqueConstraint(name: 'uniq_fantasy_player_api_key', columns: ['api_player_key'])]
class FantasyPlayer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'api_player_key', type: 'string', length: 64)]
    private string $apiPlayerKey = '';

    #[ORM\Column(type: 'string', length: 180)]
    private string $name = '';

    #[ORM\Column(type: 'string', length: 10)]
    private string $position = 'MID';

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Team $team = null;

    #[ORM\Column(name: 'team_name', type: 'string', length: 150)]
    private string $teamName = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 4, scale: 1)]
    private string $price = '5.0';

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $photo = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getApiPlayerKey(): string
    {
        return $this->apiPlayerKey;
    }

    public function setApiPlayerKey(string $apiPlayerKey): static
    {
        $this->apiPlayerKey = $apiPlayerKey;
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

    public function getPosition(): string
    {
        return $this->position;
    }

    public function setPosition(string $position): static
    {
        $this->position = $position;
        return $this;
    }

    public function getTeam(): ?Team
    {
        return $this->team;
    }

    public function setTeam(?Team $team): static
    {
        $this->team = $team;
        return $this;
    }

    public function getTeamName(): string
    {
        return $this->teamName;
    }

    public function setTeamName(string $teamName): static
    {
        $this->teamName = $teamName;
        return $this;
    }

    public function getPrice(): float
    {
        return (float) $this->price;
    }

    public function setPrice(float|string $price): static
    {
        $this->price = number_format((float) $price, 1, '.', '');
        return $this;
    }

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function setPhoto(?string $photo): static
    {
        $this->photo = $photo;
        return $this;
    }
}
