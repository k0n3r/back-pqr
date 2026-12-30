# Webservice público

Al publicar el formulario (`PUT /api/pqr/form/publish`), el sistema genera automáticamente los archivos necesarios para el webservice. No requiere autenticación.

## URLs

| URL | Descripción |
|---|---|
| `https://DOMINIO/ws/pqr` | Formulario público de radicación |
| `https://DOMINIO/ws/pqr/consulta` | Consulta de estado por número de radicado |
| `https://DOMINIO/ws/pqr/calificacion` | Calificación de la respuesta recibida |

## Radicación

El ciudadano accede, completa el formulario con los campos configurados y su PQR queda radicada en SAIA.

Endpoints de radicación:

| Método | Ruta | Descripción |
|---|---|---|
| `POST` | `/api/ws/pqr/documents` | Radica PQR desde el formulario público (desde 2026-11-15, sin token de funcionario; captcha si hay clave secreta). Anexos previos con `POST /api/ws/pqr/files` |
| `POST` | `/api/pqr/webservice/saveDocument` | Antiguo: solo formularios generados antes de 2026-11-15 |
| `POST` | `/api/pqr/captcha/saveDocument` | Antiguo, con validación CAPTCHA: solo formularios generados antes de 2026-11-15 |

En los endpoints antiguos, el token anónimo solo crea PQR de un formato con `habilita_webservice` y con un
rol del radicador web (ver [`02-webservice-publico.md`](02-webservice-publico.md#endpoints-antiguos-formularios-no-regenerados)).

La respuesta contiene el número de radicado: `{"message": "OK", "data": {"number": "PQR-2026-0001234", "messageBody": "..."}}`.

Detalle de todos los endpoints de `/api/ws/pqr` (anexos, consulta, seguimiento, autocompletado) y del paso de
regeneración por cliente: [`02-webservice-publico.md`](02-webservice-publico.md).

## Generación de archivos

Al publicar, `PqrFormService::publish()` invoca los generadores en `Services/controllers/generadoresWs/` que producen los archivos HTML/JS/PHP del formulario público. Los templates base están en `Services/controllers/templates/`.

## Calificación

Accesible desde el enlace enviado en el email de respuesta. El ciudadano completa la encuesta y el registro queda en `ft_pqr_calificacion`. El webservice de calificación se genera con `WebserviceCalificacion.php`.
