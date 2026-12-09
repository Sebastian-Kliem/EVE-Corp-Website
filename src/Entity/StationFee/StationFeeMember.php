<?php

namespace App\Entity\StationFee;

use App\Entity\User;
use App\Repository\StationFeeMemberRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Member who pays the monthly station fee, starting with a given month.
 */
#[ORM\Entity(repositoryClass: StationFeeMemberRepository::class)]
#[ORM\Table(name: 'station_fee_member')]
#[ORM\UniqueConstraint(name: 'UNIQ_STATION_FEE_MEMBER_USER', fields: ['user'])]
class StationFeeMember
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** First month the fee is due, always the first day of a month. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startMonth;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, StationFeePause> */
    #[ORM\OneToMany(targetEntity: StationFeePause::class, mappedBy: 'member', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['startMonth' => 'ASC'])]
    private Collection $pauses;

    /** @var Collection<int, StationFeePayment> */
    #[ORM\OneToMany(targetEntity: StationFeePayment::class, mappedBy: 'member')]
    #[ORM\OrderBy(['paidAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $payments;

    public function __construct(User $user, \DateTimeImmutable $startMonth)
    {
        $this->user = $user;
        $this->startMonth = $startMonth;
        $this->createdAt = new \DateTimeImmutable();
        $this->pauses = new ArrayCollection();
        $this->payments = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getName(): string
    {
        return $this->user->getDisplayName();
    }

    public function getStartMonth(): \DateTimeImmutable
    {
        return $this->startMonth;
    }

    public function setStartMonth(\DateTimeImmutable $startMonth): static
    {
        $this->startMonth = $startMonth;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return Collection<int, StationFeePause>
     */
    public function getPauses(): Collection
    {
        return $this->pauses;
    }

    public function addPause(StationFeePause $pause): static
    {
        if (!$this->pauses->contains($pause)) {
            $this->pauses->add($pause);
        }

        return $this;
    }

    public function removePause(StationFeePause $pause): static
    {
        $this->pauses->removeElement($pause);

        return $this;
    }

    /**
     * @return Collection<int, StationFeePayment>
     */
    public function getPayments(): Collection
    {
        return $this->payments;
    }

    public function addPayment(StationFeePayment $payment): static
    {
        if (!$this->payments->contains($payment)) {
            $this->payments->add($payment);
        }

        return $this;
    }

    public function removePayment(StationFeePayment $payment): static
    {
        $this->payments->removeElement($payment);

        return $this;
    }
}
