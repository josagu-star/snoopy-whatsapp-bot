<?php
/**
 * Endpoint del webhook de WhatsApp Cloud API.
 *
 * GET  — verificación cuando configuras la URL en el panel de Meta
 *        (hub.mode, hub.verify_token, hub.challenge).
 * POST — eventos: mensajes entrantes y estados de entrega.
 *
 * El PHP contesta las respuestas fijas del menú (saludo, 1/servicios,
 * 2/perfil, 3/asesor y cualquier otro texto). Solo reenvía a Snoopy el
 * texto libre si SNOOPY_REENVIAR_TEXTO_LIBRE=1 y hay SNOOPY_WEBHOOK_URL
 * (por defecto está desactivado: el menú cubre el texto libre).
 * En modo humano el bot no contesta ni reenvía; el cliente vuelve con
 * menu/bot o tras ASESOR_HORAS_RETORNO horas sin actividad.
 *
 * En PHP, los puntos de los query params se convierten a guiones bajos
 * (hub.mode → $_GET['hub_mode']). Se leen ambas formas por compatibilidad.
 *
 * Responde 200 lo antes posible: si Meta no recibe 200 a tiempo, reintenta
 * el mismo evento y el usuario vería respuestas duplicadas.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/respuestas.php';
require_once __DIR__ . '/conversaciones.php';
require_once __DIR__ . '/perfil.php';

// Solo atiende la petición HTTP cuando este archivo se ejecuta como entrada
// (php -S, Apache, etc.). Un require desde otro script no dispara el despacho.
$esEntrada = PHP_SAPI === 'cli-server'
    || (isset($_SERVER['REQUEST_METHOD']) && PHP_SAPI !== 'cli');
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME'])) {
    $esEntrada = realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__);
}

if ($esEntrada) {
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($metodo === 'GET') {
        verificarWebhook();
        exit;
    }

    if ($metodo === 'POST') {
        recibirEventoWebhook();
        exit;
    }

    http_response_code(405);
    header('Allow: GET, POST');
    echo 'Método no permitido';
    exit;
}

/**
 * Handshake de verificación de Meta.
 */
function verificarWebhook(): void
{
    $cfg = config();
    $modo = parametroHub('mode');
    $token = parametroHub('verify_token');
    $challenge = parametroHub('challenge');

    if ($modo === 'subscribe' && $token !== '' && hash_equals((string) $cfg['verify_token'], $token)) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo $challenge;
        registrarLog('info', 'Webhook verificado correctamente');
        return;
    }

    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Verificación fallida';
    registrarLog('warning', 'Intento de verificación de webhook rechazado');
}

/**
 * Lee un parámetro hub.* de la query string.
 */
function parametroHub(string $nombre): string
{
    $conPunto = 'hub.' . $nombre;
    $conGuion = 'hub_' . $nombre;

    if (isset($_GET[$conPunto])) {
        return (string) $_GET[$conPunto];
    }
    if (isset($_GET[$conGuion])) {
        return (string) $_GET[$conGuion];
    }

    return '';
}

/**
 * Procesa el POST de Meta: valida firma, extrae el mensaje, responde 200 y contesta.
 */
function recibirEventoWebhook(): void
{
    $cfg = config();
    $cuerpoCrudo = file_get_contents('php://input');
    if ($cuerpoCrudo === false) {
        $cuerpoCrudo = '';
    }

    // Validación opcional: si APP_SECRET está definido, se exige una firma válida.
    if ($cfg['app_secret'] !== '') {
        $firma = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
        if (!validarFirmaHub($cuerpoCrudo, $firma, $cfg['app_secret'])) {
            registrarLog('warning', 'Firma X-Hub-Signature-256 inválida o ausente');
            http_response_code(403);
            echo 'Firma inválida';
            return;
        }
    }

    $payload = json_decode($cuerpoCrudo, true);
    if (!is_array($payload)) {
        registrarLog('warning', 'Payload de webhook no es JSON válido');
        // 200 para que Meta no reintente un cuerpo ilegible una y otra vez.
        responderOkYCerrar();
        return;
    }

    $entrantes = extraerMensajesEntrantes($payload);

    // 200 inmediato: los estados de entrega y los mensajes se acusaron ya.
    responderOkYCerrar();

    // Chat del CRM (opcional): sent/delivered/read/failed actualizan wa_mensajes.
    if (crmHabilitado()) {
        crmActualizarEstadosEntrega(extraerEstadosEntrega($payload));
    }

    // Eventos solo de statuses no se reenvían ni se contestan.
    if ($entrantes === []) {
        return;
    }

    procesarYResponder($entrantes, $cuerpoCrudo);
}

/**
 * Clasifica cada mensaje: el PHP responde el menú fijo; el texto libre
 * se reenvía a Snoopy (una sola vez por evento) si está habilitado.
 * En modo humano no se contesta ni se reenvía (salvo volver con menu/bot).
 *
 * @param list<array{id: string, from: string, tipo: string, texto: string, phone_number_id: string, nombre: string}> $entrantes
 * @return array{respondidos: int, reenviado: bool, silenciados: int, avisos: int}
 */
function procesarYResponder(array $entrantes, string $cuerpoCrudo): array
{
    $reenviarASnoopy = false;
    $respondidos = 0;
    $silenciados = 0;
    $avisos = 0;

    foreach ($entrantes as $msg) {
        if (mensajeYaProcesado($msg['id'])) {
            registrarLog('info', 'Mensaje duplicado ignorado', ['id' => $msg['id']]);
            continue;
        }

        $phoneId = $msg['phone_number_id'] ?? '';
        $phoneArg = $phoneId !== '' ? $phoneId : null;
        $nombre = $msg['nombre'] ?? '';
        if (($msg['id'] ?? '') !== '' && $phoneId !== '') {
            marcarComoLeido($msg['id'], $phoneId);
        }

        registrarActividadCliente($msg['from'], $phoneArg, $nombre);

        $enHumano = conversacionEnModoHumano($msg['from']);
        // Si el CRM tiene la conversación abierta pero la sesión local ya no
        // está en modo humano (desfase tras un fallo de BD), se reactivan
        // para guardar el mensaje y que Snoopy no conteste al mismo tiempo.
        if (!$enHumano && function_exists('crmClienteTieneConversacionAbierta')
            && crmClienteTieneConversacionAbierta($msg['from'])) {
            activarModoHumano($msg['from'], $nombre, $phoneArg);
            $enHumano = true;
            registrarLog('info', 'CRM: modo humano reactivado porque hay una conversación abierta', [
                'from' => $msg['from'],
                'id'   => $msg['id'],
            ]);
        }

        if ($enHumano) {
            // Chat del CRM (opcional): el mensaje del cliente queda en wa_mensajes.
            crmGuardarEntranteHumano($msg['from'], $nombre, $msg['texto'], $msg['tipo'], $msg['id']);
            if (pideVolverAlBot($msg['texto'])) {
                cerrarModoHumano($msg['from'], 'cliente');
                $intencion = INTENCION_MENU;
            } else {
                tocarActividadHumano($msg['from']);
                $silenciados++;
                registrarLog('info', 'Mensaje en modo humano: el bot no contesta ni reenvía', [
                    'from' => $msg['from'],
                    'id'   => $msg['id'],
                ]);
                continue;
            }
        } else {
            $intencion = clasificarIntencion($msg['texto'], $msg['tipo']);

            // Opción 2 con verificación (cédula + código). Solo si PERFIL_API_URL_BUSCAR está definida.
            $perfil = manejarMensajePerfil($msg['from'], $msg['texto'], $intencion, $phoneArg);
            if ($perfil['manejado']) {
                crmHistorialPerfilOmitido($msg['from'], $msg['texto'], $intencion === INTENCION_PERFIL, $msg['id']);
                foreach ($perfil['respuestas'] as $textoPerfil) {
                    $resultado = enviarTexto($msg['from'], $textoPerfil, false, $msg['id'], $phoneArg);
                    if ($resultado['ok']) {
                        $respondidos++;
                        registrarActividadBot($msg['from'], $phoneArg);
                    } else {
                        registrarLog('error', 'No se pudo responder al usuario (perfil)', [
                            'from'  => $msg['from'],
                            'http'  => $resultado['http'],
                        ]);
                    }
                }
                continue;
            }
            // Chat del CRM (opcional): historial corto en modo bot.
            crmHistorialBot($msg['from'], 'entrante', $msg['texto'], $msg['id'], $msg['tipo']);
        }

        if ($intencion === INTENCION_ASESOR) {
            $respuesta = textoRespuestaFija(INTENCION_ASESOR, $msg['from']);
            $resultado = enviarTexto($msg['from'], $respuesta, false, $msg['id'], $phoneArg);
            if ($resultado['ok']) {
                $respondidos++;
                registrarActividadBot($msg['from'], $phoneArg);
                crmHistorialBot($msg['from'], 'saliente', $respuesta, crmWamidDeEnvio($resultado));
            } else {
                registrarLog('error', 'No se pudo responder al usuario (asesor)', [
                    'from'  => $msg['from'],
                    'http'  => $resultado['http'],
                    'error' => $resultado['error'] ?? (is_string($resultado['body']) ? $resultado['body'] : 'error'),
                ]);
            }
            activarModoHumano($msg['from'], $nombre, $phoneArg);
            // Chat del CRM (opcional): conversación pendiente + historial reciente.
            $idCrm = crmAbrirConversacionPendiente($msg['from'], $nombre);
            // Con CRM_AVISO_WHATSAPP_ASESOR=0 y el CRM funcionando, el aviso por WhatsApp se omite.
            $omitirAviso = $idCrm !== null && envValor('CRM_AVISO_WHATSAPP_ASESOR', '1') === '0';
            if (!$omitirAviso) {
                $avisos += count(avisarAsesores($msg['from'], $nombre, $msg['texto'], $phoneArg));
            }
            continue;
        }

        if ($intencion === INTENCION_LIBRE) {
            if (debeReenviarTextoLibre()) {
                $reenviarASnoopy = true;
                registrarLog('info', 'Texto libre se reenvía a Snoopy', [
                    'from' => $msg['from'],
                    'id'   => $msg['id'],
                ]);
                continue;
            }
            $intencion = INTENCION_MENU;
        }

        $respuesta = textoRespuestaFija($intencion, $msg['from']);
        if ($respuesta === null || $respuesta === '') {
            $respuesta = textoMenu();
        }

        $resultado = enviarTexto($msg['from'], $respuesta, false, $msg['id'], $phoneArg);
        if (!$resultado['ok']) {
            registrarLog('error', 'No se pudo responder al usuario', [
                'from'  => $msg['from'],
                'http'  => $resultado['http'],
                'error' => $resultado['error'] ?? (is_string($resultado['body']) ? $resultado['body'] : 'error'),
            ]);
            continue;
        }
        registrarActividadBot($msg['from'], $phoneArg);
        crmHistorialBot($msg['from'], 'saliente', $respuesta, crmWamidDeEnvio($resultado));
        $respondidos++;
    }

    if ($reenviarASnoopy) {
        reenviarEventoASnoopy($cuerpoCrudo);
    }

    return [
        'respondidos'  => $respondidos,
        'reenviado'    => $reenviarASnoopy,
        'silenciados'  => $silenciados,
        'avisos'       => $avisos,
    ];
}

/**
 * Reenvía el cuerpo crudo del webhook a Snoopy (solo texto libre).
 * Cabecera: Authorization: Bearer SNOOPY_WEBHOOK_SECRET.
 */
function reenviarEventoASnoopy(string $cuerpoCrudo): void
{
    $url = envValor('SNOOPY_WEBHOOK_URL');
    if ($url === '') {
        return;
    }

    if (isset($GLOBALS['snoopy_reenviar_http']) && is_callable($GLOBALS['snoopy_reenviar_http'])) {
        call_user_func($GLOBALS['snoopy_reenviar_http'], $cuerpoCrudo, $url);
        registrarLog('info', 'Evento de texto libre reenviado a Snoopy (simulación)');
        return;
    }

    if (envValor('WHATSAPP_SIMULAR') === '1') {
        registrarLog('info', 'Simulación: no se reenvía a Snoopy por red');
        return;
    }

    $secret = envValor('SNOOPY_WEBHOOK_SECRET');
    $headers = ['Content-Type: application/json'];
    if ($secret !== '') {
        $headers[] = 'Authorization: Bearer ' . $secret;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => $cuerpoCrudo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);

    $respuesta = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = curl_error($ch);
    curl_close($ch);

    if ($respuesta === false || $http < 200 || $http >= 300) {
        registrarLog('error', 'No se pudo reenviar el evento a Snoopy', [
            'http'  => $http,
            'error' => $errorCurl !== '' ? $errorCurl : 'HTTP no exitoso',
        ]);
        return;
    }

    registrarLog('info', 'Evento de texto libre reenviado a Snoopy', ['http' => $http]);
}

/**
 * Recorre el payload oficial:
 *   object: whatsapp_business_account
 *   entry[].changes[].field == "messages"
 *   entry[].changes[].value.messages[]  → mensaje entrante
 *   entry[].changes[].value.statuses[]  → sent / delivered / read (se ignoran)
 *   entry[].changes[].value.metadata.phone_number_id → número que debe responder
 *
 * El remitente está en messages[].from (número) o, si el usuario usa nombre de
 * usuario, puede faltar el teléfono y aparecer from_user_id (BSUID).
 *
 * @return list<array{id: string, from: string, tipo: string, texto: string, phone_number_id: string, nombre: string}>
 */
function extraerMensajesEntrantes(array $payload): array
{
    $resultados = [];

    foreach ($payload['entry'] ?? [] as $entrada) {
        foreach ($entrada['changes'] ?? [] as $cambio) {
            if (($cambio['field'] ?? '') !== 'messages') {
                continue;
            }

            $valor = $cambio['value'] ?? [];

            // Webhooks de estado de salida, no son mensajes del usuario.
            if (!empty($valor['statuses']) && empty($valor['messages'])) {
                continue;
            }

            $phoneNumberId = '';
            if (isset($valor['metadata']['phone_number_id'])) {
                $phoneNumberId = (string) $valor['metadata']['phone_number_id'];
            }

            $nombres = [];
            foreach ($valor['contacts'] ?? [] as $contacto) {
                if (!is_array($contacto)) {
                    continue;
                }
                $nom = (string) ($contacto['profile']['name'] ?? '');
                if ($nom === '') {
                    continue;
                }
                $wa = (string) ($contacto['wa_id'] ?? '');
                $userId = (string) ($contacto['user_id'] ?? '');
                if ($wa !== '') {
                    $nombres[$wa] = $nom;
                }
                if ($userId !== '') {
                    $nombres[$userId] = $nom;
                }
            }

            foreach ($valor['messages'] ?? [] as $mensaje) {
                if (!is_array($mensaje)) {
                    continue;
                }

                $from = trim((string) ($mensaje['from'] ?? ''));
                if ($from === '') {
                    $from = trim((string) ($mensaje['from_user_id'] ?? ''));
                }
                $id = $mensaje['id'] ?? '';
                $tipo = $mensaje['type'] ?? '';

                if ($from === '' || $id === '') {
                    continue;
                }

                $resultados[] = [
                    'id'              => $id,
                    'from'            => $from,
                    'tipo'            => (string) $tipo,
                    'texto'           => extraerTextoMensaje($mensaje),
                    'phone_number_id' => $phoneNumberId,
                    'nombre'          => $nombres[$from] ?? '',
                ];
            }
        }
    }

    return $resultados;
}

/**
 * Estados de entrega de los mensajes que enviamos (entry[].changes[].value.statuses[]).
 *
 * @return list<array{id: string, status: string, error: string}>
 */
function extraerEstadosEntrega(array $payload): array
{
    $estados = [];
    foreach ($payload['entry'] ?? [] as $entrada) {
        foreach ($entrada['changes'] ?? [] as $cambio) {
            if (($cambio['field'] ?? '') !== 'messages') {
                continue;
            }
            foreach ($cambio['value']['statuses'] ?? [] as $st) {
                if (!is_array($st) || empty($st['id']) || empty($st['status'])) {
                    continue;
                }
                $error = '';
                if (isset($st['errors'][0]) && is_array($st['errors'][0])) {
                    $e = $st['errors'][0];
                    $error = trim(($e['code'] ?? '') . ' ' . ($e['title'] ?? $e['message'] ?? ''));
                }
                $estados[] = ['id' => (string) $st['id'], 'status' => (string) $st['status'], 'error' => $error];
            }
        }
    }
    return $estados;
}

/**
 * Obtiene el texto utilizable según el tipo: text, button o interactive.
 */
function extraerTextoMensaje(array $mensaje): string
{
    $tipo = $mensaje['type'] ?? '';

    if ($tipo === 'text') {
        return trim((string) ($mensaje['text']['body'] ?? ''));
    }

    if ($tipo === 'button') {
        $texto = $mensaje['button']['text'] ?? $mensaje['button']['payload'] ?? '';
        return trim((string) $texto);
    }

    if ($tipo === 'interactive') {
        $interactivo = $mensaje['interactive'] ?? [];
        $tipoInt = $interactivo['type'] ?? '';
        if ($tipoInt === 'button_reply') {
            return trim((string) ($interactivo['button_reply']['title'] ?? $interactivo['button_reply']['id'] ?? ''));
        }
        if ($tipoInt === 'list_reply') {
            return trim((string) ($interactivo['list_reply']['title'] ?? $interactivo['list_reply']['id'] ?? ''));
        }
    }

    return '';
}

/**
 * Responde HTTP 200 y, si el SAPI lo permite, cierra la conexión antes de
 * seguir trabajando (enviar la respuesta a WhatsApp).
 */
function responderOkYCerrar(): void
{
    ignore_user_abort(true);
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: 2');
    echo 'OK';

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return;
    }

    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

/**
 * Evita procesar dos veces el mismo wamid si Meta reintenta el webhook.
 */
function mensajeYaProcesado(string $id): bool
{
    if (envValor('WHATSAPP_SIMULAR') === '1' || envValor('SALTAR_DEDUPLICADO') === '1') {
        return false;
    }

    $archivo = __DIR__ . '/logs/procesados.txt';
    $ids = [];

    if (is_readable($archivo)) {
        $ids = file($archivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    if (in_array($id, $ids, true)) {
        return true;
    }

    $ids[] = $id;
    // Conserva solo los últimos 300 para que el archivo no crezca sin límite.
    if (count($ids) > 300) {
        $ids = array_slice($ids, -300);
    }

    @file_put_contents($archivo, implode("\n", $ids) . "\n", LOCK_EX);
    permisosCompartidos($archivo);

    return false;
}
