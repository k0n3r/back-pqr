<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Service;

use App\Bundles\pqr\Entity\PqrFormField;
use App\Bundles\pqr\Repository\PqrNotyMessageRepository;
use App\Exception\ValidationFailedException;
use App\Service\PublicAccess\PublicIntakeRunner;
use App\Service\PublicAccess\PublicUploadService;
use Doctrine\DBAL\Connection;
use Saia\controllers\SaveDocument;
use Saia\models\formatos\CamposFormato;
use Saia\models\formatos\Formato;
use Saia\models\vistas\VfuncionarioDc;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * Radicación de una PQR desde la zona pública /api/ws/pqr, sin token de funcionario en el
 * navegador (docs/planes/acceso-publico-api.md, F2).
 *
 * Diferencias de seguridad con /api/pqr/webservice/saveDocument:
 * - Solo se toman del formulario los campos activos del formulario PQR (más `sys_anonimo` si el
 *   formulario lo muestra y la geolocalización). Se ignoran `documentId` (editar), `dependencia`,
 *   `formatId` y cualquier otro campo del formato.
 * - El formato y el rol con que se radica los decide el servidor.
 * - Los anexos llegan como referencias de PublicUploadService, nunca como rutas del servidor.
 */
final readonly class PqrPublicSubmissionService
{
    private const string ATTACHED_TYPE = 'Attached';

    /** Si el campo no define tipos permitidos. */
    private const array DEFAULT_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'txt'];

    private const int DEFAULT_MAX_MB = 3;

    public function __construct(
        private PqrFormProvider $pqrFormProvider,
        private PqrNotyMessageRepository $pqrNotyMessageRepository,
        private PublicUploadService $uploadService,
        private PublicIntakeRunner $intakeRunner,
        private Connection $connection,
    ) {
    }

    /**
     * @return array{ref: string, name: string}
     */
    public function uploadAttachment(UploadedFile $file, string $fieldName): array
    {
        $field   = $this->getAttachedField($fieldName);
        $options = $this->getFieldOptions($field);

        return $this->uploadService->store(
            $file,
            $field->getName(),
            $this->parseExtensions((string) ($options['tipos'] ?? '')),
            (int) round(((float) ($options['longitud'] ?? self::DEFAULT_MAX_MB)) * 1024 * 1024),
        );
    }

    public function discardAttachment(string $ref): void
    {
        $this->uploadService->discard($ref);
    }

    /**
     * @param array<string, mixed> $input cuerpo de la petición del formulario público
     *
     * @return array{number: string, messageBody: string}
     */
    public function submit(array $input): array
    {
        $pqrForm = $this->pqrFormProvider->get();
        $formato = new Formato($pqrForm->getFkFormato());

        if (!$formato->isEnabledWs()) {
            throw new ValidationFailedException('The PQR form is not available');
        }

        [$data, $refs] = $this->buildData($input, $pqrForm->isShowAnonymous());

        if ($formato->isRequiredGeolocation() && empty($data['geolocalizacion'])) {
            throw new ValidationFailedException('Geolocation is required');
        }

        $result = $this->intakeRunner->run(function () use ($formato, $data): array {
            $roleId         = $this->intakeRunner->intakeRoleId();
            $VfuncionarioDc = VfuncionarioDc::findByRole($roleId);

            $data['formatId']    = $formato->getPK();
            $data['dependencia'] = $roleId;
            $data['webservice']  = 1;

            $this->connection->beginTransaction();
            try {
                $saveDocument = new SaveDocument($formato, $VfuncionarioDc);
                $saveDocument->createOrUpdateDocument($data);
                $documento = $saveDocument->getDocument();

                $result = [
                    'number'      => (string) $documento->numero,
                    'messageBody' => $this->resolveMessage($documento),
                ];

                $this->connection->commit();

                return $result;
            } catch (Throwable $th) {
                $this->connection->rollBack();

                throw $th;
            }
        });

        foreach ($refs as $ref) {
            $this->uploadService->discard($ref);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function buildData(array $input, bool $showAnonymous): array
    {
        $data = [];
        $refs = [];

        foreach ($this->pqrFormProvider->getFields() as $field) {
            if (!$field->isActive() || !$field->getFkCamposFormato()) {
                continue;
            }

            $name = $field->getName();

            if ($field->getHtmlField()->getTypeSaia() === self::ATTACHED_TYPE) {
                $fieldRefs   = $this->splitRefs($input[$name] ?? '');
                $data[$name] = implode(',', $this->resolveAttachments($field, $fieldRefs));
                array_push($refs, ...$fieldRefs);

                continue;
            }

            if (array_key_exists($name, $input)) {
                $data[$name] = $input[$name];
            }
        }

        if ($showAnonymous && !empty($input['sys_anonimo'])) {
            $data['sys_anonimo'] = 1;
        }

        if (isset($input['geolocalizacion']) && is_string($input['geolocalizacion'])) {
            $data['geolocalizacion'] = $input['geolocalizacion'];
        }

        return [$data, $refs];
    }

    /**
     * @param list<string> $refs
     *
     * @return list<string> rutas del servidor
     */
    private function resolveAttachments(PqrFormField $field, array $refs): array
    {
        $maxFiles = (int) ($this->getFieldOptions($field)['cantidad'] ?? 0);
        if ($maxFiles > 0 && count($refs) > $maxFiles) {
            throw new ValidationFailedException('Too many attachments');
        }

        $paths = [];
        foreach ($refs as $ref) {
            $path = $this->uploadService->resolve($ref, $field->getName());
            if ($path === null) {
                throw new ValidationFailedException('Invalid attachment');
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function splitRefs(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private function getAttachedField(string $fieldName): PqrFormField
    {
        $field = $this->pqrFormProvider->getFieldByName($fieldName);

        if (!$field
            || !$field->isActive()
            || !$field->getFkCamposFormato()
            || $field->getHtmlField()->getTypeSaia() !== self::ATTACHED_TYPE
        ) {
            throw new ValidationFailedException('Invalid attachment field');
        }

        return $field;
    }

    /**
     * @return array<string, mixed>
     */
    private function getFieldOptions(PqrFormField $field): array
    {
        $options = json_decode((string) (new CamposFormato($field->getFkCamposFormato()))->opciones, true);

        return is_array($options) ? $options : [];
    }

    /**
     * Convierte ".pdf,.DOCX" en ['pdf', 'docx'].
     *
     * @return list<string>
     */
    private function parseExtensions(string $types): array
    {
        $extensions = array_values(array_filter(array_map(
            static fn (string $type): string => strtolower(ltrim(trim($type), '.')),
            explode(',', $types),
        ), static fn (string $ext): bool => (bool) preg_match('/^[a-z0-9]{1,10}$/', $ext)));

        return $extensions ?: self::DEFAULT_EXTENSIONS;
    }

    private function resolveMessage(object $documento): string
    {
        $message = "<br/>Su solicitud ha sido generada con el número de radicado <strong>$documento->numero</strong>"
            .'<br/>el seguimiento lo puede realizar en el apartado de consulta con el radicado asignado'
            .'<br/><br/>Gracias por visitarnos!';

        $pqrNotyMessage = $this->pqrNotyMessageRepository->findByName('ws_noty_radicado');
        if ($pqrNotyMessage) {
            $message = PqrNotyMessageService::resolveVariables(
                $pqrNotyMessage->getMessageBody() ?? '',
                $documento->getFt(),
            );
        }

        return $message;
    }
}
