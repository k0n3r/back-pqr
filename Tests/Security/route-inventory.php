<?php

declare(strict_types=1);

/**
 * Rutas de este bundle para los inventarios de seguridad del núcleo
 * (`tests/Support/BundleRouteInventory.php`). Una ruta anónima nueva o una ruta con `{documentId}`
 * sin `#[IsGranted(DocumentVoter::…)]` hace fallar esos tests hasta declararla aquí con un
 * comentario que diga por qué.
 */
return [
    // AnonymousRouteInventoryTest: rutas alcanzables sin autenticarse
    'anonymous' => [
        // Formulario público de PQR (F2): alta anónima con captcha y límites por IP
        'POST /api/ws/pqr/files',
        'DELETE /api/ws/pqr/files/{ref}',
        'POST /api/ws/pqr/documents',
        'GET /api/ws/pqr/status',
        'GET /api/ws/pqr/timeline',
        'GET /api/ws/pqr/fields/{name}/options',
    ],
    // DocumentRouteInventoryTest: rutas con {documentId} que aún no comprueban acceso al documento
    'document_pending' => [],
];
