<?php

namespace App\Service\StationFee;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeeRate;

/**
 * Computes what a member owes per month, the balance and how far the payments cover the fee.
 */
class StationFeeCalculator
{
    /** Upper bound when projecting prepayments into the future. */
    private const MAX_PROJECTED_MONTHS = 120;

    /**
     * Normalizes a date to the first day of its month (midnight, UTC-independent).
     */
    public static function monthOf(\DateTimeInterface $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-01'));
    }

    /**
     * @param StationFeeRate[] $rates sorted by validFrom ascending
     */
    public function getRateForMonth(array $rates, \DateTimeImmutable $month): int
    {
        $amount = 0;
        foreach ($rates as $rate) {
            if ($rate->getValidFrom() > $month) {
                break;
            }
            $amount = $rate->getAmount();
        }

        return $amount;
    }

    public function isPausedInMonth(StationFeeMember $member, \DateTimeImmutable $month): bool
    {
        foreach ($member->getPauses() as $pause) {
            if ($pause->coversMonth($month)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param StationFeeRate[] $rates sorted by validFrom ascending
     */
    public function getDueForMonth(StationFeeMember $member, array $rates, \DateTimeImmutable $month): int
    {
        if ($month < $member->getStartMonth() || $this->isPausedInMonth($member, $month)) {
            return 0;
        }

        return $this->getRateForMonth($rates, $month);
    }

    /**
     * Sum of all payments, regardless of date (prepayments count right away).
     */
    public function getPaidTotal(StationFeeMember $member): int
    {
        $total = 0;
        foreach ($member->getPayments() as $payment) {
            $total += $payment->getAmount();
        }

        return $total;
    }

    /**
     * Fee owed from the start month up to and including the given month.
     *
     * @param StationFeeRate[] $rates sorted by validFrom ascending
     */
    public function getDueTotal(StationFeeMember $member, array $rates, \DateTimeImmutable $untilMonth): int
    {
        $total = 0;
        $month = $member->getStartMonth();
        while ($month <= $untilMonth) {
            $total += $this->getDueForMonth($member, $rates, $month);
            $month = $month->modify('+1 month');
        }

        return $total;
    }

    /**
     * Last month with a fee that the payments fully cover, null if not even the first one is covered.
     *
     * @param StationFeeRate[] $rates sorted by validFrom ascending
     */
    public function getPaidUntil(StationFeeMember $member, array $rates, int $paidTotal): ?\DateTimeImmutable
    {
        $paidUntil = null;
        $remaining = $paidTotal;
        $month = $member->getStartMonth();

        for ($index = 0; $index < self::MAX_PROJECTED_MONTHS; $index++) {
            $due = $this->getDueForMonth($member, $rates, $month);
            if ($due > 0) {
                if ($remaining < $due) {
                    break;
                }
                $remaining -= $due;
                $paidUntil = $month;
            }
            $month = $month->modify('+1 month');
        }

        return $paidUntil;
    }

    /**
     * @param StationFeeRate[] $rates sorted by validFrom ascending
     *
     * @return array{paid: int, due: int, balance: int, paidUntil: ?\DateTimeImmutable}
     */
    public function calculateBalance(StationFeeMember $member, array $rates, \DateTimeImmutable $currentMonth): array
    {
        $paid = $this->getPaidTotal($member);
        $due = $this->getDueTotal($member, $rates, $currentMonth);

        return [
            'paid' => $paid,
            'due' => $due,
            'balance' => $paid - $due,
            'paidUntil' => $this->getPaidUntil($member, $rates, $paid),
        ];
    }
}
