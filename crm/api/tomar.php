<?php
/**
 * Asigna la conversación a un asesor. POST JSON {conversacion_id, asesor_id, asesor_nombre}
 * Requiere Authorization: Bearer CRM_API_TOKEN. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('tomar');
