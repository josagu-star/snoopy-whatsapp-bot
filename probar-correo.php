<?php
/**
 * Prueba de envío de correo (API turboSMTP o SMTP) desde el navegador.
 *
 * 1. Súbelo junto al bot, configura el .env y ábrelo así:
 *      https://tudominio/.../probar-correo.php?clave=TU_CORREO_PRUEBA_CLAVE
 * 2. Escribe el correo de destino y pulsa Enviar.
 * 3. BORRA este archivo del servidor cuando termines. No lo dejes publicado.
 *
 * La clave se compara con CORREO_PRUEBA_CLAVE (o, si está vacía, con ADMIN_CLAVE)
 * usando hash_equals. Sin clave configurada el script no funciona.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/correo.php';

$esEntrada = PHP_SAPI === 'cli-server'
    || (isset($_SERVER['REQUEST_METHOD']) && PHP_SAPI !== 'cli');
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME'])) {
    $esEntrada = realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
}

if ($esEntrada) {
    $resultado = procesarPruebaCorreo($_GET, $_POST, $_SERVER['REQUEST_METHOD'] ?? 'GET');
    http_response_code($resultado['http']);
    header('Content-Type: text/html; charset=utf-8');
    echo $resultado['cuerpo'];
    exit;
}

/**
 * @param array<string, mixed> $get
 * @param array<string, mixed> $post
 * @return array{http: int, cuerpo: string, ok: bool}
 */
function procesarPruebaCorreo(array $get, array $post, string $metodo): array
{
    $esperada = envValor('CORREO_PRUEBA_CLAVE');
    if ($esperada === '' || strpos($esperada, 'REEMPLAZA_') === 0) {
        $esperada = envValor('ADMIN_CLAVE');
    }
    $clave = isset($get['clave']) ? (string) $get['clave'] : (isset($post['clave']) ? (string) $post['clave'] : '');
    if ($esperada === '' || strpos($esperada, 'REEMPLAZA_') === 0 || !hash_equals($esperada, $clave)) {
        registrarLog('warning', 'Intento no autorizado en probar-correo.php');
        return ['http' => 403, 'cuerpo' => paginaPruebaCorreo('No autorizado. Falta o no coincide la clave.', '', false, $clave), 'ok' => false];
    }

    $destino = isset($post['destino']) ? trim((string) $post['destino']) : '';
    $aviso = 'Este archivo es solo para comprobar que el servidor puede salir hacia turboSMTP. Bórralo del hosting cuando termines la prueba.';
    if (strtoupper($metodo) !== 'POST') {
        return ['http' => 200, 'cuerpo' => paginaPruebaCorreo($aviso, '', true, $clave), 'ok' => true];
    }
    if (!correoEsValido($destino)) {
        return ['http' => 400, 'cuerpo' => paginaPruebaCorreo('El correo de destino no es válido.', $destino, true, $clave), 'ok' => false];
    }

    $r = enviarCorreo(
        $destino,
        'Prueba de correo de Snoopy',
        "Hola.\n\nSi recibes este mensaje, el envío de correo de Snoopy funciona.\n\nPuedes borrar el archivo probar-correo.php del servidor.",
        '<p>Hola.</p><p>Si recibes este mensaje, el envío de correo de Snoopy funciona.</p><p>Puedes borrar el archivo <strong>probar-correo.php</strong> del servidor.</p>'
    );

    $ok = !empty($r['ok']);
    $detalle = $ok
        ? 'Correo aceptado por ' . (string) ($r['proveedor'] ?? 'el proveedor') . ' (método ' . metodoCorreo() . '). Revisa la bandeja de ' . htmlspecialchars(enmascararCorreo($destino), ENT_QUOTES, 'UTF-8') . '.'
        : 'No se pudo enviar. Revisa logs/whatsapp.log (ahí no aparece la contraseña). Motivo: ' . htmlspecialchars((string) ($r['error'] ?? 'desconocido'), ENT_QUOTES, 'UTF-8') . '. Si tu hosting bloquea la salida a 25/465/587, usa CORREO_METODO=api (HTTPS a api.turbo-smtp.com).';
    registrarLog($ok ? 'info' : 'error', 'Prueba de correo desde probar-correo.php', [
        'destino'   => enmascararCorreo($destino),
        'proveedor' => $r['proveedor'] ?? '',
        'ok'        => $ok,
    ]);
    return ['http' => $ok ? 200 : 502, 'cuerpo' => paginaPruebaCorreo($detalle, $destino, true, $clave), 'ok' => $ok];
}

function paginaPruebaCorreo(string $mensaje, string $destino, bool $mostrarFormulario, string $clave): string
{
    $msg = htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8');
    $dest = htmlspecialchars($destino, ENT_QUOTES, 'UTF-8');
    $claveQ = htmlspecialchars($clave, ENT_QUOTES, 'UTF-8');
    $form = '';
    if ($mostrarFormulario) {
        $form = '<form method="post" action="?clave=' . $claveQ . '">'
            . '<label>Correo de destino<br><input type="email" name="destino" value="' . $dest . '" required style="width:100%;max-width:28rem;padding:8px;"></label>'
            . '<p><button type="submit" style="padding:8px 16px;">Enviar prueba</button></p>'
            . '</form>';
    }
    return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Prueba de correo — Snoopy</title></head><body style="font-family:Arial,sans-serif;max-width:40rem;margin:2rem auto;padding:0 1rem;color:#222;">'
        . '<h1>Prueba de correo</h1>'
        . '<p>' . $msg . '</p>'
        . $form
        . '<p style="color:#a00;"><strong>Borra este archivo (probar-correo.php) del servidor cuando termines.</strong></p>'
        . '</body></html>';
}
