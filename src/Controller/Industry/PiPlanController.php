<?php

namespace App\Controller\Industry;

use App\Entity\PiPlan;
use App\Entity\User;
use App\Repository\PiPlanRepository;
use App\Service\Pi\PiPlanService;
use App\Service\Pi\PiSdeCatalog;
use App\Service\SdeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/industry/pi/plans')]
#[IsGranted('ROLE_MEMBER')]
class PiPlanController extends AbstractController
{
    private const MAX_PLANS_PER_USER = 50;
    private const SYSTEM_SEARCH_LIMIT = 15;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PiPlanRepository $planRepository,
        private readonly PiPlanService $planService
    ) {}

    #[Route('', name: 'app_pi_plans_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $plans = [];
        foreach ($this->planRepository->findForUser($this->_user()) as $plan) {
            $plans[] = $this->_serializeSummary($plan);
        }

        return new JsonResponse($plans);
    }

    #[Route('', name: 'app_pi_plans_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->_user();
        if (count($this->planRepository->findForUser($user)) >= self::MAX_PLANS_PER_USER) {
            return new JsonResponse(['error' => sprintf('Maximal %d Pläne möglich.', self::MAX_PLANS_PER_USER)], Response::HTTP_BAD_REQUEST);
        }

        $body = $this->_decodeBody($request);
        $planets = !empty($body['fromCurrent'])
            ? $this->planService->buildPlanetsFromCurrentLayouts($user)
            : $this->planService->normalizePlanets($body['planets'] ?? []);

        $plan = (new PiPlan())
            ->setUser($user)
            ->setName($this->_cleanName($body['name'] ?? ''))
            ->setPlanets($planets);
        $this->entityManager->persist($plan);
        $this->entityManager->flush();

        return new JsonResponse($this->_serialize($plan), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'app_pi_plans_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $plan = $this->planRepository->findOneForUser($id, $this->_user());

        return $plan === null ? $this->_notFound() : new JsonResponse($this->_serialize($plan));
    }

    #[Route('/{id}', name: 'app_pi_plans_save', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function save(int $id, Request $request): JsonResponse
    {
        $plan = $this->planRepository->findOneForUser($id, $this->_user());
        if ($plan === null) {
            return $this->_notFound();
        }

        $body = $this->_decodeBody($request);
        $plan->setName($this->_cleanName($body['name'] ?? $plan->getName()));
        $plan->setPlanets($this->planService->normalizePlanets($body['planets'] ?? []));
        $this->entityManager->flush();

        return new JsonResponse($this->_serialize($plan));
    }

    #[Route('/{id}', name: 'app_pi_plans_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $plan = $this->planRepository->findOneForUser($id, $this->_user());
        if ($plan === null) {
            return $this->_notFound();
        }

        $this->entityManager->remove($plan);
        $this->entityManager->flush();

        return new JsonResponse(['success' => true]);
    }

    // Evaluates unsaved changes, so the planner shows results while editing
    #[Route('/evaluate', name: 'app_pi_plans_evaluate', methods: ['POST'])]
    public function evaluate(Request $request): JsonResponse
    {
        $body = $this->_decodeBody($request);

        return new JsonResponse($this->planService->evaluate($this->planService->normalizePlanets($body['planets'] ?? [])));
    }

    #[Route('/catalog', name: 'app_pi_plans_catalog', methods: ['GET'])]
    public function catalog(): JsonResponse
    {
        return new JsonResponse($this->planService->getCatalog($this->_user()));
    }

    // Includes wormhole systems, unlike the k-space search used for routes
    #[Route('/systems', name: 'app_pi_plans_systems', methods: ['GET'])]
    public function searchSystems(Request $request, SdeService $sdeService): JsonResponse
    {
        $query = trim((string)$request->query->get('q', ''));
        if (mb_strlen($query) < 2) {
            return new JsonResponse([]);
        }

        return new JsonResponse($sdeService->searchSolarSystems($query, self::SYSTEM_SEARCH_LIMIT));
    }

    #[Route('/systems/{systemId}/planets', name: 'app_pi_plans_system_planets', methods: ['GET'], requirements: ['systemId' => '\d+'])]
    public function systemPlanets(int $systemId, PiSdeCatalog $catalog): JsonResponse
    {
        return new JsonResponse($catalog->getSystemPlanets($systemId));
    }

    /**
     * @return array<string, mixed>
     */
    private function _serialize(PiPlan $plan): array
    {
        return $this->_serializeSummary($plan) + ['planets' => $plan->getPlanets()];
    }

    /**
     * @return array{id: ?int, name: string, planetCount: int, updatedAt: ?string}
     */
    private function _serializeSummary(PiPlan $plan): array
    {
        return [
            'id' => $plan->getId(),
            'name' => $plan->getName(),
            'planetCount' => count($plan->getPlanets()),
            'updatedAt' => $plan->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function _decodeBody(Request $request): array
    {
        $body = json_decode($request->getContent(), true);

        return is_array($body) ? $body : [];
    }

    private function _cleanName(mixed $name): string
    {
        $cleaned = mb_substr(trim(strip_tags((string)$name)), 0, 100);

        return $cleaned !== '' ? $cleaned : 'Neuer Plan';
    }

    private function _notFound(): JsonResponse
    {
        return new JsonResponse(['error' => 'Plan nicht gefunden.'], Response::HTTP_NOT_FOUND);
    }

    private function _user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
