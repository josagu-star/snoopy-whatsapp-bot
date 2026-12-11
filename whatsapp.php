<?php
/**
 * Cliente mínimo de la Cloud API de WhatsApp (Graph API).
 *
 * Endpoint de envío:
 *   POST https://graph.facebook.com/{version}/{phone-number-id}/messages
 *
 * Documentación de referencia:
 *   https://developers.facebook.com/docs/whatsapp/cloud-api/guides/send-messages
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';

/**
 * ¿El identificador es un Business-scoped user ID (BSUID)?
 * Formato de Meta: código ISO de país (2 letras), un punto y hasta 128
 * caracteres alfanuméricos, por ejemplo CO.1874439170360699.
 * También admite parent BSUID con un segmento extra (US.ENT.123...).
 */
function esIdentificadorBsuid(string $id): bool
{
    $id = trim($id);
    return (bool) preg_match('/^[A-Za-z]{2}\.[A-Za-z0-9.]{1,128}$/', $id);
}

/**
 * Normaliza un teléfono (solo dígitos) o un BSUID (país en mayúsculas).
 * Usar esta función para clave de conversación y destinatario de Graph.
 */
function normalizarIdentificador(string $id): string
{
    $id = trim($id);
    if (esIdentificadorBsuid($id)) {
        $partes = explode('.', $id, 2);
        return strtoupper($partes[0]) . '.' . $partes[1];
    }
    $solo = preg_replace('/[^0-9]/', '', $id);
    return is_string($solo) ? $solo : '';
}

/**
 * Añade `to` (teléfono) o `recipient` (BSUID) al payload.
 * Documentación de Meta: si solo se conoce el BSUID, se pone `recipient`
 * y se omite `to`. Si van los dos, `to` tiene prioridad.
 *
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function aplicarDestinatario(array $payload, string $destinatario): array
{
    $id = normalizarIdentificador($destinatario);
    if ($id === '') {
        $id = trim($destinatario);
    }
    if (esIdentificadorBsuid($id)) {
        $payload['recipient'] = $id;
        unset($payload['to']);
    } else {
        $payload['to'] = $id;
        unset($payload['recipient']);
    }
    return $payload;
}

/**
 * Envía un mensaje de texto a un usuario de WhatsApp.
 *
 * Solo se puede usar si hay una ventana de atención de 24 horas abierta
 * (el usuario te escribió primero). Fuera de esa ventana usa enviarPlantilla().
 *
 * El envío usa el phone_number_id del evento (metadata) cuando se indica;
 * si no, cae al PHONE_NUMBER_ID del .env.
 *
 * @param string      $to               Teléfono con código de país (ej. 573001234567) o BSUID (recipient).
 * @param string      $texto            Cuerpo del mensaje (máx. 4096 caracteres).
 * @param bool        $previsualizarUrl Si es true, WhatsApp intenta mostrar vista previa del primer enlace.
 * @param string|null $responderAId     wamid del mensaje al que se responde (opcional).
 * @param string|null $phoneNumberId    Phone number ID del que envía (metadata del webhook).
 * @return array{ok: bool, http: int, body: array|string, error?: string}
 */
function enviarTexto(string $to, string $texto, bool $previsualizarUrl = false, ?string $responderAId = null, ?string $phoneNumberId = null): array
{
    $payload = [
        'messaging_product' => 'whatsapp',
        'recipient_type'    => 'individual',
        'type'              => 'text',
        'text'              => [
            'preview_url' => $previsualizarUrl,
            'body'        => $texto,
        ],
    ];
    $payload = aplicarDestinatario($payload, $to);

    if ($responderAId) {
        $payload['context'] = ['message_id' => $responderAId];
    }

    return enviarMensajeWhatsApp($payload, $phoneNumberId);
}

/**
 * Marca un mensaje entrante como leído (doble check azul). Es opcional:
 * si Graph lo rechaza, el bot sigue contestando igual.
 *
 * @return array{ok: bool, http: int, body: array|string, error?: string}
 */
function marcarComoLeido(string $wamid, ?string $phoneNumberId = null): array
{
    if ($wamid === '') {
        return ['ok' => false, 'http' => 0, 'body' => '', 'error' => 'Falta message_id'];
    }

    $payload = [
        'messaging_product' => 'whatsapp',
        'status'            => 'read',
        'message_id'        => $wamid,
    ];

    return enviarMensajeWhatsApp($payload, $phoneNumberId);
}

/**
 * Envía un mensaje de plantilla (template) previamente aprobado en WhatsApp Manager.
 *
 * Las plantillas son el único tipo de mensaje que puedes enviar fuera
 * de la ventana de 24 horas (por ejemplo, el primer contacto o un reengagement).
 *
 * @param string      $to            Teléfono con código de país, o BSUID.
 * @param string      $nombre        Nombre de la plantilla (ej. hello_world o bienvenida_cliente).
 * @param string      $codigoIdioma  Código de idioma de la plantilla (ej. es, es_CO, en_US).
 * @param array       $componentes   Componentes opcionales (header/body/button) con parámetros.
 * @param string|null $phoneNumberId Phone number ID del que envía.
 * @return array{ok: bool, http: int, body: array|string, error?: string}
 */
function enviarPlantilla(string $to, string $nombre, string $codigoIdioma = 'es', array $componentes = [], ?string $phoneNumberId = null): array
{
    $template = [
        'name'     => $nombre,
        'language' => [
            'code' => $codigoIdioma,
        ],
    ];

    if ($componentes !== []) {
        $template['components'] = $componentes;
    }

    $payload = [
        'messaging_product' => 'whatsapp',
        'recipient_type'    => 'individual',
        'type'              => 'template',
        'template'          => $template,
    ];
    $payload = aplicarDestinatario($payload, $to);

    return enviarMensajeWhatsApp($payload, $phoneNumberId);
}

/**
 * Marcadores de variables de un texto de plantilla, en el orden en que Meta
 * los espera: {{1}}, {{2}} (posicionales, de menor a mayor) o {{nombre}}
 * (con nombre, por orden de aparición). Sin repetir.
 *
 * @return list<string>
 */
function variablesDeTextoPlantilla(string $texto): array
{
    if (!preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $texto, $m)) {
        return [];
    }
    $nombres = [];
    foreach ($m[1] as $n) {
        if (!in_array($n, $nombres, true)) {
            $nombres[] = $n;
        }
    }
    $todosNumericos = true;
    foreach ($nombres as $n) {
        if (!preg_match('/^[0-9]+$/', $n)) {
            $todosNumericos = false;
            break;
        }
    }
    if ($todosNumericos) {
        usort($nombres, function ($a, $b) {
            return (int) $a <=> (int) $b;
        });
    }
    return $nombres;
}

/**
 * Resume una plantilla tal como la devuelve Graph (message_templates) con lo
 * que necesita un panel: variables del cuerpo y del encabezado, tipo de
 * encabezado, botones con variable de URL y si esta API puede enviarla.
 *
 * "enviable" es false cuando la plantilla pide algo que el envío con
 * variables de texto no cubre (encabezado de imagen/video/documento/ubicación,
 * botón de URL con variable, copiar código, OTP, carrusel...).
 *
 * @param array<string, mixed> $t
 * @return array<string, mixed>
 */
function resumirPlantillaMeta(array $t): array
{
    $cuerpo = '';
    $tipoEnc = 'NONE';
    $textoEnc = '';
    $pie = '';
    $botonUrlVariable = false;
    $botones = [];
    $motivos = [];
    foreach ((array) ($t['components'] ?? []) as $c) {
        if (!is_array($c)) {
            continue;
        }
        $tipo = strtoupper((string) ($c['type'] ?? ''));
        if ($tipo === 'BODY') {
            $cuerpo = (string) ($c['text'] ?? '');
        } elseif ($tipo === 'HEADER') {
            $tipoEnc = strtoupper((string) ($c['format'] ?? 'TEXT'));
            $textoEnc = (string) ($c['text'] ?? '');
            if ($tipoEnc !== 'TEXT') {
                $motivos[] = 'encabezado ' . $tipoEnc . ' (requiere un archivo)';
            }
        } elseif ($tipo === 'FOOTER') {
            $pie = (string) ($c['text'] ?? '');
        } elseif ($tipo === 'BUTTONS') {
            foreach ((array) ($c['buttons'] ?? []) as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $tb = strtoupper((string) ($b['type'] ?? ''));
                $botones[] = $tb;
                if ($tb === 'URL' && strpos((string) ($b['url'] ?? ''), '{{') !== false) {
                    $botonUrlVariable = true;
                    $motivos[] = 'botón de URL con variable';
                } elseif (!in_array($tb, ['QUICK_REPLY', 'PHONE_NUMBER', 'URL'], true)) {
                    $motivos[] = 'botón ' . $tb;
                }
            }
        } else {
            $motivos[] = 'componente ' . $tipo;
        }
    }
    $nombresCuerpo = variablesDeTextoPlantilla($cuerpo);
    $nombresEnc = $tipoEnc === 'TEXT' ? variablesDeTextoPlantilla($textoEnc) : [];

    $formato = strtoupper((string) ($t['parameter_format'] ?? ''));
    if ($formato !== 'NAMED' && $formato !== 'POSITIONAL') {
        $formato = 'POSITIONAL';
        foreach (array_merge($nombresCuerpo, $nombresEnc) as $n) {
            if (!preg_match('/^[0-9]+$/', $n)) {
                $formato = 'NAMED';
                break;
            }
        }
    }

    return [
        'nombre'                => (string) ($t['name'] ?? ''),
        'idioma'                => (string) ($t['language'] ?? ''),
        'categoria'             => strtoupper((string) ($t['category'] ?? '')),
        'formato_parametros'    => $formato,
        'variables_cuerpo'      => count($nombresCuerpo),
        'nombres_variables_cuerpo' => $nombresCuerpo,
        'variables_encabezado'  => count($nombresEnc),
        'nombres_variables_encabezado' => $nombresEnc,
        'tipo_encabezado'       => $tipoEnc,
        'texto_encabezado'      => $textoEnc !== '' ? $textoEnc : null,
        'botones_url_variable'  => $botonUrlVariable,
        'botones'               => $botones,
        'enviable'              => $motivos === [],
        'motivo_no_enviable'    => $motivos === [] ? null : implode('; ', array_values(array_unique($motivos))),
        'texto_muestra'         => $cuerpo,
        'texto_pie'             => $pie !== '' ? $pie : null,
    ];
}

/** Un valor de variable apto para Meta: sin saltos de línea ni tabuladores ni más de 4 espacios seguidos. */
function limpiarValorVariablePlantilla(string $valor): string
{
    $valor = preg_replace('/[\r\n\t]+/', ' ', $valor);
    $valor = preg_replace('/ {5,}/', '    ', (string) $valor);
    return trim((string) $valor);
}

/**
 * Componentes (header/body) para enviarPlantilla() a partir de un resumen
 * (resumirPlantillaMeta) y las listas de valores, en el orden de las variables.
 * Con plantillas de parámetros con nombre agrega parameter_name.
 *
 * @param array<string, mixed> $resumen
 * @param list<string> $valoresCuerpo
 * @param list<string> $valoresEncabezado
 * @return list<array<string, mixed>>
 */
function componentesPlantilla(array $resumen, array $valoresCuerpo, array $valoresEncabezado = []): array
{
    $conNombre = ($resumen['formato_parametros'] ?? 'POSITIONAL') === 'NAMED';
    $armar = function (array $nombres, array $valores) use ($conNombre): array {
        $params = [];
        foreach (array_values($valores) as $i => $v) {
            $p = ['type' => 'text', 'text' => limpiarValorVariablePlantilla((string) $v)];
            if ($conNombre && isset($nombres[$i])) {
                $p['parameter_name'] = (string) $nombres[$i];
            }
            $params[] = $p;
        }
        return $params;
    };
    $componentes = [];
    if ($valoresEncabezado !== []) {
        $componentes[] = [
            'type'       => 'header',
            'parameters' => $armar((array) ($resumen['nombres_variables_encabezado'] ?? []), $valoresEncabezado),
        ];
    }
    if ($valoresCuerpo !== []) {
        $componentes[] = [
            'type'       => 'body',
            'parameters' => $armar((array) ($resumen['nombres_variables_cuerpo'] ?? []), $valoresCuerpo),
        ];
    }
    return $componentes;
}

/**
 * Cuerpo de la plantilla con las variables ya reemplazadas (lo que verá el
 * cliente). Devuelve '' si la plantilla no tiene texto de cuerpo.
 *
 * @param array<string, mixed> $resumen
 * @param list<string> $valoresCuerpo
 */
function textoPlantillaRenderizado(array $resumen, array $valoresCuerpo): string
{
    $texto = (string) ($resumen['texto_muestra'] ?? '');
    $nombres = (array) ($resumen['nombres_variables_cuerpo'] ?? []);
    $mapa = [];
    foreach (array_values($valoresCuerpo) as $i => $v) {
        if (isset($nombres[$i])) {
            $mapa[(string) $nombres[$i]] = limpiarValorVariablePlantilla((string) $v);
        }
    }
    $res = preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', function ($m) use ($mapa) {
        return $mapa[$m[1]] ?? $m[0];
    }, $texto);
    return trim((string) $res);
}

/**
 * GET a Graph API (con el WHATSAPP_TOKEN en la cabecera, nunca en la URL).
 * Si $GLOBALS['whatsapp_graph_get_http'] es un callable se usa en su lugar
 * (pruebas). Con WHATSAPP_SIMULAR=1 no sale a la red y devuelve data vacía.
 *
 * @param array<string, scalar> $query
 * @return array{ok: bool, http: int, body: array|string, error?: string}
 */
function graphGet(string $ruta, array $query = []): array
{
    if (isset($GLOBALS['whatsapp_graph_get_http']) && is_callable($GLOBALS['whatsapp_graph_get_http'])) {
        return call_user_func($GLOBALS['whatsapp_graph_get_http'], $ruta, $query);
    }
    if (envValor('WHATSAPP_SIMULAR') === '1') {
        registrarLog('info', 'Simulación: no se llama a Graph API (GET)', ['ruta' => $ruta]);
        return ['ok' => true, 'http' => 200, 'body' => ['data' => [], 'simulacion' => true]];
    }
    $cfg = config();
    if ($cfg['whatsapp_token'] === '' || empiezaCon($cfg['whatsapp_token'], 'REEMPLAZA_')) {
        return ['ok' => false, 'http' => 0, 'body' => '', 'error' => 'Falta WHATSAPP_TOKEN en .env'];
    }
    $version = ltrim($cfg['graph_api_version'], '/');
    if ($version === '') {
        $version = 'v27.0';
    }
    $url = rtrim($cfg['graph_base_url'], '/') . '/' . $version . '/' . ltrim($ruta, '/');
    if ($query !== []) {
        $url .= '?' . http_build_query($query);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cfg['whatsapp_token']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $respuesta = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = curl_error($ch);
    curl_close($ch);
    if ($respuesta === false) {
        registrarLog('error', 'Fallo cURL en GET a Graph', ['ruta' => $ruta, 'error' => $errorCurl]);
        return ['ok' => false, 'http' => $http, 'body' => '', 'error' => $errorCurl];
    }
    $dec = json_decode($respuesta, true);
    $cuerpo = is_array($dec) ? $dec : $respuesta;
    $ok = $http >= 200 && $http < 300;
    if (!$ok) {
        registrarLog('error', 'Graph API rechazó el GET', ['ruta' => $ruta, 'http' => $http, 'respuesta' => $cuerpo]);
    }
    return ['ok' => $ok, 'http' => $http, 'body' => $cuerpo];
}

/**
 * Plantillas APPROVED de la WABA (GET /{waba-id}/message_templates), con
 * paginación por cursor. Necesita el permiso whatsapp_business_management.
 *
 * @return array{ok: bool, plantillas: list<array<string, mixed>>, http: int, body?: array|string, error?: string}
 *         cada plantilla ya resumida con resumirPlantillaMeta()
 */
function listarPlantillasAprobadas(string $wabaId): array
{
    $resumenes = [];
    $despues = '';
    for ($pagina = 0; $pagina < 30; $pagina++) {
        $query = [
            'status' => 'APPROVED',
            'fields' => 'name,language,category,status,parameter_format,components',
            'limit'  => 100,
        ];
        if ($despues !== '') {
            $query['after'] = $despues;
        }
        $r = graphGet(rawurlencode($wabaId) . '/message_templates', $query);
        if (!$r['ok'] || !is_array($r['body'])) {
            return ['ok' => false, 'plantillas' => [], 'http' => $r['http'], 'body' => $r['body'], 'error' => $r['error'] ?? 'Respuesta inválida de Graph'];
        }
        foreach ((array) ($r['body']['data'] ?? []) as $t) {
            if (is_array($t) && strtoupper((string) ($t['status'] ?? 'APPROVED')) === 'APPROVED') {
                $resumenes[] = resumirPlantillaMeta($t);
            }
        }
        $despues = (string) ($r['body']['paging']['cursors']['after'] ?? '');
        if ($despues === '' || empty($r['body']['paging']['next'])) {
            break;
        }
    }
    return ['ok' => true, 'plantillas' => $resumenes, 'http' => 200];
}

/**
 * Resuelve el Phone number ID: el del evento, o el del .env como respaldo.
 */
function resolverPhoneNumberId(?string $phoneNumberId): string
{
    if ($phoneNumberId !== null && $phoneNumberId !== '') {
        return $phoneNumberId;
    }
    return config()['phone_number_id'];
}

/**
 * POST JSON a /{phone-number-id}/messages con cURL.
 * Si $GLOBALS['whatsapp_enviar_http'] es un callable, se usa en su lugar
 * (pruebas locales, sin llamar a Graph). WHATSAPP_SIMULAR=1 también evita la red.
 *
 * @param array       $payload       Cuerpo de la petición según el tipo de mensaje.
 * @param string|null $phoneNumberId Phone number ID del evento o null para el del .env.
 * @return array{ok: bool, http: int, body: array|string, error?: string}
 */
function enviarMensajeWhatsApp(array $payload, ?string $phoneNumberId = null): array
{
    $cfg = config();
    $idNumero = resolverPhoneNumberId($phoneNumberId);

    if (isset($GLOBALS['whatsapp_enviar_http']) && is_callable($GLOBALS['whatsapp_enviar_http'])) {
        return call_user_func($GLOBALS['whatsapp_enviar_http'], $payload, $idNumero);
    }

    if (envValor('WHATSAPP_SIMULAR') === '1') {
        registrarLog('info', 'Simulación: no se llama a Graph API', [
            'phone_number_id' => $idNumero,
            'tipo'            => $payload['type'] ?? $payload['status'] ?? '',
        ]);
        return [
            'ok'   => true,
            'http' => 200,
            'body' => [
                'messaging_product' => 'whatsapp',
                'messages'          => [['id' => 'wamid.simulacion']],
                'simulacion'        => true,
            ],
        ];
    }

    if ($cfg['whatsapp_token'] === '' || empiezaCon($cfg['whatsapp_token'], 'REEMPLAZA_')) {
        return ['ok' => false, 'http' => 0, 'body' => '', 'error' => 'Falta WHATSAPP_TOKEN en .env'];
    }
    if ($idNumero === '' || empiezaCon($idNumero, 'REEMPLAZA_')) {
        return ['ok' => false, 'http' => 0, 'body' => '', 'error' => 'Falta PHONE_NUMBER_ID (evento o .env)'];
    }

    $version = ltrim($cfg['graph_api_version'], '/');
    if ($version === '') {
        $version = 'v27.0';
    }
    $url = rtrim($cfg['graph_base_url'], '/') . '/' . $version . '/' . $idNumero . '/messages';

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['ok' => false, 'http' => 0, 'body' => '', 'error' => 'No se pudo serializar el payload'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $cfg['whatsapp_token'],
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    $respuesta = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = curl_error($ch);
    curl_close($ch);

    if ($respuesta === false) {
        registrarLog('error', 'Fallo cURL al enviar mensaje', ['error' => $errorCurl]);
        return ['ok' => false, 'http' => $http, 'body' => '', 'error' => $errorCurl];
    }

    $decodificado = json_decode($respuesta, true);
    $cuerpo = is_array($decodificado) ? $decodificado : $respuesta;
    $ok = $http >= 200 && $http < 300;

    if (!$ok) {
        registrarLog('error', 'Graph API rechazó el envío', [
            'http'      => $http,
            // No registramos el token; solo el cuerpo de error que devuelve Meta.
            'respuesta' => $cuerpo,
        ]);
    } else {
        registrarLog('info', 'Mensaje aceptado por Graph API', [
            'http'  => $http,
            'wamid' => is_array($cuerpo) ? ($cuerpo['messages'][0]['id'] ?? null) : null,
        ]);
    }

    return ['ok' => $ok, 'http' => $http, 'body' => $cuerpo];
}

/**
 * Valida la cabecera X-Hub-Signature-256 del webhook.
 * Meta calcula HMAC-SHA256 del cuerpo crudo usando el App Secret.
 *
 * @param string $cuerpoCrudo       Body exacto de la petición POST (sin parsear).
 * @param string $cabeceraFirma     Valor de X-Hub-Signature-256 (formato sha256=<hex>).
 * @param string $appSecret         App Secret de la aplicación de Meta.
 */
function validarFirmaHub(string $cuerpoCrudo, string $cabeceraFirma, string $appSecret): bool
{
    if ($appSecret === '' || $cabeceraFirma === '') {
        return false;
    }

    $recibida = $cabeceraFirma;
    if (empiezaCon($recibida, 'sha256=')) {
        $recibida = substr($recibida, 7);
    }

    $calculada = hash_hmac('sha256', $cuerpoCrudo, $appSecret);

    return hash_equals($calculada, $recibida);
}

/**
 * Equivalente a str_starts_with(), para PHP 7.4.
 */
function empiezaCon(string $texto, string $prefijo): bool
{
    if ($prefijo === '') {
        return true;
    }
    return strpos($texto, $prefijo) === 0;
}
