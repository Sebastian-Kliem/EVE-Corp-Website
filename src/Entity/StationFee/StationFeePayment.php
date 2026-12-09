<?php

namespace App\Entity\StationFee;

use App\Entity\User;
use App\Repository\StationFeePaymentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fee payment of a member, entered manually, imported or (later) read from the corp wallet.
 */
#[ORM\Entity(repositoryClass: StationFeePaymentRepository::class)]
#[ORM\Table(name: 'station_fee_payment')]
#[ORM\UniqueConstraint(name: 'UNIQ_STATION_FEE_PAYMENT_JOURNAL', fields: ['journalRefId'])]
#[ORM\HasLifecycleCallbacks]
class StationFeePayment
{
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_IMPORT = 'import';
    public const SOURCE_WALLET = 'wallet';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: StationFeeMember::class, inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private StationFeeMember $member;

    /** Amount in whole ISK. */
    #[ORM\Column(type: 'bigint_int')]
    private int $amount;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $paidAt;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(length: 16)]
    private string $source = self::SOURCE_MANUAL;

    /** Corp wallet journal entry the payment was taken from, prevents double booking. */
    #[ORM\Column(type: 'bigint_int', nullable: true)]
    private ?int $journalRefId = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(StationFeeMember $member, int $amount, \DateTimeImmutable $paidAt)
    {
        $this->member = $member;
        $this->amount = $amount;
        $this->paidAt = $paidAt;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $member->addPayment($this);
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

    public function getMember(): StationFeeMember
    {
        return $this->member;
    }

    public function setMember(StationFeeMember $member): static
    {
        if ($member === $this->member) {
            return $this;
        }

        $this->member->removePayment($this);
        $this->member = $member;
        $member->addPayment($this);

        return $this;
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

    public function getPaidAt(): \DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function setPaidAt(\DateTimeImmutable $paidAt): static
    {
        $this->paidAt = $paidAt;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getJournalRefId(): ?int
    {
        return $this->journalRefId;
    }

    public function setJournalRefId(?int $journalRefId): static
    {
        $this->journalRefId = $journalRefId;

        return $this;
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

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
