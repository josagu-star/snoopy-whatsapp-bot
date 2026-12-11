<?php
/**
 * Lista las plantillas de WhatsApp aprobadas (APPROVED) de la WABA. GET ?idioma=&categoria=&refrescar=1
 * Requiere Authorization: Bearer CRM_API_TOKEN y WA_WABA_ID en el .env. Ver crm/api.php.
 */
require_once __DIR__ . '/../api.php';
crmApiAtenderPeticion('plantillas');
