<?php
/**
 * Endpoint simple para que un asesor cierre el modo humano de un número
 * y el bot vuelva a contestar.
 *
 * Ejemplo:
 *   GET /asesor.php?accion=cerrar&telefono=573001112233&clave=TU_ADMIN_CLAVE
 *
 * La clave se compara con ADMIN_CLAVE del .env usando hash_equals.
 * No dejes este archivo sin ADMIN_CLAVE configurada.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conversaciones.php';

$esEntrada = PHP_SAPI === 'cli-server'
    || (isset($_SERVER['REQUEST_METHOD']) && PHP_SAPI !== 'cli');
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME'])) {
    $esEntrada = realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
}

if ($esEntrada) {
    $accion = (string) (parametroPeticion('accion') ?? '');
    $telefono = (string) (parametroPeticion('telefono') ?? '');
    $clave = (string) (parametroPeticion('clave') ?? '');
    $resultado = procesarAccionAsesor($accion, $telefono, $clave);
    http_response_code($resultado['http']);
    header('Content-Type: text/plain; charset=utf-8');
    echo $resultado['cuerpo'];
    exit;
}

/**
 * Lee un parámetro de GET o POST.
 *
 * @return string|null
 */
function parametroPeticion(string $nombre): ?string
{
    if (isset($_GET[$nombre])) {
        return (string) $_GET[$nombre];
    }
    if (isset($_POST[$nombre])) {
        return (string) $_POST[$nombre];
    }
    return null;
}

/**
 * @return array{http: int, cuerpo: string, ok: bool}
 */
function procesarAccionAsesor(string $accion, string $telefono, string $clave): array
{
    $esperada = envValor('ADMIN_CLAVE');
    if ($esperada === '' || !hash_equals($esperada, $clave)) {
        registrarLog('warning', 'Intento no autorizado en asesor.php');
        return ['http' => 403, 'cuerpo' => 'No autorizado', 'ok' => false];
    }

    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return ['http' => 400, 'cuerpo' => 'Falta telefono', 'ok' => false];
    }

    if ($accion === 'cerrar') {
        $prev = almacenConversaciones()->obtener($tel);
        $habia = is_array($prev) && ($prev['modo'] ?? '') === 'humano';
        cerrarModoHumano($tel, 'admin');
        registrarLog('info', 'Modo humano cerrado por asesor.php', ['telefono' => $tel]);
        return [
            'http'   => 200,
            'cuerpo' => $habia ? 'OK: modo humano cerrado' : 'OK: no había modo humano',
            'ok'     => true,
        ];
    }

    return ['http' => 400, 'cuerpo' => 'Acción no reconocida', 'ok' => false];
}
