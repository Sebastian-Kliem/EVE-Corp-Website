<?php

namespace App\Controller\Wallet;

use App\Entity\EveCharacter;
use App\Entity\User;
use App\Service\Pvp\PvpReportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/wallet/pvp')]
#[IsGranted('ROLE_MEMBER')]
class PvpController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PvpReportService $pvpReportService
    ) {}

    #[Route('', name: 'app_dashboard_pvp_overview', methods: ['GET'])]
    public function index(): Response
    {
        $characterNames = [];
        foreach ($this->_getCharacters() as $character) {
            $characterNames[] = (string)$character->getName();
        }
        sort($characterNames, SORT_STRING | SORT_FLAG_CASE);

        return $this->render('wallet/pvp.html.twig', [
            'characterNames' => $characterNames,
            'currentYear' => (int)date('Y'),
        ]);
    }

    #[Route('/data', name: 'app_dashboard_pvp_data', methods: ['GET'])]
    public function data(Request $request): JsonResponse
    {
        $yearParameter = $request->query->get('year', '');
        $year = ctype_digit((string)$yearParameter) ? (int)$yearParameter : null;

        return new JsonResponse($this->pvpReportService->buildOverview($this->_getCharacters(), $year));
    }

    #[Route('/killmail/{killmailId}', name: 'app_dashboard_pvp_killmail', requirements: ['killmailId' => '\d+'], methods: ['GET'])]
    public function killmail(string $killmailId): JsonResponse
    {
        $detail = $this->pvpReportService->buildDetail($this->_getCharacters(), $killmailId);
        if ($detail === null) {
            return new JsonResponse(['error' => 'Killmail nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($detail);
    }

    /**
     * @return EveCharacter[]
     */
    private function _getCharacters(): array
    {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User) {
            return [];
        }

        return $this->entityManager->getRepository(EveCharacter::class)->findBy(['user' => $currentUser]);
    }
}
