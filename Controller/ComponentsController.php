<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Controller;

use App\Bundles\pqr\Service\PqrPublicLookupService;
use App\Bundles\pqr\Service\PqrService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;
use App\Security\Attribute\LegacyPublicEndpoint;

#[Route('/components', name: 'components_')]
class ComponentsController extends AbstractController
{
    #[LegacyPublicEndpoint]
    #[Route('/autocomplete/list', name: 'getListDataForAutocomplete', methods: ['GET'])]
    public function getListDataForAutocomplete(
        Request $request,
        PqrPublicLookupService $lookupService,
    ): JsonResponse {
        try {
            $queryData = $request->query->all('data');
            $data      = $lookupService->autocomplete(
                (string) $request->query->get('name'),
                isset($queryData['term']) ? (string) $queryData['term'] : null,
                isset($queryData['id']) ? (int) $queryData['id'] : null,
            );
        } catch (Throwable) {
            $data = [];
        }

        return new JsonResponse([
            'results' => $data,
        ]);
    }

    #[LegacyPublicEndpoint]
    #[Route('/autocomplete/find', name: 'findDataForAutocomplete', methods: ['GET'])]
    public function findDataForAutocomplete(
        Request $request,
        PqrService $pqrService,
    ): JsonResponse {
        try {
            $data = $pqrService->findDataForAutocomplete(
                $request->query->get('type'),
                $request->query->all('data'),
            );
        } catch (Throwable) {
            $data = [];
        }

        return new JsonResponse([
            'results' => $data,
        ]);
    }
}
