<?php

namespace App\Controller\Wallet;

use App\Entity\User;
use App\Service\PerformanceLedgerStore;
use App\Service\PerformanceYearAggregator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/wallet/year-report')]
#[IsGranted('ROLE_MEMBER')]
class YearReportController extends AbstractController
{
    public function __construct(
        private readonly PerformanceLedgerStore $performanceLedgerStore,
        private readonly PerformanceYearAggregator $yearAggregator
    ) {}

    #[Route('', name: 'app_dashboard_year_report', methods: ['GET'])]
    public function index(): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        return $this->render('wallet/year_report.html.twig', [
            'availableYears' => $this->_findAvailableYears($currentUser),
            'currentYear' => (int)date('Y'),
        ]);
    }

    #[Route('/data/{year}', name: 'app_dashboard_year_report_data', requirements: ['year' => '\d{4}'], methods: ['GET'])]
    public function data(int $year): JsonResponse
    {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $ledger = $this->performanceLedgerStore->getLedgerForRange(
            $currentUser,
            new \DateTimeImmutable(sprintf('%d-01-01', $year)),
            new \DateTimeImmutable(sprintf('%d-12-31', $year))
        );
        $report = $this->yearAggregator->aggregate($ledger, $year);
        $firstDate = $this->performanceLedgerStore->getFirstLedgerDate($currentUser);
        $report['dataSince'] = $firstDate?->format('Y-m-d');

        return new JsonResponse($report);
    }

    /**
     * @return list<int> descending, always contains the current year
     */
    private function _findAvailableYears(User $user): array
    {
        $currentYear = (int)date('Y');
        $firstDate = $this->performanceLedgerStore->getFirstLedgerDate($user);
        $firstYear = $firstDate !== null ? min((int)$firstDate->format('Y'), $currentYear) : $currentYear;

        $years = [];
        for ($year = $currentYear; $year >= $firstYear; $year--) {
            $years[] = $year;
        }

        return $years;
    }
}
