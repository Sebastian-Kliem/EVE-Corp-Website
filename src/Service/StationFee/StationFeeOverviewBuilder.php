<?php

namespace App\Service\StationFee;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeePayment;
use App\Entity\StationFee\StationFeeRate;
use App\Repository\StationFeeMemberRepository;
use App\Repository\StationFeePaymentRepository;
use App\Repository\StationFeeRateRepository;

/**
 * Builds the read model of the station fee page: rate, summary, members with balances, year matrix and payments.
 */
class StationFeeOverviewBuilder
{
    private const MONTH_FORMAT = 'Y-m';

    public function __construct(
        private readonly StationFeeMemberRepository $memberRepository,
        private readonly StationFeeRateRepository $rateRepository,
        private readonly StationFeePaymentRepository $paymentRepository,
        private readonly StationFeeCalculator $calculator,
        private readonly StationFeeManager $manager,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(int $year, \DateTimeImmutable $today, bool $canManage): array
    {
        $currentMonth = StationFeeCalculator::monthOf($today);
        $rates = $this->rateRepository->findAllOrdered();
        $members = $this->memberRepository->findAllOrderedByName();
        $payments = $this->paymentRepository->findAllNewestFirst();

        $serializedMembers = [];
        foreach ($members as $member) {
            $serializedMembers[] = $this->_serializeMember($member, $rates, $year, $currentMonth);
        }

        return [
            'year' => $year,
            'years' => $this->_collectYears($members, $payments, $currentMonth),
            'currentMonth' => $currentMonth->format(self::MONTH_FORMAT),
            'rate' => $this->_serializeRate($rates, $currentMonth),
            'summary' => $this->_buildSummary($serializedMembers, $payments, $rates, $members, $year, $currentMonth),
            'members' => $serializedMembers,
            'payments' => $this->_serializePayments($payments, $year),
            'eligibleUsers' => $canManage ? $this->_serializeEligibleUsers() : [],
        ];
    }

    /**
     * @param StationFeeRate[] $rates
     *
     * @return array<string, mixed>
     */
    private function _serializeMember(StationFeeMember $member, array $rates, int $year, \DateTimeImmutable $currentMonth): array
    {
        $balance = $this->calculator->calculateBalance($member, $rates, $currentMonth);

        $pauses = [];
        foreach ($member->getPauses() as $pause) {
            $pauses[] = [
                'id' => $pause->getId(),
                'startMonth' => $pause->getStartMonth()->format(self::MONTH_FORMAT),
                'endMonth' => $pause->getEndMonth()?->format(self::MONTH_FORMAT),
            ];
        }

        return [
            'id' => $member->getId(),
            'name' => $member->getName(),
            'startMonth' => $member->getStartMonth()->format(self::MONTH_FORMAT),
            'pausedNow' => $this->calculator->isPausedInMonth($member, $currentMonth),
            'pauses' => $pauses,
            'paid' => $balance['paid'],
            'due' => $balance['due'],
            'balance' => $balance['balance'],
            'paidUntil' => $balance['paidUntil']?->format(self::MONTH_FORMAT),
            'months' => $this->_buildYearMonths($member, $rates, $year),
        ];
    }

    /**
     * One entry per month of the year: payments booked in that month and the fee due.
     *
     * @param StationFeeRate[] $rates
     *
     * @return list<array{month: string, paid: int, due: int, paused: bool, beforeStart: bool}>
     */
    private function _buildYearMonths(StationFeeMember $member, array $rates, int $year): array
    {
        $paidByMonth = [];
        foreach ($member->getPayments() as $payment) {
            $monthKey = $payment->getPaidAt()->format(self::MONTH_FORMAT);
            $paidByMonth[$monthKey] = ($paidByMonth[$monthKey] ?? 0) + $payment->getAmount();
        }

        $months = [];
        for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++) {
            $month = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $monthNumber));
            $monthKey = $month->format(self::MONTH_FORMAT);
            $months[] = [
                'month' => $monthKey,
                'paid' => $paidByMonth[$monthKey] ?? 0,
                'due' => $this->calculator->getDueForMonth($member, $rates, $month),
                'paused' => $this->calculator->isPausedInMonth($member, $month),
                'beforeStart' => $month < $member->getStartMonth(),
            ];
        }

        return $months;
    }

    /**
     * @param StationFeeRate[] $rates
     *
     * @return array<string, mixed>
     */
    private function _serializeRate(array $rates, \DateTimeImmutable $currentMonth): array
    {
        $upcoming = null;
        $history = [];
        foreach ($rates as $rate) {
            $history[] = [
                'amount' => $rate->getAmount(),
                'validFrom' => $rate->getValidFrom()->format(self::MONTH_FORMAT),
                'changedBy' => $rate->getCreatedBy()?->getDisplayName(),
            ];
            if ($upcoming === null && $rate->getValidFrom() > $currentMonth) {
                $upcoming = ['amount' => $rate->getAmount(), 'validFrom' => $rate->getValidFrom()->format(self::MONTH_FORMAT)];
            }
        }

        return [
            'current' => $this->calculator->getRateForMonth($rates, $currentMonth),
            'upcoming' => $upcoming,
            'history' => array_reverse($history),
        ];
    }

    /**
     * @param list<array<string, mixed>> $serializedMembers
     * @param StationFeePayment[] $payments
     * @param StationFeeRate[] $rates
     * @param StationFeeMember[] $members
     *
     * @return array<string, int>
     */
    private function _buildSummary(array $serializedMembers, array $payments, array $rates, array $members, int $year, \DateTimeImmutable $currentMonth): array
    {
        $expectedThisMonth = 0;
        foreach ($members as $member) {
            $expectedThisMonth += $this->calculator->getDueForMonth($member, $rates, $currentMonth);
        }

        $activeMembers = 0;
        $pausedMembers = 0;
        $outstanding = 0;
        $credit = 0;
        foreach ($serializedMembers as $serializedMember) {
            if ($serializedMember['pausedNow']) {
                $pausedMembers++;
            } else {
                $activeMembers++;
            }
            if ($serializedMember['balance'] < 0) {
                $outstanding -= $serializedMember['balance'];
            } else {
                $credit += $serializedMember['balance'];
            }
        }

        $receivedThisMonth = 0;
        $receivedThisYear = 0;
        foreach ($payments as $payment) {
            if ((int) $payment->getPaidAt()->format('Y') === $year) {
                $receivedThisYear += $payment->getAmount();
            }
            if (StationFeeCalculator::monthOf($payment->getPaidAt()) == $currentMonth) {
                $receivedThisMonth += $payment->getAmount();
            }
        }

        return [
            'activeMembers' => $activeMembers,
            'pausedMembers' => $pausedMembers,
            'expectedThisMonth' => $expectedThisMonth,
            'receivedThisMonth' => $receivedThisMonth,
            'receivedThisYear' => $receivedThisYear,
            'outstanding' => $outstanding,
            'credit' => $credit,
        ];
    }

    /**
     * @param StationFeePayment[] $payments
     *
     * @return list<array<string, mixed>>
     */
    private function _serializePayments(array $payments, int $year): array
    {
        $serialized = [];
        foreach ($payments as $payment) {
            if ((int) $payment->getPaidAt()->format('Y') !== $year) {
                continue;
            }
            $serialized[] = [
                'id' => $payment->getId(),
                'memberId' => $payment->getMember()->getId(),
                'memberName' => $payment->getMember()->getName(),
                'amount' => $payment->getAmount(),
                'paidAt' => $payment->getPaidAt()->format('Y-m-d'),
                'note' => $payment->getNote() ?? '',
                'source' => $payment->getSource(),
                'createdBy' => $payment->getCreatedBy()?->getDisplayName(),
                'createdAt' => $payment->getCreatedAt()->format('d.m.Y H:i'),
            ];
        }

        return $serialized;
    }

    /**
     * Years with members or payments, always including the current year.
     *
     * @param StationFeeMember[] $members
     * @param StationFeePayment[] $payments
     *
     * @return list<int>
     */
    private function _collectYears(array $members, array $payments, \DateTimeImmutable $currentMonth): array
    {
        $years = [(int) $currentMonth->format('Y') => true];
        foreach ($members as $member) {
            $years[(int) $member->getStartMonth()->format('Y')] = true;
        }
        foreach ($payments as $payment) {
            $years[(int) $payment->getPaidAt()->format('Y')] = true;
        }

        $firstYear = min(array_keys($years));
        $lastYear = max(array_keys($years));

        $allYears = [];
        for ($year = $lastYear; $year >= $firstYear; $year--) {
            $allYears[] = $year;
        }

        return $allYears;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function _serializeEligibleUsers(): array
    {
        $users = [];
        foreach ($this->manager->getEligibleUsers() as $user) {
            $users[] = ['id' => (int) $user->getId(), 'name' => $user->getDisplayName()];
        }

        return $users;
    }
}
