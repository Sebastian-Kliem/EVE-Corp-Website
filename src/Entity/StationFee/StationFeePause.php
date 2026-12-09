<?php

namespace App\Entity\StationFee;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Months in which an inactive member owes no fee; an open pause has no end month.
 */
#[ORM\Entity]
#[ORM\Table(name: 'station_fee_pause')]
class StationFeePause
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: StationFeeMember::class, inversedBy: 'pauses')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private StationFeeMember $member;

    /** First paused month (inclusive). */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startMonth;

    /** Last paused month (inclusive), null while the pause is open. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endMonth;

    public function __construct(StationFeeMember $member, \DateTimeImmutable $startMonth, ?\DateTimeImmutable $endMonth = null)
    {
        $this->member = $member;
        $this->startMonth = $startMonth;
        $this->endMonth = $endMonth;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMember(): StationFeeMember
    {
        return $this->member;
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

    public function getEndMonth(): ?\DateTimeImmutable
    {
        return $this->endMonth;
    }

    public function setEndMonth(?\DateTimeImmutable $endMonth): static
    {
        $this->endMonth = $endMonth;

        return $this;
    }

    public function coversMonth(\DateTimeImmutable $month): bool
    {
        if ($month < $this->startMonth) {
            return false;
        }

        return $this->endMonth === null || $month <= $this->endMonth;
    }
}
