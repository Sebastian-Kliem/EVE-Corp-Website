<?php

namespace App\Service\StationFee;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeePause;
use App\Entity\StationFee\StationFeePayment;
use App\Entity\StationFee\StationFeeRate;
use App\Entity\User;
use App\Repository\StationFeeMemberRepository;
use App\Repository\StationFeeRateRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Write operations of the station fee management, including validation.
 */
class StationFeeManager
{
    private const NOTE_MAX_LENGTH = 255;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StationFeeMemberRepository $memberRepository,
        private readonly StationFeeRateRepository $rateRepository,
        private readonly UserRepository $userRepository,
        private readonly RoleHierarchyInterface $roleHierarchy,
    ) {}

    /**
     * Unlocked users (ROLE_MEMBER or higher) who do not pay the fee yet, sorted by name.
     *
     * @return User[]
     */
    public function getEligibleUsers(): array
    {
        $memberUserIds = [];
        foreach ($this->memberRepository->findAll() as $member) {
            $memberUserIds[$member->getUser()->getId()] = true;
        }

        $eligibleUsers = [];
        foreach ($this->userRepository->findBy([], ['username' => 'ASC']) as $user) {
            if (!isset($memberUserIds[$user->getId()]) && $this->isUnlockedMember($user)) {
                $eligibleUsers[] = $user;
            }
        }

        return $eligibleUsers;
    }

    public function addMember(User $user, \DateTimeImmutable $startMonth): StationFeeMember
    {
        if (!$this->isUnlockedMember($user)) {
            throw new StationFeeValidationException('Nur freigeschaltete Member können Beiträge zahlen.');
        }
        if ($this->memberRepository->findOneBy(['user' => $user]) !== null) {
            throw new StationFeeValidationException(sprintf('%s ist bereits als Beitragszahler eingetragen.', $user->getDisplayName()));
        }

        $member = new StationFeeMember($user, StationFeeCalculator::monthOf($startMonth));
        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $member;
    }

    public function removeMember(StationFeeMember $member): void
    {
        if (!$member->getPayments()->isEmpty()) {
            throw new StationFeeValidationException('Beitragszahler mit Zahlungen können nicht entfernt werden. Bitte stattdessen pausieren.');
        }

        $this->entityManager->remove($member);
        $this->entityManager->flush();
    }

    public function addPause(StationFeeMember $member, \DateTimeImmutable $startMonth, ?\DateTimeImmutable $endMonth): StationFeePause
    {
        $pause = new StationFeePause($member, StationFeeCalculator::monthOf($startMonth));
        $this->_applyPauseRange($pause, $startMonth, $endMonth);
        $member->addPause($pause);
        $this->entityManager->persist($pause);
        $this->entityManager->flush();

        return $pause;
    }

    public function updatePause(StationFeePause $pause, \DateTimeImmutable $startMonth, ?\DateTimeImmutable $endMonth): void
    {
        $this->_applyPauseRange($pause, $startMonth, $endMonth);
        $this->entityManager->flush();
    }

    public function removePause(StationFeePause $pause): void
    {
        $pause->getMember()->removePause($pause);
        $this->entityManager->remove($pause);
        $this->entityManager->flush();
    }

    /**
     * Sets the fee for the next month; without any rate yet it applies to the current month.
     */
    public function setRate(int $amount, User $changedBy, \DateTimeImmutable $today): StationFeeRate
    {
        if ($amount <= 0) {
            throw new StationFeeValidationException('Der Monatsbeitrag muss größer als 0 ISK sein.');
        }

        $currentMonth = StationFeeCalculator::monthOf($today);
        $validFrom = $this->rateRepository->count([]) === 0 ? $currentMonth : $currentMonth->modify('+1 month');

        $rate = $this->rateRepository->findOneByValidFrom($validFrom);
        if ($rate === null) {
            $rate = new StationFeeRate($amount, $validFrom, $changedBy);
            $this->entityManager->persist($rate);
        } else {
            $rate->setAmount($amount)->setCreatedBy($changedBy);
        }

        $this->entityManager->flush();

        return $rate;
    }

    public function createPayment(StationFeeMember $member, int $amount, \DateTimeImmutable $paidAt, ?string $note, User $createdBy): StationFeePayment
    {
        $this->_assertValidPayment($amount, $note);

        $payment = new StationFeePayment($member, $amount, $paidAt);
        $payment->setNote($this->_normalizeNote($note))
            ->setSource(StationFeePayment::SOURCE_MANUAL)
            ->setCreatedBy($createdBy);

        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        return $payment;
    }

    public function updatePayment(StationFeePayment $payment, StationFeeMember $member, int $amount, \DateTimeImmutable $paidAt, ?string $note): void
    {
        $this->_assertValidPayment($amount, $note);

        $payment->setMember($member)
            ->setAmount($amount)
            ->setPaidAt($paidAt)
            ->setNote($this->_normalizeNote($note));

        $this->entityManager->flush();
    }

    public function deletePayment(StationFeePayment $payment): void
    {
        $payment->getMember()->removePayment($payment);
        $this->entityManager->remove($payment);
        $this->entityManager->flush();
    }

    public function isUnlockedMember(User $user): bool
    {
        return in_array('ROLE_MEMBER', $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    private function _applyPauseRange(StationFeePause $pause, \DateTimeImmutable $startMonth, ?\DateTimeImmutable $endMonth): void
    {
        $startMonth = StationFeeCalculator::monthOf($startMonth);
        $endMonth = $endMonth !== null ? StationFeeCalculator::monthOf($endMonth) : null;

        if ($endMonth !== null && $endMonth < $startMonth) {
            throw new StationFeeValidationException('Das Ende der Pause darf nicht vor ihrem Beginn liegen.');
        }

        foreach ($pause->getMember()->getPauses() as $otherPause) {
            if ($otherPause === $pause) {
                continue;
            }
            if ($this->_rangesOverlap($startMonth, $endMonth, $otherPause->getStartMonth(), $otherPause->getEndMonth())) {
                throw new StationFeeValidationException('Die Pause überschneidet sich mit einer bestehenden Pause.');
            }
        }

        $pause->setStartMonth($startMonth)->setEndMonth($endMonth);
    }

    private function _rangesOverlap(\DateTimeImmutable $firstStart, ?\DateTimeImmutable $firstEnd, \DateTimeImmutable $secondStart, ?\DateTimeImmutable $secondEnd): bool
    {
        $firstEndsBeforeSecond = $firstEnd !== null && $firstEnd < $secondStart;
        $secondEndsBeforeFirst = $secondEnd !== null && $secondEnd < $firstStart;

        return !$firstEndsBeforeSecond && !$secondEndsBeforeFirst;
    }

    private function _assertValidPayment(int $amount, ?string $note): void
    {
        if ($amount === 0) {
            throw new StationFeeValidationException('Der Betrag darf nicht 0 ISK sein.');
        }
        if ($note !== null && mb_strlen(trim($note)) > self::NOTE_MAX_LENGTH) {
            throw new StationFeeValidationException(sprintf('Die Notiz darf höchstens %d Zeichen lang sein.', self::NOTE_MAX_LENGTH));
        }
    }

    private function _normalizeNote(?string $note): ?string
    {
        $note = $note !== null ? trim($note) : '';

        return $note === '' ? null : $note;
    }
}
