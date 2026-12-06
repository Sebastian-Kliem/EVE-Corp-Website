<?php

namespace App\Entity;

use App\Repository\PiPlanRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * PI layout planned on material level: which character produces what on which planet.
 * Planets need not be owned yet, so a plan can start from scratch.
 */
#[ORM\Entity(repositoryClass: PiPlanRepository::class)]
#[ORM\HasLifecycleCallbacks]
class PiPlan
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 100)]
    private string $name = '';

    /**
     * @var list<array<string, mixed>> planet entries with their production lines
     */
    #[ORM\Column(type: 'json')]
    private array $planets = [];

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\PrePersist]
    public function initTimestamps(): void
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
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

    /**
     * @return list<array<string, mixed>>
     */
    public function getPlanets(): array
    {
        return $this->planets;
    }

    /**
     * @param list<array<string, mixed>> $planets
     */
    public function setPlanets(array $planets): static
    {
        $this->planets = $planets;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
