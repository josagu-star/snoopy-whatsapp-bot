<?php
/**
 * Cierra la conversación y devuelve al cliente a Snoopy. POST JSON {conversacion_id, asesor_id, despedida}
 * Requiere Authorization: Bearer CRM_API_TOKEN. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('cerrar');
