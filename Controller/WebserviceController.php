<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Controller;

use App\Bundles\pqr\Repository\PqrNotyMessageRepository;
use App\EventSubscriber\middlewares\RateLimited;
use App\EventSubscriber\middlewares\RequiresCaptchaForPublicToken;
use App\Security\PublicDocumentSaveGuard;
use App\Service\JsonResponseService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use App\Security\Attribute\LegacyPublicEndpoint;

#[LegacyPublicEndpoint]
#[Route('/webservice', name: 'webservice_')]
class WebserviceController extends AbstractController
{
    /**
     * Ruta heredada sin captcha: con el token anónimo de generateWsToken y captcha configurado,
     * PublicTokenCaptchaGuard (núcleo) lo registra en modo `log` o lo exige en modo `enforce`.
     */
    #[Route('/saveDocument', name: 'register', methods: ['POST'])]
    #[RateLimited('pqr_webservice_by_ip')]
    #[RequiresCaptchaForPublicToken]
    public function saveDocument(
        Request $Request,
        jsonResponseService $json,
        Connection $Connection,
        TranslatorInterface $translator,
        PqrNotyMessageRepository $pqrNotyMessageRepository,
        PublicDocumentSaveGuard $publicSaveGuard,
    ): Response {
        return (new CaptchaController())->saveDocument(
            $Request,
            $json,
            $Connection,
            $translator,
            $pqrNotyMessageRepository,
            $publicSaveGuard,
        );
    }
}
