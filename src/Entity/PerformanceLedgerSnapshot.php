<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Precalculated base performance ledger per user (without exclusions and manual entries).
 */
#[ORM\Entity]
#[ORM\Table(name: 'performance_ledger_snapshot')]
class PerformanceLedgerSnapshot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(type: Types::JSON)]
    private array $ledger = [];

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $rangeStart = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $calculatedAt = null;

    // Days up to this date are frozen in performance_ledger_archive_entry
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $archivedUntil = null;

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

    public function getLedger(): array
    {
        return $this->ledger;
    }

    public function setLedger(array $ledger): static
    {
        $this->ledger = $ledger;
        return $this;
    }

    public function getRangeStart(): ?\DateTimeImmutable
    {
        return $this->rangeStart;
    }

    public function setRangeStart(\DateTimeImmutable $rangeStart): static
    {
        $this->rangeStart = $rangeStart;
        return $this;
    }

    public function getCalculatedAt(): ?\DateTimeImmutable
    {
        return $this->calculatedAt;
    }

    public function setCalculatedAt(\DateTimeImmutable $calculatedAt): static
    {
        $this->calculatedAt = $calculatedAt;
        return $this;
    }

    public function getArchivedUntil(): ?\DateTimeImmutable
    {
        return $this->archivedUntil;
    }

    public function setArchivedUntil(?\DateTimeImmutable $archivedUntil): static
    {
        $this->archivedUntil = $archivedUntil;
        return $this;
    }
}
