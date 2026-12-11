<?php
/**
 * Envío del código de verificación por correo.
 *
 * CORREO_METODO:
 *   api  — API HTTP de turboSMTP (por defecto, recomendado).
 *          POST /api/v2/mail/send con cabeceras consumerKey y consumerSecret.
 *   smtp — cliente SMTP nativo (sockets), p. ej. pro.turbo-smtp.com.
 *   log  — no envía nada; guarda el correo en memoria para pruebas.
 *
 * Compatible con PHP 7.4+. Sin Composer ni PHPMailer.
 *
 * El código, la contraseña SMTP y el Consumer Secret nunca se escriben
 * en logs/whatsapp.log.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/sms.php';

/* ------------------------------------------------------------------ */
/* Utilidades                                                          */
/* ------------------------------------------------------------------ */

function normalizarCorreo(string $correo): string
{
    return trim($correo);
}

function correoEsValido(string $correo): bool
{
    $correo = trim($correo);
    if ($correo === '' || preg_match('/[\r\n]/', $correo)) {
        return false;
    }
    return (bool) filter_var($correo, FILTER_VALIDATE_EMAIL);
}

/**
 * Enmascara el correo para mostrarlo al cliente y en los logs.
 * Ej.: juan@example.com → ju***@example.com
 */
function enmascararCorreo(string $correo): string
{
    $correo = trim($correo);
    $pos = strrpos($correo, '@');
    if ($pos === false) {
        return '***';
    }
    $local = substr($correo, 0, $pos);
    $dominio = substr($correo, $pos);
    if ($local === '') {
        return '***' . $dominio;
    }
    $visibles = strlen($local) === 1 ? 1 : 2;
    return substr($local, 0, $visibles) . '***' . $dominio;
}

function timeoutCorreo(): int
{
    $n = (int) envValor('TURBOSMTP_TIMEOUT', envValor('SMTP_TIMEOUT', envValor('CORREO_TIMEOUT', '15')));
    return $n > 0 ? $n : 15;
}

function metodoCorreo(): string
{
    $m = strtolower(trim(envValor('CORREO_METODO', 'api')));
    if ($m === 'smtp' || $m === 'log') {
        return $m;
    }
    return 'api';
}

function remitenteCorreo(): string
{
    $r = envValor('CORREO_REMITENTE');
    if ($r === '') {
        $r = envValor('SMTP_REMITENTE');
    }
    return normalizarCorreo($r);
}

function nombreRemitenteCorreo(): string
{
    $n = envValor('CORREO_NOMBRE_REMITENTE');
    if ($n === '') {
        $n = envValor('SMTP_NOMBRE_REMITENTE');
    }
    return trim($n);
}

/**
 * "Nombre <correo@dominio>" o solo el correo, listo para cabecera From o el
 * campo from de la API de turboSMTP.
 */
function formatoFromCorreo(string $email, string $nombre): string
{
    if ($nombre === '') {
        return $email;
    }
    return $nombre . ' <' . $email . '>';
}

function asuntoCorreoCodigo(): string
{
    $a = envValor('OTP_ASUNTO_CORREO', 'Tu código de verificación');
    return str_replace(["\r", "\n"], '', $a);
}

function textoPlanoCorreoCodigo(string $codigo): string
{
    $plantilla = envValor(
        'OTP_TEXTO_CORREO',
        envValor('OTP_TEXTO_SMS', 'Tu código de verificación es {codigo}. Vence en {minutos} minutos. No lo compartas.')
    );
    return strtr($plantilla, [
        '{codigo}'  => $codigo,
        '{minutos}' => (string) (function_exists('minutosVigenciaOtp') ? minutosVigenciaOtp() : 5),
    ]);
}

function textoHtmlCorreoCodigo(string $codigo): string
{
    $minutos = function_exists('minutosVigenciaOtp') ? minutosVigenciaOtp() : 5;
    $codigoHtml = htmlspecialchars($codigo, ENT_QUOTES, 'UTF-8');
    return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Código de verificación</title></head>'
        . '<body style="font-family:Arial,Helvetica,sans-serif;color:#222;line-height:1.5;padding:24px;">'
        . '<p>Tu código de verificación es:</p>'
        . '<p style="font-size:28px;letter-spacing:6px;font-weight:bold;color:#111;">' . $codigoHtml . '</p>'
        . '<p>Vence en ' . (int) $minutos . ' minutos. No lo compartas.</p>'
        . '</body></html>';
}

function credencialPlaceholder(string $valor): bool
{
    return $valor === '' || strpos($valor, 'REEMPLAZA_') === 0;
}

/* ------------------------------------------------------------------ */
/* Envío público                                                       */
/* ------------------------------------------------------------------ */

/**
 * Envía el código de verificación al correo del cliente.
 *
 * @return array{ok: bool, http: int, error?: string, proveedor: string}
 */
function enviarCodigoPorCorreo(string $destino, string $codigo): array
{
    return enviarCorreo($destino, asuntoCorreoCodigo(), textoPlanoCorreoCodigo($codigo), textoHtmlCorreoCodigo($codigo));
}

/**
 * @return array{ok: bool, http: int, error?: string, proveedor: string}
 */
function enviarCorreo(string $para, string $asunto, string $texto, string $html = ''): array
{
    $para = normalizarCorreo($para);
    if (!correoEsValido($para)) {
        registrarLog('error', 'Correo destino inválido', ['destino' => enmascararCorreo($para)]);
        return ['ok' => false, 'http' => 0, 'error' => 'Destino inválido', 'proveedor' => 'correo'];
    }
    $asunto = str_replace(["\r", "\n"], '', $asunto);

    if (isset($GLOBALS['correo_enviar_prueba']) && is_callable($GLOBALS['correo_enviar_prueba'])) {
        $r = call_user_func($GLOBALS['correo_enviar_prueba'], $para, $asunto, $texto, $html);
        return is_array($r) ? $r : ['ok' => false, 'http' => 0, 'error' => 'Mock inválido', 'proveedor' => 'correo'];
    }

    $metodo = metodoCorreo();
    if ($metodo === 'log') {
        return enviarCorreoLog($para, $asunto, $texto, $html);
    }
    if ($metodo === 'smtp') {
        return enviarCorreoSmtp($para, $asunto, $texto, $html);
    }
    return enviarCorreoApiTurboSmtp($para, $asunto, $texto, $html);
}

/**
 * Proveedor falso para pruebas. Guarda los envíos en $GLOBALS['correo_enviados_prueba'].
 *
 * @return array{ok: bool, http: int, error?: string, proveedor: string}
 */
function enviarCorreoLog(string $para, string $asunto, string $texto, string $html): array
{
    if (!isset($GLOBALS['correo_enviados_prueba']) || !is_array($GLOBALS['correo_enviados_prueba'])) {
        $GLOBALS['correo_enviados_prueba'] = [];
    }
    $forzarFallo = !empty($GLOBALS['correo_forzar_fallo_prueba']);
    $GLOBALS['correo_enviados_prueba'][] = [
        'para'      => $para,
        'asunto'    => $asunto,
        'texto'     => $texto,
        'html'      => $html,
        'proveedor' => 'log',
        'simulado'  => true,
        'fallido'   => $forzarFallo,
    ];
    registrarLog('info', 'Correo simulado (CORREO_METODO=log): no se envió por red', [
        'destino' => enmascararCorreo($para),
    ]);
    if ($forzarFallo) {
        return ['ok' => false, 'http' => 0, 'error' => 'Fallo simulado', 'proveedor' => 'log'];
    }
    return ['ok' => true, 'http' => 200, 'proveedor' => 'log'];
}

/* ------------------------------------------------------------------ */
/* API HTTP de turboSMTP                                               */
/* ------------------------------------------------------------------ */

/**
 * POST https://api.turbo-smtp.com/api/v2/mail/send
 * Cabeceras: consumerKey, consumerSecret, Content-Type: application/json
 * Cuerpo: from, to, subject, content, html_content
 * Éxito: HTTP 200 y {"message":"OK","mid":...}
 *
 * Documentación: https://serversmtp.com/docs/api-reference/send-email
 *
 * @return array{ok: bool, http: int, error?: string, proveedor: string}
 */
function enviarCorreoApiTurboSmtp(string $para, string $asunto, string $texto, string $html): array
{
    $url = envValor('TURBOSMTP_API_URL', 'https://api.turbo-smtp.com/api/v2/mail/send');
    $key = envValor('TURBOSMTP_CONSUMER_KEY');
    $secret = envValor('TURBOSMTP_CONSUMER_SECRET');
    if (credencialPlaceholder($key) || credencialPlaceholder($secret)) {
        registrarLog('error', 'Faltan TURBOSMTP_CONSUMER_KEY o TURBOSMTP_CONSUMER_SECRET en .env');
        return ['ok' => false, 'http' => 0, 'error' => 'turboSMTP sin configurar', 'proveedor' => 'turbosmtp'];
    }
    $fromEmail = remitenteCorreo();
    if (!correoEsValido($fromEmail)) {
        registrarLog('error', 'Falta un remitente válido (CORREO_REMITENTE o SMTP_REMITENTE) en .env');
        return ['ok' => false, 'http' => 0, 'error' => 'Remitente sin configurar', 'proveedor' => 'turbosmtp'];
    }

    $cuerpoArr = [
        'from'    => formatoFromCorreo($fromEmail, nombreRemitenteCorreo()),
        'to'      => $para,
        'subject' => $asunto,
        'content' => $texto,
    ];
    if ($html !== '') {
        $cuerpoArr['html_content'] = $html;
    }
    $cuerpo = json_encode($cuerpoArr, JSON_UNESCAPED_UNICODE);
    if ($cuerpo === false) {
        return ['ok' => false, 'http' => 0, 'error' => 'No se pudo armar el JSON', 'proveedor' => 'turbosmtp'];
    }

    $r = solicitudHttpExterna('POST', $url, [
        'consumerKey: ' . $key,
        'consumerSecret: ' . $secret,
        'Content-Type: application/json',
        'Accept: application/json',
    ], $cuerpo, timeoutCorreo());

    $http = (int) ($r['http'] ?? 0);
    $json = json_decode((string) ($r['body'] ?? ''), true);
    $mensajeApi = (is_array($json) && isset($json['message'])) ? (string) $json['message'] : '';
    $mid = (is_array($json) && array_key_exists('mid', $json)) ? $json['mid'] : null;
    $ok = $http >= 200 && $http < 300 && (strcasecmp($mensajeApi, 'OK') === 0 || $mid !== null);
    if (strcasecmp($mensajeApi, 'error') === 0) {
        $ok = false;
    }

    if (!$ok) {
        registrarLog('error', 'turboSMTP rechazó el envío por API', [
            'http'     => $http,
            'destino'  => enmascararCorreo($para),
            'mensaje'  => $mensajeApi !== '' ? $mensajeApi : ($r['error'] ?? null),
        ]);
        return [
            'ok'        => false,
            'http'      => $http,
            'error'     => $mensajeApi !== '' ? $mensajeApi : 'Fallo al enviar',
            'proveedor' => 'turbosmtp',
        ];
    }

    registrarLog('info', 'Correo enviado por API turboSMTP', [
        'destino' => enmascararCorreo($para),
        'http'    => $http,
    ]);
    return ['ok' => true, 'http' => $http, 'proveedor' => 'turbosmtp'];
}

/* ------------------------------------------------------------------ */
/* Cliente SMTP nativo                                                 */
/* ------------------------------------------------------------------ */

function smtpHost(): string
{
    $h = trim(envValor('SMTP_HOST', 'pro.turbo-smtp.com'));
    return $h !== '' ? $h : 'pro.turbo-smtp.com';
}

function smtpPuerto(): int
{
    $n = (int) envValor('SMTP_PUERTO', '587');
    return $n > 0 ? $n : 587;
}

/**
 * ssl (465 / 25025, TLS implícito), tls (587 / 2525 / 25, STARTTLS) o none.
 */
function smtpSeguridad(): string
{
    $s = strtolower(trim(envValor('SMTP_SEGURIDAD')));
    if ($s === 'ssl' || $s === 'tls' || $s === 'starttls' || $s === 'none' || $s === 'ninguna') {
        return $s === 'starttls' ? 'tls' : ($s === 'ninguna' ? 'none' : $s);
    }
    $p = smtpPuerto();
    if ($p === 465 || $p === 25025) {
        return 'ssl';
    }
    if ($p === 587 || $p === 2525 || $p === 25) {
        return 'tls';
    }
    return 'none';
}

function smtpUsuario(): string
{
    $u = envValor('SMTP_USUARIO');
    return $u !== '' ? $u : envValor('TURBOSMTP_CONSUMER_KEY');
}

function smtpClave(): string
{
    $c = envValor('SMTP_CLAVE');
    return $c !== '' ? $c : envValor('TURBOSMTP_CONSUMER_SECRET');
}

function smtpVerificarSsl(): bool
{
    return envValor('SMTP_SSL_VERIFICAR', '1') !== '0';
}

/**
 * @return array{ok: bool, http: int, error?: string, proveedor: string}
 */
function enviarCorreoSmtp(string $para, string $asunto, string $texto, string $html): array
{
    $fromEmail = remitenteCorreo();
    if (!correoEsValido($fromEmail)) {
        registrarLog('error', 'Falta un remitente válido (CORREO_REMITENTE o SMTP_REMITENTE) en .env');
        return ['ok' => false, 'http' => 0, 'error' => 'Remitente sin configurar', 'proveedor' => 'smtp'];
    }
    $usuario = smtpUsuario();
    $clave = smtpClave();
    if (credencialPlaceholder($usuario) || credencialPlaceholder($clave)) {
        registrarLog('error', 'Faltan credenciales SMTP (SMTP_USUARIO/SMTP_CLAVE o TURBOSMTP_CONSUMER_KEY/SECRET)');
        return ['ok' => false, 'http' => 0, 'error' => 'SMTP sin configurar', 'proveedor' => 'smtp'];
    }

    $mensaje = construirMensajeMime($fromEmail, nombreRemitenteCorreo(), $para, $asunto, $texto, $html);
    $r = smtpEnviarMensaje(smtpHost(), smtpPuerto(), smtpSeguridad(), $usuario, $clave, $fromEmail, $para, $mensaje, timeoutCorreo(), smtpVerificarSsl());
    if (empty($r['ok'])) {
        registrarLog('error', 'El servidor SMTP rechazó el envío', [
            'destino' => enmascararCorreo($para),
            'host'    => smtpHost(),
            'puerto'  => smtpPuerto(),
            'codigo'  => $r['codigo'] ?? 0,
            'error'   => $r['error'] ?? null,
        ]);
        return ['ok' => false, 'http' => (int) ($r['codigo'] ?? 0), 'error' => (string) ($r['error'] ?? 'Fallo SMTP'), 'proveedor' => 'smtp'];
    }
    registrarLog('info', 'Correo enviado por SMTP', [
        'destino' => enmascararCorreo($para),
        'host'    => smtpHost(),
        'puerto'  => smtpPuerto(),
    ]);
    return ['ok' => true, 'http' => 250, 'proveedor' => 'smtp'];
}

/**
 * @return array{ok: bool, codigo?: int, error?: string, texto?: string}
 */
function smtpEnviarMensaje(
    string $host,
    int $puerto,
    string $seguridad,
    string $usuario,
    string $clave,
    string $fromEmail,
    string $para,
    string $mensaje,
    int $timeout,
    bool $verificarSsl
): array {
    $fp = smtpConectar($host, $puerto, $seguridad, $timeout, $verificarSsl);
    if (!is_resource($fp)) {
        return ['ok' => false, 'codigo' => 0, 'error' => is_string($fp) ? $fp : 'No se pudo conectar al SMTP'];
    }

    try {
        $saludo = smtpLeerRespuesta($fp);
        if (($saludo['codigo'] ?? 0) !== 220) {
            return ['ok' => false, 'codigo' => (int) ($saludo['codigo'] ?? 0), 'error' => 'Saludo SMTP inesperado', 'texto' => $saludo['texto'] ?? ''];
        }

        $ehloHost = smtpNombreEhlo($fromEmail);
        $ehlo = smtpComando($fp, 'EHLO ' . $ehloHost, 200, 299, false);
        if (empty($ehlo['ok'])) {
            $ehlo = smtpComando($fp, 'HELO ' . $ehloHost, 200, 299, false);
            if (empty($ehlo['ok'])) {
                return ['ok' => false, 'codigo' => (int) ($ehlo['codigo'] ?? 0), 'error' => 'EHLO/HELO rechazado'];
            }
        }

        if ($seguridad === 'tls') {
            $tls = smtpComando($fp, 'STARTTLS', 200, 299, false);
            if (empty($tls['ok'])) {
                return ['ok' => false, 'codigo' => (int) ($tls['codigo'] ?? 0), 'error' => 'STARTTLS rechazado'];
            }
            $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $crypto = $crypto | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            $okCrypto = @stream_socket_enable_crypto($fp, true, $crypto);
            if ($okCrypto !== true) {
                return ['ok' => false, 'codigo' => 0, 'error' => 'No se pudo negociar TLS (STARTTLS)'];
            }
            $ehlo = smtpComando($fp, 'EHLO ' . $ehloHost, 200, 299, false);
            if (empty($ehlo['ok'])) {
                return ['ok' => false, 'codigo' => (int) ($ehlo['codigo'] ?? 0), 'error' => 'EHLO posterior a STARTTLS rechazado'];
            }
        }

        $anunciado = strtoupper((string) ($ehlo['texto'] ?? ''));
        $auth = smtpAutenticar($fp, $usuario, $clave, $anunciado);
        if (empty($auth['ok'])) {
            return ['ok' => false, 'codigo' => (int) ($auth['codigo'] ?? 0), 'error' => (string) ($auth['error'] ?? 'AUTH rechazado')];
        }

        $mail = smtpComando($fp, 'MAIL FROM:<' . $fromEmail . '>', 200, 299, false);
        if (empty($mail['ok'])) {
            return ['ok' => false, 'codigo' => (int) ($mail['codigo'] ?? 0), 'error' => 'MAIL FROM rechazado'];
        }
        $rcpt = smtpComando($fp, 'RCPT TO:<' . $para . '>', 200, 299, false);
        if (empty($rcpt['ok'])) {
            return ['ok' => false, 'codigo' => (int) ($rcpt['codigo'] ?? 0), 'error' => 'RCPT TO rechazado'];
        }
        $data = smtpComando($fp, 'DATA', 300, 399, false);
        if (empty($data['ok'])) {
            return ['ok' => false, 'codigo' => (int) ($data['codigo'] ?? 0), 'error' => 'DATA rechazado'];
        }

        $cuerpo = smtpPrepararDatos($mensaje) . "\r\n.";
        fwrite($fp, $cuerpo . "\r\n");
        $fin = smtpLeerRespuesta($fp);
        if (($fin['codigo'] ?? 0) < 200 || ($fin['codigo'] ?? 0) > 299) {
            return ['ok' => false, 'codigo' => (int) ($fin['codigo'] ?? 0), 'error' => 'El servidor no aceptó el mensaje'];
        }

        smtpComando($fp, 'QUIT', 200, 299, false);
        return ['ok' => true, 'codigo' => (int) $fin['codigo']];
    } finally {
        if (is_resource($fp)) {
            fclose($fp);
        }
    }
}

/**
 * @param mixed $fp
 * @return array{ok: bool, codigo: int, texto: string, error?: string}
 */
function smtpAutenticar($fp, string $usuario, string $clave, string $anunciadoEhlo): array
{
    $tieneLogin = strpos($anunciadoEhlo, 'LOGIN') !== false;
    $tienePlain = strpos($anunciadoEhlo, 'PLAIN') !== false;
    // Si el servidor no anuncia mecanismos, se intenta LOGIN y luego PLAIN.
    if ($tieneLogin || !$tienePlain) {
        $r = smtpComando($fp, 'AUTH LOGIN', 300, 399, true);
        if (!empty($r['ok'])) {
            $u = smtpComando($fp, base64_encode($usuario), 300, 399, true);
            if (empty($u['ok'])) {
                return ['ok' => false, 'codigo' => (int) $u['codigo'], 'texto' => $u['texto'] ?? '', 'error' => 'AUTH LOGIN: usuario rechazado'];
            }
            $p = smtpComando($fp, base64_encode($clave), 200, 299, true);
            if (empty($p['ok'])) {
                return ['ok' => false, 'codigo' => (int) $p['codigo'], 'texto' => $p['texto'] ?? '', 'error' => 'AUTH LOGIN: contraseña rechazada'];
            }
            return $p;
        }
        if ($tieneLogin) {
            return ['ok' => false, 'codigo' => (int) ($r['codigo'] ?? 0), 'texto' => $r['texto'] ?? '', 'error' => 'AUTH LOGIN rechazado'];
        }
    }

    $payload = base64_encode("\0" . $usuario . "\0" . $clave);
    $r = smtpComando($fp, 'AUTH PLAIN ' . $payload, 200, 299, true);
    if (empty($r['ok'])) {
        $r['error'] = 'AUTH PLAIN rechazado';
    }
    return $r;
}

/**
 * @return resource|string  Recurso del socket o mensaje de error.
 */
function smtpConectar(string $host, int $puerto, string $seguridad, int $timeout, bool $verificarSsl)
{
    $transporte = $seguridad === 'ssl' ? 'ssl://' : 'tcp://';
    $contexto = stream_context_create([
        'ssl' => [
            'verify_peer'       => $verificarSsl,
            'verify_peer_name'  => $verificarSsl,
            'allow_self_signed' => !$verificarSsl,
            'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ],
    ]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(
        $transporte . $host . ':' . $puerto,
        $errno,
        $errstr,
        $timeout,
        STREAM_CLIENT_CONNECT,
        $contexto
    );
    if (!is_resource($fp)) {
        return 'No se pudo conectar a ' . $host . ':' . $puerto . ($errstr !== '' ? ' (' . $errstr . ')' : '');
    }
    stream_set_timeout($fp, $timeout);
    stream_set_blocking($fp, true);
    return $fp;
}

/**
 * @param resource $fp
 * @return array{ok: bool, codigo: int, texto: string, error?: string}
 */
function smtpLeerRespuesta($fp): array
{
    $lineas = [];
    $codigo = 0;
    while (true) {
        $linea = fgets($fp, 8192);
        $meta = stream_get_meta_data($fp);
        if (!empty($meta['timed_out'])) {
            return ['ok' => false, 'codigo' => 0, 'texto' => implode("\n", $lineas), 'error' => 'Tiempo de espera agotado en SMTP'];
        }
        if ($linea === false) {
            return ['ok' => false, 'codigo' => $codigo, 'texto' => implode("\n", $lineas), 'error' => 'El servidor SMTP cerró la conexión'];
        }
        $linea = rtrim($linea, "\r\n");
        $lineas[] = $linea;
        if (preg_match('/^(\d{3})([\- ]|$)/', $linea, $m)) {
            $codigo = (int) $m[1];
            if ($m[2] !== '-') {
                break;
            }
            continue;
        }
        break;
    }
    $ok = $codigo >= 200 && $codigo < 400;
    return ['ok' => $ok, 'codigo' => $codigo, 'texto' => implode("\n", $lineas)];
}

/**
 * @param resource $fp
 * @return array{ok: bool, codigo: int, texto: string, error?: string}
 */
function smtpComando($fp, string $comando, int $min, int $max, bool $secreto): array
{
    $escrito = fwrite($fp, $comando . "\r\n");
    if ($escrito === false) {
        return ['ok' => false, 'codigo' => 0, 'texto' => '', 'error' => 'No se pudo escribir en el socket SMTP'];
    }
    $r = smtpLeerRespuesta($fp);
    $codigo = (int) ($r['codigo'] ?? 0);
    if ($codigo < $min || $codigo > $max) {
        $r['ok'] = false;
        if (!isset($r['error'])) {
            $r['error'] = 'Respuesta SMTP ' . $codigo;
        }
        // Nunca se registra el comando si lleva credenciales.
        registrarLog('error', 'SMTP rechazó un comando', [
            'comando' => $secreto ? '[redactado]' : smtpComandoParaLog($comando),
            'codigo'  => $codigo,
        ]);
        return $r;
    }
    $r['ok'] = true;
    return $r;
}

function smtpComandoParaLog(string $comando): string
{
    if (stripos($comando, 'AUTH PLAIN') === 0) {
        return 'AUTH PLAIN ***';
    }
    if (stripos($comando, 'AUTH LOGIN') === 0 && strlen($comando) > 11) {
        return 'AUTH LOGIN ***';
    }
    return $comando;
}

function smtpNombreEhlo(string $fromEmail): string
{
    $pos = strrpos($fromEmail, '@');
    if ($pos !== false) {
        $dom = substr($fromEmail, $pos + 1);
        if ($dom !== '' && preg_match('/^[A-Za-z0-9.-]+$/', $dom)) {
            return $dom;
        }
    }
    return 'localhost';
}

/**
 * Codifica una frase (Subject, nombre del From) como =?UTF-8?B?...?=
 */
function codificarFraseMime(string $texto): string
{
    $texto = str_replace(["\r", "\n"], '', $texto);
    if ($texto === '') {
        return '';
    }
    if (preg_match('/^[\x20-\x7E]*$/', $texto) && strpos($texto, '=?') === false) {
        return $texto;
    }
    return '=?UTF-8?B?' . base64_encode($texto) . '?=';
}

function smtpCabeceraFrom(string $email, string $nombre): string
{
    if ($nombre === '') {
        return $email;
    }
    return codificarFraseMime($nombre) . ' <' . $email . '>';
}

/**
 * Prepara el cuerpo DATA: CRLF y dot-stuffing (líneas que empiezan por .).
 */
function smtpPrepararDatos(string $mensaje): string
{
    $mensaje = preg_replace("/\r\n|\n|\r/", "\r\n", $mensaje);
    $mensaje = is_string($mensaje) ? $mensaje : '';
    $lineas = explode("\r\n", $mensaje);
    foreach ($lineas as $i => $linea) {
        if (isset($linea[0]) && $linea[0] === '.') {
            $lineas[$i] = '.' . $linea;
        }
    }
    return implode("\r\n", $lineas);
}

function construirMensajeMime(
    string $fromEmail,
    string $nombre,
    string $para,
    string $asunto,
    string $texto,
    string $html
): string {
    $boundary = 'bnd_' . bin2hex(random_bytes(12));
    $dominio = smtpNombreEhlo($fromEmail);
    $messageId = '<snoopy.' . bin2hex(random_bytes(8)) . '.' . time() . '@' . $dominio . '>';
    $fecha = date('r');
    $from = smtpCabeceraFrom($fromEmail, $nombre);
    $subject = codificarFraseMime($asunto);

    if ($html === '') {
        $html = '<pre style="font-family:inherit;">' . htmlspecialchars($texto, ENT_QUOTES, 'UTF-8') . '</pre>';
    }

    $partes = [
        'From: ' . $from,
        'To: ' . $para,
        'Subject: ' . $subject,
        'Date: ' . $fecha,
        'Message-ID: ' . $messageId,
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        '',
        'This is a multi-part message in MIME format.',
        '',
        '--' . $boundary,
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        quoted_printable_encode($texto),
        '--' . $boundary,
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        quoted_printable_encode($html),
        '--' . $boundary . '--',
        '',
    ];
    return implode("\r\n", $partes);
}
