# PQR — Webservice público

El webservice público permite a ciudadanos radicar PQRs sin autenticación, desde una URL accesible en internet.

> Desde 2026-11-15 el formulario usa la **zona pública `/api/ws/pqr`** del núcleo (piloto F2 de
> `docs/planes/acceso-publico-api.md` del núcleo): el navegador ya no pide `/api/public/generateWsToken` ni
> recibe un token de funcionario. Aplica en cada cliente **después de regenerar el formulario**
> (`bin/console app:format:refresh pqr` o **Publicar**); un formulario generado antes sigue usando los
> [endpoints antiguos](#endpoints-antiguos-formularios-no-regenerados). Infraestructura de la zona:
> `docs/funcionalidades/zona-publica-api-ws.md` del núcleo.

Las rutas de los campos de archivo se confinan además para **cualquier usuario**, también el funcionario
autenticado: solo archivos de su propia temporal (o `id:<n>`). Ver § Rutas de archivo que envía el cliente en
`docs/funcionalidades/control-acceso-documentos.md` del núcleo.

---

## URLs

| URL | Descripción |
|-----|-------------|
| `https://DOMINIO/ws/pqr` | Formulario de radicación (incluye la consulta de estado por número) |
| `https://DOMINIO/ws/pqr/calificacion` | Calificación de la respuesta recibida |
| `https://DOMINIO/ws/pqr/infoQR.html?data=<token>` | Página de seguimiento del radicado. El enlace va en el **QR del PDF** radicado (que se adjunta al correo de confirmación), en el resultado de la consulta por número y en el botón CTA de WSO |

---

## Flujo de radicación

1. Ciudadano accede a `https://DOMINIO/ws/pqr`
2. El sistema muestra el formulario dinámico configurado por el administrador (generado al publicar)
3. Si adjunta archivos, cada uno se sube al momento a `POST /api/ws/pqr/files`; el formulario guarda solo
   la referencia opaca que devuelve el servidor
4. Ciudadano envía: `POST /api/ws/pqr/documents` (con `tokenRecaptcha` si el captcha está configurado)
5. Sistema crea el documento PQR en SAIA como `radicador_web` y responde el número de radicado y el mensaje
   `ws_noty_radicado` (o uno por defecto)
6. Sistema envía email de confirmación al ciudadano (`FtPqrService::notifyEmail()`, si hay `sys_email`) con el
   número de radicado y, **adjuntos**, el PDF de la PQR (que lleva el QR de seguimiento) y los anexos. El
   correo **no incluye la URL de seguimiento**: el texto por defecto indica escanear el QR o consultar con el
   número. El texto se personaliza con el mensaje `f1_email_solicitante` (variables `n_radicadoPqr`,
   `n_nombreFormularioPqr`, `n_consecutivoPqr`; ninguna da la URL)
7. La PQR queda en estado `PENDIENTE` para gestión interna

---

## Generación del webservice

Al publicar el formulario (`PUT /api/pqr/form/publish`) o con `bin/console app:format:refresh pqr`
(`GenerateFormatSubscriber` → `GenerateWsPqr`), se generan en `public/ws/pqr/`:

- `index.html` + `js/index.js` — formulario (`Services/controllers/templates/formPqr.{html,js}.php`)
- `js/define.js` — utilidades globales de la página (`templates/define.js.php`, variante **sin**
  `generateWsToken`; `WebservicePqr` la fija con `$defineTemplateUrl`). La usan el formulario y `infoQR.html`
- `infoQR.html` + `js/infoQR.js` + `js/TimeLine.js` — página de seguimiento
- Las validaciones según los campos configurados

La clave pública de reCAPTCHA (`APP_RECAPTCHA_PUBLIC_KEY`) se lee **al generar**: si cambia, hay que regenerar.

Comprobar que un cliente ya tiene el formulario nuevo: `grep -l generateWsToken public/ws/pqr/js/*.js` no
debe imprimir nada.

---

## Tipos de campo soportados en el formulario público

| Tipo | Descripción |
|------|-------------|
| `Text` | Campo de texto libre |
| `Email` | Correo electrónico; opción "confirmar correo" agrega un segundo input obligatorio (sin pegar/soltar) que debe coincidir con el primero — ver `docs/funcionalidades/componente-email.md` del core. Adoptado por `sys_email` desde 2026-10-21 |
| `Textarea` | Área de texto multilinea |
| `Date` | Selector de fecha |
| `Select` | Lista desplegable |
| `Radio` | Selección única |
| `Checkbox` | Selección múltiple |
| `File` | Carga de archivos. Campo `type_saia = 'Attached'`; en el formulario público lo pinta `customFields/PublicAttached.php` (no el `Attached` del núcleo): Dropzone contra `/api/ws/pqr/files`, el input oculto guarda referencias separadas por coma |
| `Autocomplete` | Búsqueda con sugerencias (`/api/ws/pqr/fields/{name}/options`) |
| `Tratamiento` | Campo de tratamiento (Sr./Sra./etc.) |
| `Dependencia` | Selector de dependencia interna (`/api/ws/pqr/fields/{name}/options`, respeta `setting.allDependency`/`options`) |
| `Localidad` | Selector de localidad geográfica (`/api/ws/pqr/fields/{name}/options`, respeta `setting.allCountry`/`country`) |

---

## Endpoints de la zona pública (`/api/ws/pqr`)

Controlador `WsController/PqrPublicController.php` (import `app_ws_attributes` en
`Resources/config/routes.yaml`, nombres de ruta `pqr_ws_*`). Firewall `public_ws` del núcleo: anónimos, sin
`Authorization`. Lógica en `Service/PqrPublicSubmissionService.php` y `Service/PqrPublicLookupService.php`.
Respuesta estándar `{"message": "OK", "data": ...}` (`JsonResponseService`); 429 al superar el límite.
Los límites `pqr_*` se definen en `Resources/config/rate_limiter.yaml` de este bundle (el núcleo lo importa
desde `config/packages/rate_limiter.yaml`); `public_upload_by_ip` es del núcleo porque lo comparten otras
pantallas públicas.
Las 6 rutas están declaradas como anónimas en `Tests/Security/route-inventory.php` (clave `anonymous`), que
lee el inventario de rutas anónimas del núcleo (`AnonymousRouteInventoryTest`): una ruta pública nueva del
bundle se declara ahí, con un comentario que diga por qué es pública, o ese test falla.

| Método | Ruta | Parámetros | Respuesta (`data`) | Límite por IP |
|---|---|---|---|---|
| `POST` | `/files` | multipart `file`, `field` (nombre del campo de anexos) | `{ref, name}` | `public_upload_by_ip` (60/h) |
| `DELETE` | `/files/{ref}` | — | vacío; siempre OK, exista o no la referencia | `public_upload_by_ip` |
| `POST` | `/documents` | campos del formulario, `tokenRecaptcha`, `geolocalizacion`, `sys_anonimo` | `{number, messageBody}` | `pqr_webservice_by_ip` (30/h, compartido con los endpoints antiguos) |
| `GET` | `/status` | `numero` (obligatorio, coincidencia exacta), `sys_email` | lista de `{fecha, descripcion[], url}` (url = enlace `infoQR`) | `pqr_status_by_ip` (30/h) |
| `GET` | `/timeline` | `data` (valor cifrado del QR) | historial para la línea de tiempo | `pqr_timeline_by_ip` (120/h) |
| `GET` | `/fields/{name}/options` | `term` o `id` | **sin envoltura**: `{"results": [{id, text}]}` (formato select2); `[]` ante cualquier error o campo inactivo | `pqr_autocomplete_by_ip` (300/h) |

### Radicación (`POST /documents`)

- **Lista blanca de campos:** solo los campos **activos** del formulario PQR con campo de formato asociado,
  más `sys_anonimo` (solo si el formulario muestra la opción anónimo) y `geolocalizacion`. Se ignora cualquier
  otro valor del cuerpo: `documentId` (editar un documento), `dependencia`, `formatId`, `destino_interno`…
- **Formato y rol los decide el servidor:** formato del formulario PQR, rol = `PublicIntakeRunner::intakeRoleId()`
  (primer rol activo de `radicador_web`), `webservice = 1`. El guardado (`SaveDocument`) corre dentro de
  `PublicIntakeRunner::run()` en una transacción.
- Rechaza si el formato no tiene el webservice habilitado (`The PQR form is not available`) o si el formato
  exige geolocalización y no llega (`Geolocation is required`).
- **Captcha:** solo si `APP_RECAPTCHA_SECRET_KEY` y `APP_RECAPTCHA_PUBLIC_KEY` tienen valor
  (`RecaptchaVerifier::isEnabled()` del núcleo); el formulario pinta el captcha si
  `APP_RECAPTCHA_PUBLIC_KEY` tenía valor al generar. Deben ir juntas. Desde 2026-11-25 el formulario
  envía la acción `pqr_submit` y el núcleo comprueba además puntaje (`APP_RECAPTCHA_MIN_SCORE`),
  acción y dominio de la respuesta de reCAPTCHA v3; según `APP_RECAPTCHA_MODE`, en `log` solo lo
  registra en `core_logger` (*"Captcha check failed"*) y en `enforce` lo rechaza (`Invalid Captcha`).
  Un formulario generado antes envía `submit` y queda registrado como `action_mismatch`: regenerar.
  La acción es la constante `PqrPublicController::RECAPTCHA_ACTION` de este bundle: la usan
  `submit()` al llamar a `RecaptchaVerifier::verify()` y la plantilla `formPqr.js.php` en
  `grecaptcha.execute()`, así que no pueden divergir (hasta el 2026-12-07 era
  `RecaptchaVerifier::ACTION_PQR_SUBMIT` del núcleo, que ya no existe). Detalle en
  `docs/funcionalidades/anti-automatizacion-ws.md` del núcleo.

### Anexos (`POST /files`, `DELETE /files/{ref}`)

- `field` debe ser un campo **activo** de tipo `Attached` del formulario (`Invalid attachment field` si no).
- Extensiones permitidas: `opciones.tipos` del campo (p. ej. `.pdf,.docx`); si no define, `pdf, jpg, jpeg,
  png, doc, docx, xls, xlsx, txt`. Tamaño máximo: `opciones.longitud` (MB) o 3 MB. Se validan en el servidor
  (`File type not allowed` / `File size not allowed`), no solo en el Dropzone.
- El archivo queda en `%kernel.share_dir%/public-uploads/` del núcleo (`PublicUploadService`), fuera de
  `public/`, con nombre aleatorio. El nombre original se conserva en el anexo creado.
- Al radicar: más referencias que `opciones.cantidad` → `Too many attachments`; una referencia que no existe,
  no tiene la forma esperada o se subió para **otro** campo → `Invalid attachment` y no se radica nada. Tras
  radicar, las referencias usadas se borran.

---

## Endpoints antiguos (formularios no regenerados)

Siguen existiendo, marcados con `#[LegacyPublicEndpoint]` (aceptan el token heredado de `generateWsToken`,
ver `docs/changelog.md` 2026-11-15). Se retiran cuando todos los clientes tengan el formulario regenerado.

| Método | Ruta | Estado |
|---|---|---|
| `POST` | `/api/pqr/webservice/saveDocument` | Sin captcha; recibe `formatId`, `dependencia` y rutas del cuerpo, que con el token anónimo se limitan (ver abajo). Es la ruta de los formularios generados sin `APP_RECAPTCHA_PUBLIC_KEY`. Desde 2026-11-25 lleva `#[RequiresCaptchaForPublicToken]` (núcleo): con el token heredado y el captcha configurado, en modo `log` de `APP_PUBLIC_LEGACY_TOKEN_MODE` registra en `core_logger` *"Public legacy token used a no-captcha route while captcha is enabled"*; en `enforce` exige captcha válido (antes un script la usaba para saltarse el captcha). Test: `Tests/Integration/LegacyNoCaptchaRouteTest.php` |
| `POST` | `/api/pqr/captcha/saveDocument` | Sin cambios (captcha vía `IHasCaptcha`; acción esperada `submit`, la de los formularios sin regenerar) |
| `GET` | `/api/pqr/searchByNumber` | Delega en `PqrPublicLookupService::searchByNumber()` |
| `GET` | `/api/pqr/historyForTimeline` | Delega en `PqrPublicLookupService::timeline()` (parámetro `infoCryp`) |
| `GET` | `/api/pqr/components/autocomplete/list` | Delega en `PqrPublicLookupService::autocomplete()` (`name`, `data[term]`, `data[id]`); devuelve `[]` para campos inactivos o inexistentes |

Con el token anónimo, las dos rutas `saveDocument` pasan por `PublicDocumentSaveGuard` del núcleo (desde
2026-12-29): solo crean, sin `documentExposeId` ni `anterior`, de formatos no hijos con `habilita_webservice`
en `info_ws`, con un rol activo del radicador web y con adjuntos de su temporal; si no, rechazan y queda en `core_logger`
(`Public legacy token save rejected`). Ver § Qué puede guardar el token anónimo en
`docs/funcionalidades/zona-publica-api-ws.md` del núcleo.

---

## Página de seguimiento (infoQR)

La URL de seguimiento (`FtPqrService::getUrlQR()`) se genera con un valor cifrado que referencia el
`ft_pqr.idft_pqr` y el `documento.iddocumento`. La generación usa `CryptController::encrypt()` con el formato:

```json
{"id": <pqr_id>, "documentId": <document_id>}
```

`infoQR.js` lo envía a `GET /api/ws/pqr/timeline?data=...`. `PqrPublicLookupService::timeline()` valida
primero su forma (`v2|<base64>` de libsodium, o hex del Blowfish heredado de QR antiguos), luego lo descifra y
comprueba que el `id` corresponda al documento; cualquier fallo responde `The tracking link is invalid`.

Se mantuvo este valor —y no un token de capacidad `pqr.track`— porque ya está impreso en el QR de los PDF
radicados: cambiarlo habría obligado a emitir un token por PDF y a seguir aceptando igual los QR existentes.

Esta misma URL se expone en el flujo de consulta por WhatsApp (WSO) como botón CTA "Ver más información".

---

## Problemas conocidos / gotchas

| Problema | Condición | Workaround |
|---|---|---|
| La radicación responde *"Contacte al administrador, Se debe definir la configuración de la respuesta"* | El formulario PQR no tiene `response_configuration.tercero` (`FtPqrService::createTercero()`) | Configurar la respuesta del formulario. Pasaba igual con el endpoint antiguo |
| Toda radicación responde `Invalid Captcha` | Las dos claves configuradas, pero el formulario se generó cuando `APP_RECAPTCHA_PUBLIC_KEY` estaba vacía (no envía el token) | Regenerar el formulario (`bin/console app:format:refresh pqr`) |
| Cada radicación queda en `core_logger` como `Captcha check failed` con `action_mismatch` (y con `APP_RECAPTCHA_MODE=enforce` se rechaza) | Formulario generado antes del 2026-11-25: envía la acción `submit` en vez de `pqr_submit` | Regenerar el formulario (`bin/console app:format:refresh pqr`) |
| Captcha responde `Error al consultar la API - captcha` | El servidor no valida el certificado TLS de Google (almacén de CA viejo, proxy que intercepta TLS) | Actualizar el almacén de CA; ver `docs/despliegue/actualizacion_clientes.md` del núcleo, 2026-11-15 |
| Anexos abandonados se acumulan | Ciudadano sube archivos y no radica | Sin purga automática todavía (pendiente en el plan del núcleo) |
| `TimeLine.js` pinta con `innerHTML` sin escapar | Página de seguimiento | Pendiente (punto E de la auditoría del núcleo) |
| La consulta por número muestra PQR anónimas sin pedir correo | PQR radicada sin `sys_email`: el filtro compara correo vacío con vacío | Mitigado con límite por IP (`pqr_status_by_ip`); pendiente |
