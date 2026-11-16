<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Service;

use App\Bundles\pqr\Entity\PqrHtmlField;
use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\helpers\UtilitiesPqr;
use App\Bundles\pqr\Repository\PqrLookupRepository;
use App\Exception\ValidationFailedException;
use App\Service\PublicAccess\PublicIntakeRunner;
use Saia\controllers\CryptController;
use Saia\controllers\DateController;
use Throwable;

/**
 * Consultas del formulario público de PQR: estado por número y correo, línea de tiempo del
 * enlace de seguimiento y autocompletado de los campos Dependencia/Localidad.
 *
 * Lo usan la zona pública /api/ws/pqr y, mientras exista, el controlador heredado /api/pqr.
 */
final readonly class PqrPublicLookupService
{
    public function __construct(
        private PqrLookupRepository $pqrLookupRepository,
        private PqrFormProvider $pqrFormProvider,
        private PublicIntakeRunner $intakeRunner,
    ) {
    }

    /**
     * @return list<array{fecha: string, descripcion: list<string>, url: string}>
     */
    public function searchByNumber(string $number, string $email): array
    {
        $records = FtPqr::findByQueryBuilder($this->pqrLookupRepository->buildSearchByNumberQuery($number));
        $email   = mb_strtolower(trim($email));

        $data = [];
        foreach ($records as $FtPqr) {
            if (mb_strtolower(trim((string) $FtPqr->sys_email)) !== $email) {
                continue;
            }

            $data[] = [
                'fecha'       => DateController::convertDate($FtPqr->getDocument()->fecha),
                'descripcion' => array_values(array_filter(explode('<br>', $FtPqr->getDocument()->getDescription()))),
                'url'         => $FtPqr->getService()->getUrlQR(),
            ];
        }

        return $data;
    }

    /**
     * Línea de tiempo del enlace de seguimiento `infoQR.html?data=`. Ese valor (cifrado
     * autenticado con libsodium) ya está impreso en el QR de los PDF radicados, por eso se sigue
     * aceptando como identificador de solo lectura.
     *
     * @return list<array<string, mixed>>
     */
    public function timeline(string $encryptedReference): array
    {
        // v2| = libsodium (base64); v1|/sin prefijo = Blowfish heredado (hex), aceptado por QR antiguos.
        if (!preg_match('~^(v2\|[A-Za-z0-9+/=]+|(v1\|)?(?:[A-Fa-f0-9]{2})+)$~', $encryptedReference)) {
            throw new ValidationFailedException('The tracking link is invalid');
        }

        try {
            $reference = json_decode(CryptController::decrypt($encryptedReference));
        } catch (Throwable) {
            $reference = null;
        }

        if (!isset($reference->id, $reference->documentId)) {
            throw new ValidationFailedException('The tracking link is invalid');
        }

        try {
            $FtPqr = UtilitiesPqr::getInstanceForDocumentId((int) $reference->documentId);
        } catch (Throwable) {
            throw new ValidationFailedException('The tracking link is invalid');
        }

        if ($FtPqr->getPK() != $reference->id) {
            throw new ValidationFailedException('The tracking link is invalid');
        }

        return $this->intakeRunner->run(static fn (): array => $FtPqr->getService()->getHistoryForTimeline());
    }

    /**
     * @return list<array{id: int|string, text: string}>
     */
    public function autocomplete(string $fieldName, ?string $term, ?int $id): array
    {
        $field = $this->pqrFormProvider->getFieldByName($fieldName);
        if (!$field || !$field->isActive()) {
            return [];
        }

        $setting = $field->getSettingDecoded() ?? (object) [];

        $allowedDependencies = null;
        if (!($setting->allDependency ?? true)) {
            $ids                 = array_map('intval', array_column((array) ($setting->options ?? []), 'id'));
            $allowedDependencies = $ids ?: null;
        }

        return match ($field->getHtmlField()->getType()) {
            PqrHtmlField::TYPE_DEPENDENCIA => $this->pqrLookupRepository->findDependenciesForField(
                $id,
                $term,
                $allowedDependencies,
            ),
            PqrHtmlField::TYPE_LOCALIDAD => $this->pqrLookupRepository->findLocalitiesForField(
                $id,
                $term,
                ($setting->allCountry ?? true) ? null : (int) ($setting->country->id ?? 0),
            ),
            default => [],
        };
    }
}
