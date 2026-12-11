<?php
/**
 * Envía un texto al cliente por WhatsApp. POST JSON {conversacion_id, asesor_id, texto}
 * Requiere Authorization: Bearer CRM_API_TOKEN. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('enviar');
