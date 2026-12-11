<?php
/**
 * Mensajes de una conversación. GET ?conversacion_id=12&desde_id=0 (desde_id sirve para el polling)
 * Requiere Authorization: Bearer CRM_API_TOKEN. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('mensajes');
