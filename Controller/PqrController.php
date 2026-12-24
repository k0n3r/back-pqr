<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Controller;

use App\Bundles\pqr\Entity\PqrFormField;
use App\Bundles\pqr\Repository\PqrFormFieldRepository;
use App\Bundles\pqr\Service\PqrPublicLookupService;
use Saia\models\formatos\CamposFormato;
use App\Exception\MissingParameterException;
use App\Service\JsonResponseService;
use Saia\controllers\CryptController;
use Saia\models\Dependencia;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use App\Security\Attribute\LegacyPublicEndpoint;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class PqrController extends AbstractController
{
    #[LegacyPublicEndpoint]
    #[Route('/searchByNumber', name: 'search', methods: ['GET'])]
    public function search(
        Request $request,
        jsonResponseService $json,
        PqrPublicLookupService $lookupService,
        TranslatorInterface $translator,
    ): Response {
        try {
            if (empty($request->query->get('numero'))) {
                throw new MissingParameterException($translator->trans('se_debe_indicar_numero_radicado'));
            }

            return $json->success($lookupService->searchByNumber(
                (string) $request->query->get('numero'),
                (string) $request->query->get('sys_email'),
            ));
        } catch (Throwable $th) {
            return $json->exception($th);
        }
    }

    #[LegacyPublicEndpoint]
    #[Route('/historyForTimeline', name: 'getHistoryForTimeline', methods: ['GET'])]
    public function getHistoryForTimeline(
        Request $request,
        jsonResponseService $json,
        PqrPublicLookupService $lookupService,
    ): Response {
        try {
            return $json->success($lookupService->timeline((string) $request->query->get('infoCryp')));
        } catch (Throwable $th) {
            return $json->exception($th);
        }
    }

    // decrypt era un oráculo de descifrado genérico (app_secret_key) alcanzable por cualquier ROLE_USER:
    // ahora exige administración de PQR (auditoría run-2).
    #[IsGranted('MODULO:configuracion_pqr')]
    #[Route('/decrypt', name: 'decrypt', methods: ['GET'])]
    public function decrypt(
        Request $request,
        jsonResponseService $json,
        TranslatorInterface $translator,
    ): Response {
        try {
            if (!$request->query->get('dataCrypt')) {
                throw new MissingParameterException($translator->trans('faltan_parametros'));
            }

            $data = json_decode(CryptController::decrypt($request->query->get('dataCrypt')), true);

            return $json->success($data);
        } catch (Throwable $th) {
            return $json->exception($th);
        }
    }

    #[Route('/contentDependencia', name: 'contentDependencia', methods: ['GET'])]
    public function contentDependencia(
        jsonResponseService $json,
        TranslatorInterface $translator,
        PqrFormFieldRepository $pqrFormFieldRepository,
    ): Response {
        try {
            $field        = PqrFormField::FIELD_NAME_SYS_DEPENDENCIA;
            $pqrFormField = $pqrFormFieldRepository->findOneBy(['name' => $field]);

            if (!$pqrFormField || !$pqrFormField->getFkCamposFormato()) {
                $message = $translator->trans("no_esta_habilitado_campo_dependencia");

                return $json->success(['enabled' => 0], $message);
            }

            $camposFormato = new CamposFormato($pqrFormField->getFkCamposFormato());
            $allDependency = Dependencia::findAllByAttributes();
            $options[]     = "<option value='' data-i18n='g.seleccione'>Por favor Seleccione ...</option>";
            foreach ($allDependency as $Dependencia) {
                $optionLabel = htmlspecialchars((string)$Dependencia->nombre, ENT_QUOTES, 'UTF-8');
                $options[]   = "<option value='{$Dependencia->getPK()}'>$optionLabel</option>";
            }
            $options = implode('', $options);

            $keyTranslator = htmlspecialchars(
                "{$camposFormato->getFormat()->getKeyTranslatorAttribute()}.campos.$camposFormato->nombre",
                ENT_QUOTES,
                'UTF-8',
            );
            $label         = htmlspecialchars((string)$pqrFormField->getLabel(), ENT_QUOTES, 'UTF-8');
            $i18n          = "data-i18n='$keyTranslator'";
            $html          = <<<HTML
                <div class='form-group form-group-default form-group-default-select2'>
                    <label $i18n>$label</label>
                    <div class='form-group'>
                        <select class='full-width' name='bqCampo_$field' id='$field'>
                           $options
                        </select>
                        <input type="hidden" value="=" name="bqCondicional_$field">
                        <input type="hidden" value="1" name="bqNumerico_$field">
                    </div>
                </div>
                HTML;


            $data = [
                'enabled' => 1,
                'content' => $html,
            ];

            return $json->success($data);
        } catch (Throwable $th) {
            return $json->exception($th);
        }
    }
}
