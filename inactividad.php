<?php
/**
 * Cron de inactividad: si el bot habló último y el cliente no responde,
 * se pregunta "¿Sigues ahí?" y luego se cierra la conversación.
 *
 * Uso (crontab, cada 1-5 minutos), por ejemplo:
 *
 *   cada 2 min: php /ruta/a/tu/bot/inactividad.php
 *
 * Se ejecuta por CLI sin clave. Si se llama por HTTP, exige
 * ?clave=ADMIN_CLAVE (comparada con hash_equals).
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/conversaciones.php';
require_once __DIR__ . '/perfil.php';

$esEntrada = PHP_SAPI === 'cli-server'
    || (isset($_SERVER['REQUEST_METHOD']) && PHP_SAPI !== 'cli');
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME'])) {
    $esEntrada = realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
} elseif (PHP_SAPI === 'cli') {
    $esEntrada = true;
}

if ($esEntrada) {
    $clave = '';
    if (PHP_SAPI !== 'cli') {
        if (isset($_GET['clave'])) {
            $clave = (string) $_GET['clave'];
        } elseif (isset($_POST['clave'])) {
            $clave = (string) $_POST['clave'];
        }
    }

    if (!autorizarEjecucionInactividad($clave)) {
        registrarLog('warning', 'Intento no autorizado en inactividad.php');
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No autorizado';
        exit;
    }

    $resultado = procesarConversacionesInactivas();
    $cuerpo = sprintf(
        "OK avisos=%d cierres=%d omitidas=%d errores=%d\n",
        $resultado['avisos'],
        $resultado['cierres'],
        $resultado['omitidas'],
        $resultado['errores']
    );
    if (PHP_SAPI !== 'cli') {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $cuerpo;
    exit;
}
