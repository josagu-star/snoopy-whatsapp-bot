<?php
/**
 * Envío de SMS (código de verificación de la opción 2).
 *
 * Interfaz ProveedorSms con tres implementaciones, elegidas con SMS_PROVEEDOR:
 *   twilio  — API de Twilio (SMS_TWILIO_ACCOUNT_SID, SMS_TWILIO_AUTH_TOKEN, SMS_TWILIO_FROM).
 *   http    — proveedor HTTP genérico (Hablame, LabsMobile, Onurix, etc.) con URL,
 *             plantilla de cuerpo y autenticación configurables.
 *   log     — proveedor falso: no envía nada, guarda los SMS en memoria para pruebas.
 *
 * El texto del SMS y el código nunca se escriben en logs/whatsapp.log.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';

interface ProveedorSms
{
    /**
     * @return array{ok: bool, http: int, error?: string, proveedor: string}
     */
    public function enviar(string $telefono, string $mensaje): array;

    public function nombre(): string;
}

/**
 * Proveedor falso para pruebas. Guarda los SMS en $GLOBALS['sms_enviados_prueba'].
 */
class ProveedorSmsLog implements ProveedorSms
{
    public function enviar(string $telefono, string $mensaje): array
    {
        if (!isset($GLOBALS['sms_enviados_prueba']) || !is_array($GLOBALS['sms_enviados_prueba'])) {
            $GLOBALS['sms_enviados_prueba'] = [];
        }
        $forzarFallo = !empty($GLOBALS['sms_forzar_fallo_prueba']);
        $GLOBALS['sms_enviados_prueba'][] = [
            'telefono'   => $telefono,
            'mensaje'    => $mensaje,
            'proveedor'  => 'log',
            'simulado'   => true,
            'fallido'    => $forzarFallo,
        ];
        registrarLog('info', 'SMS simulado (SMS_PROVEEDOR=log): no se envió por red', [
            'telefono' => enmascararTelefonoSms($telefono),
        ]);
        if ($forzarFallo) {
            return ['ok' => false, 'http' => 0, 'error' => 'Fallo simulado', 'proveedor' => 'log'];
        }
        return ['ok' => true, 'http' => 200, 'proveedor' => 'log'];
    }

    public function nombre(): string
    {
        return 'log';
    }
}

class ProveedorSmsTwilio implements ProveedorSms
{
    public function enviar(string $telefono, string $mensaje): array
    {
        $sid = envValor('SMS_TWILIO_ACCOUNT_SID');
        $token = envValor('SMS_TWILIO_AUTH_TOKEN');
        $from = envValor('SMS_TWILIO_FROM');
        if ($sid === '' || $token === '' || empiezaCon($sid, 'REEMPLAZA_')) {
            registrarLog('error', 'Faltan SMS_TWILIO_ACCOUNT_SID o SMS_TWILIO_AUTH_TOKEN en .env');
            return ['ok' => false, 'http' => 0, 'error' => 'Twilio sin configurar', 'proveedor' => 'twilio'];
        }

        $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';
        $campos = [
            'To'   => '+' . ltrim($telefono, '+'),
            'Body' => $mensaje,
        ];
        $servicio = envValor('SMS_TWILIO_MESSAGING_SERVICE_SID');
        if ($servicio !== '') {
            $campos['MessagingServiceSid'] = $servicio;
        } else {
            $campos['From'] = $from;
        }

        $r = solicitudHttpExterna('POST', $url, [
            'Authorization: Basic ' . base64_encode($sid . ':' . $token),
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query($campos), timeoutSms());

        $ok = $r['http'] >= 200 && $r['http'] < 300;
        if (!$ok) {
            registrarLog('error', 'Twilio rechazó el SMS', [
                'http'     => $r['http'],
                'telefono' => enmascararTelefonoSms($telefono),
                'error'    => $r['error'] ?? null,
            ]);
        }
        return ['ok' => $ok, 'http' => $r['http'], 'proveedor' => 'twilio'];
    }

    public function nombre(): string
    {
        return 'twilio';
    }
}

/**
 * Proveedor HTTP genérico. Plantillas con {telefono}, {telefono_mas},
 * {mensaje}, {mensaje_url} y {mensaje_json}.
 *
 * SMS_HTTP_TIPO_CUERPO: form | json | texto (por defecto form).
 * Si SMS_HTTP_URL contiene {telefono} o {mensaje}, se reemplazan ahí también.
 */
class ProveedorSmsHttpGenerico implements ProveedorSms
{
    public function enviar(string $telefono, string $mensaje): array
    {
        $url = envValor('SMS_HTTP_URL');
        if ($url === '') {
            registrarLog('error', 'Falta SMS_HTTP_URL en .env');
            return ['ok' => false, 'http' => 0, 'error' => 'Proveedor HTTP sin URL', 'proveedor' => 'http'];
        }
        $metodo = strtoupper(envValor('SMS_HTTP_METODO', 'POST'));
        $tipo = strtolower(envValor('SMS_HTTP_TIPO_CUERPO', 'form'));

        $url = reemplazarMarcadoresSms($url, $telefono, $mensaje, 'url');
        $headers = cabecerasAuthSms();

        $plantilla = envValor('SMS_HTTP_CUERPO');
        $cuerpo = null;
        if ($metodo !== 'GET' && $plantilla !== '') {
            if ($tipo === 'json') {
                $cuerpo = reemplazarMarcadoresSms($plantilla, $telefono, $mensaje, 'json');
                $headers[] = 'Content-Type: application/json';
            } elseif ($tipo === 'texto') {
                $cuerpo = reemplazarMarcadoresSms($plantilla, $telefono, $mensaje, 'plano');
                $headers[] = 'Content-Type: text/plain; charset=utf-8';
            } else {
                $cuerpo = reemplazarMarcadoresSms($plantilla, $telefono, $mensaje, 'form');
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            }
        }

        foreach (cabecerasExtraSms(envValor('SMS_HTTP_HEADERS_EXTRA')) as $h) {
            $headers[] = reemplazarMarcadoresSms($h, $telefono, $mensaje, 'plano');
        }

        $r = solicitudHttpExterna($metodo, $url, $headers, $cuerpo, timeoutSms());
        $ok = $r['http'] >= 200 && $r['http'] < 300;

        $esperado = envValor('SMS_HTTP_RESPUESTA_OK_CONTIENE');
        if ($ok && $esperado !== '' && strpos((string) $r['body'], $esperado) === false) {
            $ok = false;
        }

        if (!$ok) {
            registrarLog('error', 'El proveedor SMS HTTP no aceptó el envío', [
                'http'     => $r['http'],
                'telefono' => enmascararTelefonoSms($telefono),
                'error'    => $r['error'] ?? null,
            ]);
        }
        return ['ok' => $ok, 'http' => $r['http'], 'proveedor' => 'http'];
    }

    public function nombre(): string
    {
        return 'http';
    }
}

function crearProveedorSms(): ProveedorSms
{
    $tipo = strtolower(trim(envValor('SMS_PROVEEDOR', 'log')));
    if ($tipo === 'twilio') {
        return new ProveedorSmsTwilio();
    }
    if ($tipo === 'http' || $tipo === 'generico') {
        return new ProveedorSmsHttpGenerico();
    }
    return new ProveedorSmsLog();
}

function timeoutSms(): int
{
    $n = (int) envValor('SMS_TIMEOUT', '15');
    return $n > 0 ? $n : 15;
}

function enmascararTelefonoSms(string $telefono): string
{
    $d = preg_replace('/\D/', '', $telefono);
    $d = is_string($d) ? $d : '';
    if ($d === '') {
        return '***';
    }
    return '***' . substr($d, -4);
}

/**
 * Lista de cabeceras separadas por | en el .env: "X-A: 1|X-B: 2".
 *
 * @return list<string>
 */
function cabecerasExtraSms(string $raw): array
{
    if (trim($raw) === '') {
        return [];
    }
    $out = [];
    foreach (explode('|', $raw) as $h) {
        $h = trim($h);
        if ($h !== '') {
            $out[] = $h;
        }
    }
    return $out;
}

/**
 * Autenticación del proveedor HTTP genérico (SMS_HTTP_AUTH_TIPO):
 *   bearer — Authorization: Bearer <token>
 *   header — <SMS_HTTP_AUTH_HEADER>: <token>   (ej. apiKey, token)
 *   basic  — Authorization: Basic base64(usuario:token)
 *   none   — sin cabecera (las credenciales van en la URL o el cuerpo)
 *
 * @return list<string>
 */
function cabecerasAuthSms(): array
{
    return cabecerasAuthGenericas(
        strtolower(envValor('SMS_HTTP_AUTH_TIPO', 'none')),
        envValor('SMS_HTTP_TOKEN'),
        envValor('SMS_HTTP_AUTH_HEADER'),
        envValor('SMS_HTTP_USUARIO')
    );
}

/**
 * @return list<string>
 */
function cabecerasAuthGenericas(string $tipo, string $token, string $nombreHeader, string $usuario): array
{
    if ($token === '' || $tipo === '' || $tipo === 'none') {
        return [];
    }
    if ($tipo === 'bearer') {
        return ['Authorization: Bearer ' . $token];
    }
    if ($tipo === 'header') {
        $nombre = $nombreHeader !== '' ? $nombreHeader : 'Authorization';
        return [$nombre . ': ' . $token];
    }
    if ($tipo === 'basic') {
        return ['Authorization: Basic ' . base64_encode($usuario . ':' . $token)];
    }
    return [];
}

/**
 * Reemplaza marcadores según el contexto: url | json | form | plano.
 */
function reemplazarMarcadoresSms(string $plantilla, string $telefono, string $mensaje, string $contexto): string
{
    $tel = ltrim($telefono, '+');
    switch ($contexto) {
        case 'url':
        case 'form':
            $valores = [
                '{telefono}'      => rawurlencode($tel),
                '{telefono_mas}'  => rawurlencode('+' . $tel),
                '{mensaje}'       => rawurlencode($mensaje),
                '{mensaje_url}'   => rawurlencode($mensaje),
                '{mensaje_json}'  => rawurlencode($mensaje),
            ];
            break;
        case 'json':
            $jsonMsg = json_encode($mensaje, JSON_UNESCAPED_UNICODE);
            $jsonMsg = $jsonMsg === false ? '""' : substr($jsonMsg, 1, -1);
            $valores = [
                '{telefono}'      => $tel,
                '{telefono_mas}'  => '+' . $tel,
                '{mensaje}'       => $jsonMsg,
                '{mensaje_url}'   => rawurlencode($mensaje),
                '{mensaje_json}'  => $jsonMsg,
            ];
            break;
        default:
            $valores = [
                '{telefono}'      => $tel,
                '{telefono_mas}'  => '+' . $tel,
                '{mensaje}'       => $mensaje,
                '{mensaje_url}'   => rawurlencode($mensaje),
                '{mensaje_json}'  => $mensaje,
            ];
    }
    return strtr($plantilla, $valores);
}

/**
 * Petición HTTP saliente genérica (cURL). En pruebas, si
 * $GLOBALS['http_externo_prueba'] es callable, se usa en su lugar:
 *   fn(string $metodo, string $url, array $headers, ?string $cuerpo): array{http:int, body:string, error?:string}
 *
 * @param list<string> $headers
 * @return array{http: int, body: string, error?: string}
 */
function solicitudHttpExterna(string $metodo, string $url, array $headers, ?string $cuerpo, int $timeout = 15): array
{
    if (isset($GLOBALS['http_externo_prueba']) && is_callable($GLOBALS['http_externo_prueba'])) {
        $r = call_user_func($GLOBALS['http_externo_prueba'], $metodo, $url, $headers, $cuerpo);
        return is_array($r) ? $r : ['http' => 0, 'body' => ''];
    }

    $ch = curl_init($url);
    $opciones = [
        CURLOPT_CUSTOMREQUEST  => strtoupper($metodo),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
    ];
    if ($cuerpo !== null && strtoupper($metodo) !== 'GET') {
        $opciones[CURLOPT_POSTFIELDS] = $cuerpo;
    }
    curl_setopt_array($ch, $opciones);
    $respuesta = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($respuesta === false) {
        return ['http' => $http, 'body' => '', 'error' => $error];
    }
    return ['http' => $http, 'body' => (string) $respuesta];
}
