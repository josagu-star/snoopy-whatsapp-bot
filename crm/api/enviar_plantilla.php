<?php
/**
 * Envía una plantilla aprobada al cliente (sirve con la ventana de 24 h cerrada).
 * POST JSON {conversacion_id | wa_id, asesor_id, asesor_nombre, plantilla, idioma, variables, variables_encabezado, idempotencia}
 * Requiere Authorization: Bearer CRM_API_TOKEN. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('enviar_plantilla');
