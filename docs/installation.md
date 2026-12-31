# Instalación

```mermaid
flowchart LR
    A[doctrine:migrations:migrate] --> B[Publicar el formulario PQR]
    B --> C[Configurar la respuesta]
    C --> D[app:format:refresh]
    D --> E[app:generate:indexesPqr]
    E --> F[cache:clear]
```

El módulo está incluido en el repositorio principal de SAIA como submódulo Git.

## Pasos

```bash
# 1. Ejecutar migraciones Doctrine
php bin/console doctrine:migrations:migrate

# 2. Compilar frontend
cd public/views/modules/pqr
npm install
npm run build

# 3. Publicar el formulario y configurar la respuesta (ver los dos pasos manuales)

# 4. Regenerar los formatos (se corre desde public/)
cd public/ && ../bin/console app:format:refresh

# 5. Generar índices en BD
bin/console app:generate:indexesPqr
```

## Paso manual obligatorio — Publicar el formulario PQR

Las migraciones crean los formatos hijos `pqr_respuesta` y `pqr_calificacion`, pero **no crean el formato
padre `pqr`** (`nombre_tabla = ft_pqr`): ese formato se define desde la Administración, no por migración.

Antes de usar el módulo (y antes de correr `app:format:refresh` sobre todos los formatos), entrar a
`views/modules/pqr/dist/pqr/index.html`, configurar el formulario y presionar **Publicar**
(`PUT /form/publish` → `PqrFormController::publish()` → `PqrFormService::publish()`). Ese paso crea el
formato `pqr` y vincula `pqr_respuesta`/`pqr_calificacion` como sus hijos. Sin este paso, `pqr_respuesta`
queda sin padre resuelto y `format:refresh` falla con `Debe definir la funcion en el campo pqr`.

## Paso manual obligatorio — Configurar la respuesta del formulario

Después de publicar, abrir la configuración de la respuesta
(`views/modules/pqr/dist/respuestaPqr/index.html`), elegir qué campos del formulario forman los datos del
tercero y guardar (`PUT /api/pqr/form/updateResponseSetting`, queda en
`pqr_forms.response_configuration.tercero`).

Sin este paso el formulario se ve bien, pero **toda radicación falla con error 400** y el mensaje
«Contacte al administrador, Se debe definir la configuración de la respuesta».

## Verificación

```bash
# Validar mapeo ORM
php bin/console doctrine:schema:validate

# Limpiar caché
php bin/console cache:clear
```

## Requisitos

- Symfony 7.4 / PHP 8.4+
- MySQL 8 (driver personalizado `CustomMySQLDriver`)
- Node.js 18+ (para compilar frontend)
- Bundle `ia` opcional — el módulo funciona sin él
