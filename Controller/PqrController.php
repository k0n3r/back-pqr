<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Controller;

use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\helpers\UtilitiesPqr;
use App\Bundles\pqr\Entity\PqrFormField;
use App\Bundles\pqr\Repository\PqrFormFieldRepository;
use App\Bundles\pqr\Repository\PqrLookupRepository;
use Saia\models\formatos\CamposFormato;
use App\Exception\MissingParameterException;
use App\Exception\ValidationFailedException;
use App\Service\JsonResponseService;
use Saia\controllers\CryptController;
use Saia\controllers\DateController;
use Saia\models\Dependencia;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use App\Security\Attribute\LegacyPublicEndpoint;

class PqrController extends AbstractController
{
    #[LegacyPublicEndpoint]
    #[Route('/searchByNumber', name: 'search', methods: ['GET'])]
    public function search(
        Request $request,
        jsonResponseService $json,
        PqrLookupRepository $pqrLookupRepository,
        TranslatorInterface $translator,
    ): Response {
        try {
            if (empty($request->query->get('numero'))) {
                throw new MissingParameterException($translator->trans('se_debe_indicar_numero_radicado'));
            }
            $email = trim($request->query->get('sys_email'));

            $Qb = $pqrLookupRepository->buildSearchByNumberQuery((string)$request->query->get('numero'));

            $records = FtPqr::findByQueryBuilder($Qb);

            $data = [];
            foreach ($records as $FtPqr) {
                if (mb_strtolower(trim($FtPqr->sys_email)) == mb_strtolower(trim($email))) {
                    $data[] = [
                        'fecha'       => DateController::convertDate($FtPqr->getDocument()->fecha),
                        'descripcion' => array_filter(explode("<br>", $FtPqr->getDocument()->getDescription())),
                        'url'         => $FtPqr->getService()->getUrlQR(),
                    ];
                }
            }

            return $json->success($data);
        } catch (Throwable $th) {
            return $json->exception($th);
        }
    }

    #[LegacyPublicEndpoint]
    #[Route('/historyForTimeline', name: 'getHistoryForTimeline', methods: ['GET'])]
    public function getHistoryForTimeline(
        Request $request,
        jsonResponseService $json,
        TranslatorInterface $translator,
    ): Response {
        try {
            $data  = json_decode(CryptController::decrypt($request->query->get('infoCryp')));
            $FtPqr = UtilitiesPqr::getInstanceForDocumentId($data->documentId);

            if ($FtPqr->getPK() != $data->id) {
                throw new ValidationFailedException($translator->trans('url_ingresada_no_existe_o_eliminada'));
            }

            $data = $FtPqr->getService()->getHistoryForTimeline();

            return $json->success($data);
        } catch (Throwable $th) {
            return $json->exception($th);
        }
    }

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
            $label = htmlspecialchars((string)$pqrFormField->getLabel(), ENT_QUOTES, 'UTF-8');
            $i18n  = "data-i18n='$keyTranslator'";
            $html  = <<<HTML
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
