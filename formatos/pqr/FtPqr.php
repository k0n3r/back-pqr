<?php

namespace App\Bundles\pqr\formatos\pqr;

use App\Bundles\pqr\formatos\pqr_calificacion\FtPqrCalificacion;
use App\Bundles\pqr\formatos\pqr_respuesta\FtPqrRespuesta;
use App\Bundles\pqr\helpers\UtilitiesPqr;
use App\Bundles\pqr\IA\Service\PqrCustomParameterForIA;
use App\Bundles\pqr\IA\Service\PqrJsonForIA;
use App\Bundles\pqr\Services\FtPqrService;
use App\Bundles\pqr\Entity\PqrBackup as PqrBackupEntity;
use App\Bundles\pqr\Entity\PqrForm as PqrFormEntity;
use App\Bundles\pqr\Entity\PqrFormField as PqrFormFieldEntity;
use App\Service\LegacyServiceLocator;
use App\Exception\ValidationFailedException;
use Doctrine\DBAL\ParameterType;
use Saia\controllers\documento\DocumentoService;
use Saia\controllers\generator\component\Distribution;
use Saia\models\Dependencia;
use Saia\models\documento\Documento;
use Saia\models\formatos\CamposFormato;
use Saia\models\formatos\Formato;
use Saia\models\Tercero;
use Saia\models\vistas\VfuncionarioDc;

class FtPqr extends FtPqrProperties
{
    public const string ESTADO_PENDIENTE = 'PENDIENTE';
    public const string ESTADO_INICIADO  = 'INICIADO';
    public const string ESTADO_PROCESO   = 'PROCESO';
    public const string ESTADO_TERMINADO = 'TERMINADO';

    public const int VENCIMIENTO_ROJO     = 1;            //DIAS
    public const int VENCIMIENTO_AMARILLO = 5;            //DIAS

    public const int ESTADO_FRE_IMP_SEV_BAJO  = 1;
    public const int ESTADO_FRE_IMP_SEV_MEDIO = 2;
    public const int ESTADO_FRE_IMP_SEV_ALTO  = 3;

    /** Caracteres desde los que un campo se muestra fuera de la tabla (ver getFieldRow()). */
    private const int MAX_ROW_TEXT_LENGTH = 1000;

    public const string OPORTUNO_PENDIENTES_SIN_VENCER     = 'PENDIENTES SIN VENCER';
    public const string OPORTUNO_VENCIDAS_SIN_CERRAR       = 'VENCIDAS SIN CERRAR';
    public const string OPORTUNO_CERRADAS_A_TERMINO        = 'CERRADAS A TERMINO';
    public const string OPORTUNO_CERRADAS_FUERA_DE_TERMINO = 'CERRADAS FUERA DE TERMINO';

    protected ?FtPqrService $FtPqrService = null;
    private ?FtPqrCalificacion $lastFtPqrCalificacion = null;
    private ?VfuncionarioDc $FuncionarioDestinoInterno = null;

    private ?Dependencia $sysDependencia = null;

    /**
     * @inheritDoc
     */
    protected function defineMoreAttributes(): array
    {
        return [
            'integer' => [
                'documento_iddocumento',
                'encabezado',
                'firma',
                'idft_pqr',
                'sys_tercero',
                'sys_severidad',
                'sys_impacto',
                'sys_frecuencia',
                'sys_anonimo',
                'dependencia',
                'sys_tipo',
                'sys_dependencia',
            ],
            'labels'  => [
                'sys_frecuencia' => [
                    'label'  => 'Frecuencia',
                    'values' => [
                        self::ESTADO_FRE_IMP_SEV_BAJO  => 'Bajo',
                        self::ESTADO_FRE_IMP_SEV_MEDIO => 'Medio',
                        self::ESTADO_FRE_IMP_SEV_ALTO  => 'Alto',
                    ],
                ],
                'sys_impacto'    => [
                    'label'  => 'Impacto',
                    'values' => [
                        self::ESTADO_FRE_IMP_SEV_BAJO  => 'Bajo',
                        self::ESTADO_FRE_IMP_SEV_MEDIO => 'Medio',
                        self::ESTADO_FRE_IMP_SEV_ALTO  => 'Alto',
                    ],
                ],
                'sys_severidad'  => [
                    'label'  => 'Severidad',
                    'values' => [
                        self::ESTADO_FRE_IMP_SEV_BAJO  => 'Bajo',
                        self::ESTADO_FRE_IMP_SEV_MEDIO => 'Medio',
                        self::ESTADO_FRE_IMP_SEV_ALTO  => 'Alto',
                    ],
                ],
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public static function getParamsToAddEdit(int $action, int $idft): array
    {
        $data = [];
        if (!$action) {
            $em      = LegacyServiceLocator::getInstance()->getEntityManager();
            $PqrForm = $em->getRepository(PqrFormEntity::class)->findActiveOrFail();

            $PqrFormField = $em->getRepository(PqrFormFieldEntity::class)->findByName('sys_subtipo');

            $IWsHtml = (new Formato($PqrForm->getFkFormato()))->getClassToGenerateWs()->getIWsHtml();
            $data    = [
                'isActiveSubType'        => (int)($PqrFormField && $PqrFormField->isActive()),
                'isEnabledAnonymous'     => (int)$PqrForm->isShowAnonymous(),
                'fieldsWithoutAnonymous' => $IWsHtml->getFieldsWithoutAnonymous(),
                'fieldsWithAnonymous'    => $IWsHtml->getFieldsWithAnonymous(),
                'channels'               => $PqrForm->getCanalRecepcion(),
            ];
        } else {
            $data['isStarted'] = (int)(new self($idft))->getDocument()->isStarted();
        }

        return $data;
    }

    /**
     * @inheritDoc
     */
    public function getNumberFolios(): int
    {
        if ($this->getDocument()->isRadicated()) {
            return parent::getNumberFolios();
        }

        return $this->sys_folios ?: 0;
    }

    /**
     * @return PqrBackupEntity|null
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2021-05-28
     */
    public function getPqrBackup(): ?PqrBackupEntity
    {
        if (!$this->PqrBackup) {
            $this->PqrBackup = $this->serviceLocator
                ->getEntityManager()
                ->getRepository(PqrBackupEntity::class)
                ->findOneBy(['fkDocumento' => (int)$this->documento_iddocumento]);
        }

        return $this->PqrBackup;
    }

    /**
     * @return FtPqrRespuesta[]
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2021-05-28
     */
    public function getPqrRespuestas(): array
    {
        return FtPqrRespuesta::findAllByAttributes([
            'ft_pqr' => $this->getPK(),
        ]);
    }

    /**
     * Obtiene la ultima calificacion realizada sobre la PQR
     * NO se tiene encuenta la respuesta
     *
     * @return null|FtPqrCalificacion
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-11-10
     */
    public function getLastCalificacion(): ?FtPqrCalificacion
    {
        if (!$this->lastFtPqrCalificacion) {
            $Qb = $this->serviceLocator
                ->getConnection()
                ->createQueryBuilder()
                ->select('ft.*')
                ->from('vpqr_calificacion', 'v')
                ->join('v', 'ft_pqr_calificacion', 'ft', 'v.idft=ft.idft_pqr_calificacion')
                ->where('idft_pqr = :id')
                ->setParameter('id', $this->getPK(), ParameterType::INTEGER)
                ->orderBy('v.idft', 'desc')
                ->setMaxResults(1);

            $records = FtPqrCalificacion::findByQueryBuilder($Qb);

            $this->lastFtPqrCalificacion = $records ? $records[0] : null;
        }

        return $this->lastFtPqrCalificacion;
    }

    /**
     * @return Tercero
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2021-05-28
     */
    public function getTercero(): Tercero
    {
        if (!$this->Tercero) {
            $this->Tercero = new Tercero($this->sys_tercero);
        }

        return $this->Tercero;
    }

    /**
     * @inheritDoc
     */
    public function afterAdd(): bool
    {
        $this->setDefaultValues();
        $this->getService()->validSysEmail();

        return true;
    }

    /**
     * @inheritDoc
     */
    public function afterEdit(): bool
    {
        $this->getService()->validSysEmail();

        if ($this->getDocument()->isStarted()) {
            $this->sys_estado                       = self::ESTADO_PENDIENTE;
            $this->getDocument()->estado            = Documento::APROBADO;
            $this->getDocument()->estado_aprobacion = Documento::APROBADO_LABEL;

            $this->beforeRad();
            $this->getDocument()->getPdfJson(true);

            return $this->afterRad();
        }

        return true;
    }

    /**
     * Obtiene la url del Qr
     *
     * @return string
     * @author Andres Agudelo <andres.agudelo@ceroqk.com> 2021-05-13
     */
    public function getQrContent(): string
    {
        return $this->getService()->getUrlQR();
    }

    /**
     * @inheritDoc
     */
    public function beforeRad(): bool
    {
        if ($this->getRequest()['radicacion_rapida']) {
            return true;
        }

        if (!$this->getService()->createBackup() || !$this->getService()->updateFechaVencimiento()) {
            throw new ValidationFailedException(
                $this->serviceLocator->getTranslator()->trans('no_fue_posible_procesar_pqr'),
            );
        }
        $this->getService()->createTercero();

        return true;
    }

    /**
     * @inheritDoc
     */
    public function afterRad(): bool
    {
        if ($this->getRequest()['radicacion_rapida']) {
            return true;
        }

        $this->createTaskFromDataTemp();

        $this->saveDestinoInterno();
        $this->descripcion = $this->getDocument()->getDescription();
        $this->save();

        $this->getService()->saveDistribution();

        return $this->getService()->sendNotifications() &&
            $this->getService()->notifyEmail();
    }

    /**
     * Retorna el Servicio
     *
     * @return FtPqrService
     * @author Andres Agudelo <andres.agudelo@cerok.com>
     * @date   2021
     */
    public function getService(): FtPqrService
    {
        if (!$this->FtPqrService) {
            $this->FtPqrService = new FtPqrService($this);
        }

        return $this->FtPqrService;
    }

    /**
     * Setea los valores por defecto
     *
     * @author Andres Agudelo <andres.agudelo@cerok.com> @date 2021-02-23
     */
    protected function setDefaultValues(): void
    {
        $this->sys_estado            = ((int)$this->getRequest()['radicacion_rapida'])
            ? self::ESTADO_INICIADO : self::ESTADO_PENDIENTE;
        $this->sys_fecha_vencimiento = null;
        $this->sys_fecha_terminado   = null;
        $this->save();
    }

    /**
     * Carga el mostrar del formulario
     *
     * @return string
     * @author Andres Agudelo <andres.agudelo@cerok.com>
     * @date   2020
     */
    public function showContent(): string
    {
        $Qr = UtilitiesPqr::showQr($this);

        $text = sprintf(
            '%s %s',
            'No:',
            $this->getDocument()->getService()->getFilingReferenceNumber(),
        );

        $labelPQR = mb_strtoupper($this->getService()->getPqrForm()->getLabel(), 'UTF-8');
        $tr       = implode('', $this->getTableRows());

        return <<<HTML
            <table class="table table-borderless" style="width:100%">
                <tr>
                    <td style="width:50%;">
                        <p>Hemos recibido su $labelPQR <br/><br/>
                            Puede hacer seguimiento en la opción CONSULTAR MI $labelPQR de nuestro sitio Web.
                        </p>
                    </td>
                    <td style="width:50%;text-align:center">$Qr<br/>$text</td>
                </tr>
                <tr><td colspan="2">&nbsp;</td></tr>
                $tr
            </table>
            HTML;
    }

    /**
     * @return array
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2022-08-19
     */
    protected function getTableRows(): array
    {
        $data = $this->getJsonFromPqrBackup();
        if (!$data) {
            return [];
        }

        $showEmpty = $this->getService()->getPqrForm()->isShowEmpty();

        $tr = [];
        foreach ($data as $key => $value) {
            if (!$showEmpty && $value == '') {
                continue;
            }

            $pos = strpos($key, '__');
            if ($pos !== false) {
                $key = substr($key, 0, $pos);
            }

            $tr[$key] = $this->getFieldRow((string)$key, (string)$value);
        }

        return $tr;
    }

    /**
     * Fila de un campo en el mostrar. mPDF no parte una fila entre páginas: la pasa completa a la
     * siguiente o le encoge la letra. Por eso un texto largo sale de la tabla, que se cierra antes y
     * se vuelve a abrir después.
     */
    private function getFieldRow(string $label, string $value): string
    {
        $label = mb_strtoupper($label, 'UTF-8');
        $text  = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        if (mb_strlen($value, 'UTF-8') > self::MAX_ROW_TEXT_LENGTH) {
            return <<<HTML
                </table>
                <div style="padding:8px"><strong>$label</strong></div>
                <div style="padding:0 8px 8px 8px;text-align:justify">$text</div>
                <table class="table table-borderless" style="width:100%">
                HTML;
        }

        return <<<HTML
            <tr>
                <td style="width:50%"><strong>$label</strong></td>
                <td style="width:50%">$text</td>
            </tr>
            HTML;
    }

    /**
     * Carga el HTML del adicionar/editar para los campos
     *  AutompleteD
     *
     * @param CamposFormato $CamposFormato
     *
     * @return string
     * @author Andres Agudelo <andres.agudelo@cerok.com>
     * @date   2020
     */
    public function autocompleteD(CamposFormato $CamposFormato): string
    {
        $PqrFormField = $this->serviceLocator
            ->getEntityManager()
            ->getRepository(PqrFormFieldEntity::class)
            ->findOneBy(['fkCamposFormato' => $CamposFormato->getPK()]);

        return $PqrFormField ? $this->getService()->generateField($PqrFormField) : '';
    }

    /**
     * Carga el HTML del adicionar/editar para los campos
     *  Automplete
     *
     * @param CamposFormato $CamposFormato
     *
     * @return string
     * @author Andres Agudelo <andres.agudelo@cerok.com>
     * @date   2020
     */
    public function autocompleteM(CamposFormato $CamposFormato): string
    {
        $PqrFormField = $this->serviceLocator
            ->getEntityManager()
            ->getRepository(PqrFormFieldEntity::class)
            ->findOneBy(['fkCamposFormato' => $CamposFormato->getPK()]);

        return $PqrFormField ? $this->getService()->generateField($PqrFormField) : '';
    }

    /**
     * Obtiene el funcionario ingresado en el campo Destino Interno
     *
     * @return VfuncionarioDc|null
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2023-01-23
     */
    public function getFuncionarioDestinoInterno(): ?VfuncionarioDc
    {
        $fieldName = $this->getFieldNameDestinoInterno();
        if (!$this->$fieldName) {
            return null;
        }

        if (!$this->FuncionarioDestinoInterno) {
            $this->FuncionarioDestinoInterno = VfuncionarioDc::findByRole($this->$fieldName);
        }

        return $this->FuncionarioDestinoInterno;
    }

    private function getFieldNameDestinoInterno(): string
    {
        return Distribution::DESTINO_INTERNO;
    }

    /**
     * Obtiene el asunto por defecto que se cargara en el adicionar de la repsuesta pqr
     *
     * @return string
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2023-06-09
     */
    public function getDefaultSubjectForPqrRespuesta(): string
    {
        return "Respondiendo a la {$this->getFormat()->etiqueta} No {$this->getDocument()->numero}";
    }

    /**
     * Obtiene el json de los datos a mostrar en la PQR
     *
     * @return object|null
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2023-08-14
     */
    protected function getJsonFromPqrBackup(): ?array
    {
        return $this->getPqrBackup()?->getDataJson() ?? null;
    }

    /**
     * Guarda el funcionario que quedara como responsable de la pqr
     *
     * @return bool
     * @author Andres Agudelo <andres.agudelo@cerok.com> 2024-02-20
     */
    public function saveDestinoInterno(): bool
    {
        if ($this->getDocument()->fromWebservice()) {
            $PqrForm = $this->getService()->getPqrService()->getPqrForm();
            if ($PqrForm->isEnableBalancer()) {
                if ($VfuncionarioDc = $this->getService()->getFuncionarioFromBalacer()) {
                    $fieldName = $this->getFieldNameDestinoInterno();

                    $this->FuncionarioDestinoInterno = $VfuncionarioDc;
                    $this->$fieldName                = $VfuncionarioDc->iddependencia_cargo;
                }
            }
        }

        return true;
    }

    public function getSysDependencia(): ?Dependencia
    {
        if (!$this->sys_dependencia) {
            return null;
        }

        if (!is_null($this->sysDependencia)) {
            return $this->sysDependencia;
        }

        $this->sysDependencia = Dependencia::findByAttributes([
            'iddependencia' => $this->sys_dependencia,
        ]);

        return $this->sysDependencia;
    }

    /**
     * Metodo para generar datos para la IA
     *
     * @param DocumentoService $documentoService
     *
     * @return PqrJsonForIA
     */
    public function getIAJsonGenerator(DocumentoService $documentoService): PqrJsonForIA
    {
        return new PqrJsonForIA($documentoService, $this->serviceLocator->getConnection());
    }

    /**
     * @return PqrCustomParameterForIA
     * @author Andres Agudelo <andres.agudelo@saiasoftware.com> 2026-02-09
     */
    public function getCustomParametsFromDocumentForIA(): PqrCustomParameterForIA
    {
        return new PqrCustomParameterForIA();
    }
}
