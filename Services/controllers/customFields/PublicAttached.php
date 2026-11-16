<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Services\controllers\customFields;

use App\Bundles\pqr\Entity\PqrFormField as PqrFormFieldEntity;
use Saia\controllers\generator\component\ComponentBuilder;
use Saia\controllers\generator\webservice\IWsFields;
use Saia\models\formatos\CamposFormato;

/**
 * Campo de anexos del formulario público de PQR. A diferencia del componente Attached del
 * núcleo, sube a la zona pública /api/ws/pqr/files sin token y guarda en el campo oculto solo las
 * referencias opacas que devuelve el servidor, nunca rutas del servidor.
 * Ver docs/planes/acceso-publico-api.md (F2).
 */
final class PublicAttached implements IWsFields
{
    private CamposFormato $CamposFormato;
    private ComponentBuilder $componentBuilder;

    public function __construct(PqrFormFieldEntity $PqrFormField)
    {
        $this->CamposFormato    = new CamposFormato($PqrFormField->getFkCamposFormato());
        $this->componentBuilder = $this->CamposFormato->getComponentBuilder();
    }

    public function getLibrariesWs(): array
    {
        return $this->componentBuilder->getLibrariesWs();
    }

    public function getAdditionHTMLWs(): string
    {
        return $this->componentBuilder->getAdditionHTMLWs();
    }

    public function getAdditionJsWs(): string
    {
        $flags   = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR;
        $name    = json_encode((string) $this->CamposFormato->nombre, $flags);
        $decoded = json_decode((string) $this->CamposFormato->opciones, true);
        $options = json_encode(is_array($decoded) ? $decoded : (object) [], $flags);

        return <<<JAVASCRIPT
            (function () {
                const options = $options;
                const fieldName = $name;
                const dropzoneSelector = '#dropzone_' + fieldName;
                const refs = [];
                const messages = {
                    'File type not allowed': 'Tipo de archivo no permitido',
                    'File size not allowed': 'El archivo supera el tamaño permitido',
                };

                function sync() {
                    $("[name='" + fieldName + "']").val(refs.join(','));
                }

                $(dropzoneSelector).addClass('dropzone');

                new Dropzone(dropzoneSelector, {
                    url: '/api/ws/pqr/files',
                    paramName: 'file',
                    params: { field: fieldName },
                    maxFilesize: options.longitud,
                    maxFiles: options.cantidad,
                    acceptedFiles: options.tipos,
                    addRemoveLinks: true,
                    parallelUploads: 1,
                    dictDefaultMessage: 'Haga clic para elegir un archivo o Arrastre acá el archivo.',
                    dictRemoveFile: 'Eliminar',
                    dictFileTooBig: 'Tamaño máximo {{maxFilesize}} MB',
                    dictMaxFilesExceeded: `Máximo \${options.cantidad} archivos`,
                    init: function () {
                        this.on('success', function (file, response) {
                            file.publicRef = response.data.ref;
                            refs.push(file.publicRef);
                            sync();
                        });

                        this.on('error', function (file, response) {
                            const serverMessage = response && response.message ? response.message : response;
                            window.notification({
                                type: 'error',
                                message: messages[serverMessage] || 'No fue posible cargar el archivo ' + file.name
                            });
                            this.removeFile(file);
                        });

                        this.on('removedfile', function (file) {
                            if (!file.publicRef) {
                                return;
                            }

                            const index = refs.indexOf(file.publicRef);
                            if (index >= 0) {
                                refs.splice(index, 1);
                            }
                            sync();

                            $.ajax({
                                method: 'DELETE',
                                url: '/api/ws/pqr/files/' + encodeURIComponent(file.publicRef)
                            });
                        });
                    }
                });
            })();
            JAVASCRIPT;
    }

    public function getEditionHTMLWs(): string
    {
        return '';
    }

    public function getEditionJsWs(): string
    {
        return '';
    }
}
