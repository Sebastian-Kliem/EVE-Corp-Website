<?php

namespace App\Entity;

use App\Repository\PerformanceLedgerArchiveEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Frozen detail row of a completed ledger day, valued with the prices at the time it was archived.
 */
#[ORM\Entity(repositoryClass: PerformanceLedgerArchiveEntryRepository::class)]
#[ORM\Table(name: 'performance_ledger_archive_entry')]
#[ORM\Index(name: 'idx_ledger_archive_user_date', columns: ['user_id', 'date'])]
class PerformanceLedgerArchiveEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $date = null;

    #[ORM\Column(length: 255)]
    private string $characterName = '';

    #[ORM\Column(length: 32)]
    private string $category = '';

    #[ORM\Column]
    private int $typeId = 0;

    #[ORM\Column(length: 255)]
    private string $typeName = '';

    #[ORM\Column(type: Types::FLOAT)]
    private float $quantity = 0.0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $price = 0.0;

    #[ORM\Column(type: Types::FLOAT)]
    private float $totalValue = 0.0;

    #[ORM\Column(options: ['default' => false])]
    private bool $isWallet = false;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getDate(): ?\DateTimeImmutable
    {
        return $this->date;
    }

    public function getCharacterName(): string
    {
        return $this->characterName;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function getTypeId(): int
    {
        return $this->typeId;
    }

    public function getTypeName(): string
    {
        return $this->typeName;
    }

    public function getQuantity(): float
    {
        return $this->quantity;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function getTotalValue(): float
    {
        return $this->totalValue;
    }

    public function isWallet(): bool
    {
        return $this->isWallet;
    }
}
