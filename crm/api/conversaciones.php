<?php
/**
 * Lista conversaciones. GET ?estado=abiertas|pendiente|en_atencion|cerrada|todas&limite=50
 * Requiere Authorization: Bearer CRM_API_TOKEN. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('conversaciones');
