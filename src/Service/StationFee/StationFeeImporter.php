<?php

namespace App\Service\StationFee;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeePause;
use App\Entity\StationFee\StationFeePayment;
use App\Entity\StationFee\StationFeeRate;
use App\Entity\User;
use App\Repository\StationFeeMemberRepository;
use App\Repository\StationFeeRateRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * One-time import of the spreadsheet payment table: rates, members, pauses of inactive members and payments.
 */
class StationFeeImporter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StationFeeMemberRepository $memberRepository,
        private readonly StationFeeRateRepository $rateRepository,
    ) {}

    /**
     * @param array{rates: array<string, int>, members: list<array{name: string, inactive: bool, payments: array<string, int>}>} $spreadsheet
     * @param array<string, User> $usersByName spreadsheet name => user; unmapped members are skipped
     *
     * @return list<array{name: string, user: ?string, payments: int, total: int, pauseFrom: ?string}>
     */
    public function import(array $spreadsheet, array $usersByName, bool $persist): array
    {
        if ($spreadsheet['rates'] === []) {
            throw new \RuntimeException('Die Tabelle enthält keine Monate.');
        }

        $months = array_keys($spreadsheet['rates']);
        sort($months);
        $firstMonth = $this->_toMonth($months[0]);

        $this->_importRates($spreadsheet['rates']);

        $report = [];
        foreach ($spreadsheet['members'] as $row) {
            $user = $usersByName[$row['name']] ?? null;
            if ($user === null) {
                $report[] = ['name' => $row['name'], 'user' => null, 'payments' => 0, 'total' => 0, 'pauseFrom' => null];
                continue;
            }
            $report[] = $this->_importMember($row, $user, $firstMonth, $months);
        }

        if ($persist) {
            $this->entityManager->flush();
        }

        return $report;
    }

    /**
     * Creates a rate whenever the target fee changes; existing rates stay untouched.
     *
     * @param array<string, int> $ratesByMonth
     */
    private function _importRates(array $ratesByMonth): void
    {
        ksort($ratesByMonth);
        $previousAmount = null;
        foreach ($ratesByMonth as $monthKey => $amount) {
            if ($amount === $previousAmount) {
                continue;
            }
            $previousAmount = $amount;
            $month = $this->_toMonth($monthKey);
            if ($this->rateRepository->findOneByValidFrom($month) === null) {
                $this->entityManager->persist(new StationFeeRate($amount, $month));
            }
        }
    }

    /**
     * @param array{name: string, inactive: bool, payments: array<string, int>} $row
     * @param list<string> $months
     *
     * @return array{name: string, user: ?string, payments: int, total: int, pauseFrom: ?string}
     */
    private function _importMember(array $row, User $user, \DateTimeImmutable $firstMonth, array $months): array
    {
        $member = $this->memberRepository->findOneBy(['user' => $user]);
        if ($member === null) {
            $member = new StationFeeMember($user, $firstMonth);
            $this->entityManager->persist($member);
        }

        $total = 0;
        foreach ($row['payments'] as $monthKey => $amount) {
            $month = $this->_toMonth($monthKey);
            $payment = new StationFeePayment($member, $amount, $month);
            $payment->setSource(StationFeePayment::SOURCE_IMPORT)
                ->setNote(sprintf('Import aus Tabelle (%s)', $month->format('m/Y')));
            $this->entityManager->persist($payment);
            $total += $amount;
        }

        $pauseFrom = null;
        if ($row['inactive'] && $member->getPauses()->isEmpty()) {
            $pauseFrom = $this->_getPauseStart($row['payments'], $months);
            $pause = new StationFeePause($member, $pauseFrom);
            $member->addPause($pause);
            $this->entityManager->persist($pause);
        }

        return [
            'name' => $row['name'],
            'user' => $user->getDisplayName(),
            'payments' => count($row['payments']),
            'total' => $total,
            'pauseFrom' => $pauseFrom?->format('Y-m'),
        ];
    }

    /**
     * Inactive members are paused from the month after their last payment.
     *
     * @param array<string, int> $payments
     * @param list<string> $months
     */
    private function _getPauseStart(array $payments, array $months): \DateTimeImmutable
    {
        if ($payments === []) {
            return $this->_toMonth($months[0]);
        }

        $paidMonths = array_keys($payments);
        sort($paidMonths);

        return $this->_toMonth((string) end($paidMonths))->modify('+1 month');
    }

    private function _toMonth(string $monthKey): \DateTimeImmutable
    {
        return new \DateTimeImmutable($monthKey . '-01');
    }
}
