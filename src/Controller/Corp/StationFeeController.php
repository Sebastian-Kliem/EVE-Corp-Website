<?php

namespace App\Controller\Corp;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeePause;
use App\Entity\StationFee\StationFeePayment;
use App\Entity\User;
use App\Repository\StationFeeMemberRepository;
use App\Repository\UserRepository;
use App\Service\StationFee\StationFeeManager;
use App\Service\StationFee\StationFeeOverviewBuilder;
use App\Service\StationFee\StationFeeValidationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Monthly station fees: every member can see them, CEOs and above record payments and manage members.
 */
#[Route('/corp/station-fees')]
// Admin only during the live review, later ROLE_MEMBER
#[IsGranted('ROLE_ADMIN')]
class StationFeeController extends AbstractController
{
    public function __construct(
        private readonly StationFeeOverviewBuilder $overviewBuilder,
        private readonly StationFeeManager $manager,
        private readonly StationFeeMemberRepository $memberRepository,
        private readonly UserRepository $userRepository,
    ) {}

    #[Route('', name: 'app_corp_station_fees', methods: ['GET'])]
    public function index(): Response
    {
        $today = new \DateTimeImmutable();

        return $this->render('corp/station_fees.html.twig', [
            'initialState' => $this->overviewBuilder->build((int) $today->format('Y'), $today, $this->_canManage()),
            'canManage' => $this->_canManage(),
        ]);
    }

    #[Route('/api/state', name: 'app_corp_station_fees_state', methods: ['GET'])]
    public function state(Request $request): JsonResponse
    {
        return $this->_stateResponse($request->query->getInt('year'));
    }

    #[Route('/api/rate', name: 'app_corp_station_fees_rate', methods: ['POST'])]
    #[IsGranted('ROLE_CEO')]
    public function setRate(Request $request): JsonResponse
    {
        $data = $this->_decodeJson($request);

        return $this->_mutate($data, function () use ($data): void {
            $this->manager->setRate((int) ($data['amount'] ?? 0), $this->_getCurrentUser(), new \DateTimeImmutable());
        });
    }

    #[Route('/api/members', name: 'app_corp_station_fees_member_add', methods: ['POST'])]
    #[IsGranted('ROLE_CEO')]
    public function addMember(Request $request): JsonResponse
    {
        $data = $this->_decodeJson($request);

        return $this->_mutate($data, function () use ($data): void {
            $user = $this->userRepository->find((int) ($data['userId'] ?? 0));
            if ($user === null) {
                throw new StationFeeValidationException('Benutzer nicht gefunden.');
            }
            $this->manager->addMember($user, $this->_parseMonth($data['startMonth'] ?? null, 'Startmonat'));
        });
    }

    #[Route('/api/members/{id}', name: 'app_corp_station_fees_member_delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_CEO')]
    public function removeMember(StationFeeMember $member, Request $request): JsonResponse
    {
        return $this->_mutate($request->query->all(), function () use ($member): void {
            $this->manager->removeMember($member);
        });
    }

    #[Route('/api/members/{id}/pauses', name: 'app_corp_station_fees_pause_add', methods: ['POST'])]
    #[IsGranted('ROLE_CEO')]
    public function addPause(StationFeeMember $member, Request $request): JsonResponse
    {
        $data = $this->_decodeJson($request);

        return $this->_mutate($data, function () use ($member, $data): void {
            $this->manager->addPause(
                $member,
                $this->_parseMonth($data['startMonth'] ?? null, 'Beginn der Pause'),
                $this->_parseOptionalMonth($data['endMonth'] ?? null, 'Ende der Pause')
            );
        });
    }

    #[Route('/api/pauses/{id}', name: 'app_corp_station_fees_pause_update', methods: ['POST'])]
    #[IsGranted('ROLE_CEO')]
    public function updatePause(StationFeePause $pause, Request $request): JsonResponse
    {
        $data = $this->_decodeJson($request);

        return $this->_mutate($data, function () use ($pause, $data): void {
            $this->manager->updatePause(
                $pause,
                $this->_parseMonth($data['startMonth'] ?? null, 'Beginn der Pause'),
                $this->_parseOptionalMonth($data['endMonth'] ?? null, 'Ende der Pause')
            );
        });
    }

    #[Route('/api/pauses/{id}', name: 'app_corp_station_fees_pause_delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_CEO')]
    public function removePause(StationFeePause $pause, Request $request): JsonResponse
    {
        return $this->_mutate($request->query->all(), function () use ($pause): void {
            $this->manager->removePause($pause);
        });
    }

    #[Route('/api/payments', name: 'app_corp_station_fees_payment_add', methods: ['POST'])]
    #[IsGranted('ROLE_CEO')]
    public function addPayment(Request $request): JsonResponse
    {
        $data = $this->_decodeJson($request);

        return $this->_mutate($data, function () use ($data): void {
            $this->manager->createPayment(
                $this->_findMember($data['memberId'] ?? null),
                (int) ($data['amount'] ?? 0),
                $this->_parseDate($data['paidAt'] ?? null),
                isset($data['note']) ? (string) $data['note'] : null,
                $this->_getCurrentUser()
            );
        });
    }

    #[Route('/api/payments/{id}', name: 'app_corp_station_fees_payment_update', methods: ['POST'])]
    #[IsGranted('ROLE_CEO')]
    public function updatePayment(StationFeePayment $payment, Request $request): JsonResponse
    {
        $data = $this->_decodeJson($request);

        return $this->_mutate($data, function () use ($payment, $data): void {
            $this->manager->updatePayment(
                $payment,
                $this->_findMember($data['memberId'] ?? null),
                (int) ($data['amount'] ?? 0),
                $this->_parseDate($data['paidAt'] ?? null),
                isset($data['note']) ? (string) $data['note'] : null
            );
        });
    }

    #[Route('/api/payments/{id}', name: 'app_corp_station_fees_payment_delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_CEO')]
    public function deletePayment(StationFeePayment $payment, Request $request): JsonResponse
    {
        return $this->_mutate($request->query->all(), function () use ($payment): void {
            $this->manager->deletePayment($payment);
        });
    }

    /**
     * Runs a write operation and answers with the refreshed state of the requested year.
     *
     * @param array<string, mixed> $data
     */
    private function _mutate(array $data, callable $operation): JsonResponse
    {
        try {
            $operation();
        } catch (StationFeeValidationException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->_stateResponse((int) ($data['year'] ?? 0));
    }

    private function _stateResponse(int $year): JsonResponse
    {
        $today = new \DateTimeImmutable();
        if ($year < 2000 || $year > 2100) {
            $year = (int) $today->format('Y');
        }

        return new JsonResponse($this->overviewBuilder->build($year, $today, $this->_canManage()));
    }

    /**
     * @return array<string, mixed>
     */
    private function _decodeJson(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    private function _findMember(mixed $memberId): StationFeeMember
    {
        $member = $this->memberRepository->find((int) $memberId);
        if ($member === null) {
            throw new StationFeeValidationException('Beitragszahler nicht gefunden.');
        }

        return $member;
    }

    /**
     * Parses a month in the format YYYY-MM.
     */
    private function _parseMonth(mixed $value, string $label): \DateTimeImmutable
    {
        $month = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m', $value) : false;
        if ($month === false || $month->format('Y-m') !== $value) {
            throw new StationFeeValidationException(sprintf('%s ist kein gültiger Monat.', $label));
        }

        return $month;
    }

    private function _parseOptionalMonth(mixed $value, string $label): ?\DateTimeImmutable
    {
        return $value === null || $value === '' ? null : $this->_parseMonth($value, $label);
    }

    /**
     * Parses a date in the format YYYY-MM-DD.
     */
    private function _parseDate(mixed $value): \DateTimeImmutable
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new StationFeeValidationException('Das Zahlungsdatum ist ungültig.');
        }

        return $date;
    }

    private function _canManage(): bool
    {
        return $this->isGranted('ROLE_CEO');
    }

    private function _getCurrentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
