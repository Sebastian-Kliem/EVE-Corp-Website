<?php

namespace App\Entity\StationFee;

use App\Entity\User;
use App\Repository\StationFeeRateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Monthly fee per member, valid from a month until the next rate starts.
 */
#[ORM\Entity(repositoryClass: StationFeeRateRepository::class)]
#[ORM\Table(name: 'station_fee_rate')]
#[ORM\UniqueConstraint(name: 'UNIQ_STATION_FEE_RATE_VALID_FROM', fields: ['validFrom'])]
class StationFeeRate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Fee in whole ISK. */
    #[ORM\Column(type: 'bigint_int')]
    private int $amount;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $validFrom;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(int $amount, \DateTimeImmutable $validFrom, ?User $createdBy = null)
    {
        $this->amount = $amount;
        $this->validFrom = $validFrom;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function setAmount(int $amount): static
    {
        $this->amount = $amount;

        return $this;
    }

    public function getValidFrom(): \DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): static
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
