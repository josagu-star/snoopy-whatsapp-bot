<?php
/**
 * Servidor SMTP falso para pruebas locales (solo php probar-menu.php).
 * No lo subas como endpoint público; no envía correo real.
 *
 * Uso:
 *   php smtp-falso.php --puerto=0 --usuario=key --clave=secret --auth=login
 *
 * Escribe en stdout una línea "READY host puerto" y atiende conexiones
 * hasta que reciba QUIT o se agote el tiempo (por defecto 20 s).
 * El mensaje DATA capturado se escribe en --captura (JSON).
 *
 * Compatible con PHP 7.4+.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Solo CLI';
    exit(1);
}

$opciones = [
    'puerto'   => '0',
    'host'     => '127.0.0.1',
    'usuario'  => 'usuario-prueba',
    'clave'    => 'clave-prueba',
    'auth'     => 'ambos', // login | plain | ambos | ninguno
    'captura'  => '',
    'timeout'  => '20',
    'ssl'      => '0',
    'cert'     => '',
    'key'      => '',
    'fallar'   => '0',
];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) {
        $opciones[$m[1]] = $m[2];
    }
}

$host = $opciones['host'];
$puerto = (int) $opciones['puerto'];
$timeout = (int) $opciones['timeout'];
if ($timeout <= 0) {
    $timeout = 20;
}

$contexto = stream_context_create();
$transporte = 'tcp://';
if ($opciones['ssl'] === '1' && $opciones['cert'] !== '' && $opciones['key'] !== '') {
    $transporte = 'ssl://';
    $contexto = stream_context_create([
        'ssl' => [
            'local_cert'        => $opciones['cert'],
            'local_pk'          => $opciones['key'],
            'allow_self_signed' => true,
            'verify_peer'       => false,
        ],
    ]);
}

$errno = 0;
$errstr = '';
$server = @stream_socket_server($transporte . $host . ':' . $puerto, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $contexto);
if ($server === false) {
    fwrite(STDERR, "ERROR no se pudo abrir el socket: {$errstr}\n");
    exit(1);
}
$nombre = stream_socket_get_name($server, false);
if (!is_string($nombre) || strpos($nombre, ':') === false) {
    fwrite(STDERR, "ERROR no se pudo leer el puerto\n");
    exit(1);
}
$partes = explode(':', $nombre);
$puertoReal = (int) end($partes);
echo "READY {$host} {$puertoReal}\n";
flush();

$fin = time() + $timeout;
stream_set_timeout($server, max(1, $timeout));
$capturados = [];

while (time() < $fin) {
    $restante = $fin - time();
    if ($restante <= 0) {
        break;
    }
    stream_set_timeout($server, $restante);
    $cliente = @stream_socket_accept($server, $restante);
    if (!is_resource($cliente)) {
        continue;
    }
    stream_set_timeout($cliente, max(2, $restante));
    $msg = atenderClienteSmtpFalso($cliente, $opciones);
    fclose($cliente);
    if (is_array($msg)) {
        $capturados[] = $msg;
        if ($opciones['captura'] !== '') {
            file_put_contents($opciones['captura'], json_encode($capturados, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    }
}

fclose($server);
exit(0);

/**
 * @param resource $fp
 * @param array<string, string> $opciones
 * @return array<string, mixed>|null
 */
function atenderClienteSmtpFalso($fp, array $opciones): ?array
{
    fwrite($fp, "220 smtp-falso.local ESMTP listo\r\n");
    $autenticado = $opciones['auth'] === 'ninguno';
    $modoAuth = '';
    $mailFrom = '';
    $rcpt = [];
    $data = '';
    $enData = false;
    $lineasData = [];
    $mecanismos = 'PLAIN LOGIN';
    if ($opciones['auth'] === 'login') {
        $mecanismos = 'LOGIN';
    } elseif ($opciones['auth'] === 'plain') {
        $mecanismos = 'PLAIN';
    }

    while (true) {
        $linea = fgets($fp, 16384);
        if ($linea === false) {
            return $data !== '' ? compactMensajeSmtpFalso($mailFrom, $rcpt, $data) : null;
        }
        $linea = rtrim($linea, "\r\n");

        if ($enData) {
            if ($linea === '.') {
                $enData = false;
                $data = implode("\r\n", $lineasData);
                if ($opciones['fallar'] === '1') {
                    fwrite($fp, "554 5.7.1 rechazado por prueba\r\n");
                } else {
                    fwrite($fp, "250 2.0.0 OK: queued as falso-001\r\n");
                }
                continue;
            }
            if (strlen($linea) >= 2 && $linea[0] === '.' && $linea[1] === '.') {
                $linea = substr($linea, 1);
            }
            $lineasData[] = $linea;
            continue;
        }

        $cmd = strtoupper(strtok($linea, ' ') ?: '');
        $resto = trim((string) substr($linea, strlen($cmd)));

        if ($cmd === 'EHLO' || $cmd === 'HELO') {
            fwrite($fp, "250-smtp-falso.local hola\r\n");
            fwrite($fp, "250-PIPELINING\r\n");
            fwrite($fp, "250-8BITMIME\r\n");
            if ($opciones['auth'] !== 'ninguno') {
                fwrite($fp, "250-AUTH {$mecanismos}\r\n");
            }
            fwrite($fp, "250 SMTPUTF8\r\n");
            continue;
        }
        if ($cmd === 'NOOP') {
            fwrite($fp, "250 OK\r\n");
            continue;
        }
        if ($cmd === 'RSET') {
            $mailFrom = '';
            $rcpt = [];
            $data = '';
            fwrite($fp, "250 OK\r\n");
            continue;
        }
        if ($cmd === 'QUIT') {
            fwrite($fp, "221 Bye\r\n");
            return $data !== '' ? compactMensajeSmtpFalso($mailFrom, $rcpt, $data) : null;
        }
        if ($cmd === 'AUTH') {
            $tipo = strtoupper(strtok($resto, ' ') ?: '');
            $extra = trim((string) substr($resto, strlen($tipo)));
            if ($tipo === 'LOGIN' && in_array($opciones['auth'], ['login', 'ambos'], true)) {
                fwrite($fp, "334 " . base64_encode('Username:') . "\r\n");
                $u = fgets($fp, 4096);
                if ($u === false) {
                    return null;
                }
                fwrite($fp, "334 " . base64_encode('Password:') . "\r\n");
                $p = fgets($fp, 4096);
                if ($p === false) {
                    return null;
                }
                $usuario = base64_decode(trim($u));
                $clave = base64_decode(trim($p));
                if (hash_equals($opciones['usuario'], (string) $usuario) && hash_equals($opciones['clave'], (string) $clave)) {
                    $autenticado = true;
                    $modoAuth = 'LOGIN';
                    fwrite($fp, "235 2.7.0 Authentication successful\r\n");
                } else {
                    fwrite($fp, "535 5.7.8 Authentication failed\r\n");
                }
                continue;
            }
            if ($tipo === 'PLAIN' && in_array($opciones['auth'], ['plain', 'ambos'], true)) {
                if ($extra === '') {
                    fwrite($fp, "334 \r\n");
                    $extra = fgets($fp, 4096);
                    if ($extra === false) {
                        return null;
                    }
                    $extra = trim($extra);
                }
                $dec = base64_decode($extra);
                $partes = is_string($dec) ? explode("\0", $dec) : [];
                $usuario = $partes[1] ?? ($partes[0] ?? '');
                $clave = $partes[2] ?? ($partes[1] ?? '');
                if (count($partes) >= 3) {
                    $usuario = $partes[1];
                    $clave = $partes[2];
                }
                if (hash_equals($opciones['usuario'], (string) $usuario) && hash_equals($opciones['clave'], (string) $clave)) {
                    $autenticado = true;
                    $modoAuth = 'PLAIN';
                    fwrite($fp, "235 2.7.0 Authentication successful\r\n");
                } else {
                    fwrite($fp, "535 5.7.8 Authentication failed\r\n");
                }
                continue;
            }
            fwrite($fp, "504 5.5.4 Unrecognized authentication type\r\n");
            continue;
        }
        if ($cmd === 'MAIL') {
            if (!$autenticado && $opciones['auth'] !== 'ninguno') {
                fwrite($fp, "530 5.7.0 Authentication required\r\n");
                continue;
            }
            if (preg_match('/<([^>]+)>/', $resto, $m)) {
                $mailFrom = $m[1];
            }
            fwrite($fp, "250 2.1.0 OK\r\n");
            continue;
        }
        if ($cmd === 'RCPT') {
            if (preg_match('/<([^>]+)>/', $resto, $m)) {
                $rcpt[] = $m[1];
            }
            fwrite($fp, "250 2.1.5 OK\r\n");
            continue;
        }
        if ($cmd === 'DATA') {
            fwrite($fp, "354 End data with <CR><LF>.<CR><LF>\r\n");
            $enData = true;
            $lineasData = [];
            continue;
        }
        fwrite($fp, "502 5.5.2 Command not implemented\r\n");
    }
}

/**
 * @param list<string> $rcpt
 * @return array<string, mixed>
 */
function compactMensajeSmtpFalso(string $mailFrom, array $rcpt, string $data): array
{
    return [
        'from' => $mailFrom,
        'to'   => $rcpt,
        'data' => $data,
    ];
}
