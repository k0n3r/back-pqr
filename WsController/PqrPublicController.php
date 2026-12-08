<?php

declare(strict_types=1);

namespace App\Bundles\pqr\WsController;

use App\Bundles\pqr\Service\PqrPublicLookupService;
use App\Bundles\pqr\Service\PqrPublicSubmissionService;
use App\EventSubscriber\middlewares\RateLimited;
use App\Exception\MissingParameterException;
use App\Service\JsonResponseService;
use App\Service\Security\RecaptchaVerifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Formulario público de PQR en la zona /api/ws (prefijo en Resources/config/routes.yaml):
 * anónimo, sin token de funcionario. Ver docs/planes/acceso-publico-api.md (F2).
 */
final class PqrPublicController extends AbstractController
{
    /**
     * Acción de reCAPTCHA v3 del formulario de radicación de PQR: la envía la plantilla
     * Services/controllers/templates/formPqr.js.php y la exige submit().
     */
    public const string RECAPTCHA_ACTION = 'pqr_submit';

    public function __construct(
        private readonly PqrPublicSubmissionService $submissionService,
        private readonly PqrPublicLookupService $lookupService,
        private readonly JsonResponseService $json,
    ) {
    }

    #[Route('/files', name: 'upload_file', methods: ['POST'])]
    #[RateLimited('public_upload_by_ip')]
    public function uploadFile(Request $request): JsonResponse
    {
        try {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                throw new MissingParameterException('The file is required');
            }

            return $this->json->success(
                $this->submissionService->uploadAttachment($file, (string) $request->request->get('field')),
            );
        } catch (Throwable $th) {
            return $this->json->exception($th);
        }
    }

    #[Route('/files/{ref}', name: 'discard_file', methods: ['DELETE'])]
    #[RateLimited('public_upload_by_ip')]
    public function discardFile(string $ref): JsonResponse
    {
        $this->submissionService->discardAttachment($ref);

        return $this->json->success();
    }

    #[Route('/documents', name: 'submit', methods: ['POST'])]
    #[RateLimited('pqr_webservice_by_ip')]
    public function submit(Request $request, RecaptchaVerifier $recaptchaVerifier): JsonResponse
    {
        try {
            if ($recaptchaVerifier->isEnabled()) {
                $recaptchaVerifier->verify(
                    (string) $request->request->get('tokenRecaptcha'),
                    self::RECAPTCHA_ACTION,
                );
            }

            return $this->json->success($this->submissionService->submit($request->request->all()));
        } catch (Throwable $th) {
            return $this->json->exception($th);
        }
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    #[RateLimited('pqr_status_by_ip')]
    public function status(Request $request): JsonResponse
    {
        try {
            $number = trim((string) $request->query->get('numero'));
            if ($number === '') {
                throw new MissingParameterException('The filing number is required');
            }

            return $this->json->success(
                $this->lookupService->searchByNumber($number, (string) $request->query->get('sys_email')),
            );
        } catch (Throwable $th) {
            return $this->json->exception($th);
        }
    }

    #[Route('/timeline', name: 'timeline', methods: ['GET'])]
    #[RateLimited('pqr_timeline_by_ip')]
    public function timeline(Request $request): JsonResponse
    {
        try {
            return $this->json->success($this->lookupService->timeline((string) $request->query->get('data')));
        } catch (Throwable $th) {
            return $this->json->exception($th);
        }
    }

    #[Route('/fields/{name}/options', name: 'field_options', methods: ['GET'])]
    #[RateLimited('pqr_autocomplete_by_ip')]
    public function fieldOptions(string $name, Request $request): JsonResponse
    {
        try {
            $id   = $request->query->getInt('id') ?: null;
            $term = $request->query->has('term') ? (string) $request->query->get('term') : null;

            $results = $this->lookupService->autocomplete($name, $term, $id);
        } catch (Throwable) {
            $results = [];
        }

        return new JsonResponse(['results' => $results]);
    }
}
