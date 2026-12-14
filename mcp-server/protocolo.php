<?php
/**
 * JSON-RPC 2.0 por líneas (stdio), el transporte que usan Claude Desktop
 * y Cursor para un servidor MCP local.
 *
 * A stdout solo salen mensajes del protocolo, un objeto JSON por línea.
 * Los avisos van a stderr.
 *
 * Métodos: initialize, notifications/initialized, ping, tools/list, tools/call.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/esquema.php';
require_once __DIR__ . '/herramientas.php';

/** Revisiones con el saludo initialize que hablan Claude Desktop y Cursor. */
const MCP_VERSIONES_PROTOCOLO = [
    '2025-11-25',
    '2025-06-18',
    '2025-03-26',
    '2024-11-05',
];

const MCP_VERSION_PROTOCOLO = '2025-11-25';
const MCP_NOMBRE_SERVIDOR = 'snoopy-whatsapp';
const MCP_VERSION_SERVIDOR = '1.0.0';

final class McpSesion
{
    public bool $inicializada = false;

    public string $versionProtocolo = MCP_VERSION_PROTOCOLO;
}

function mcpInstrucciones(): string
{
    return 'Servidor MCP del bot de WhatsApp Business (Snoopy), sobre la Cloud API de Meta. '
        . 'enviar_texto solo funciona dentro de la ventana de 24 horas desde el último mensaje del cliente; '
        . 'si Meta responde 131047, usa enviar_plantilla con una plantilla APPROVED. '
        . '131042 es un problema de pago de la cuenta. '
        . 'listar_plantillas muestra el estado de cada plantilla. '
        . 'listar_conversaciones, listar_handoffs_pendientes y ver_conversacion leen el almacén local del bot, no el historial completo de WhatsApp, y omiten cédula y códigos de verificación. '
        . 'Enviar un mensaje es real: hazlo solo si quien opera el bot lo pidió.';
}

function mcpTextoArranque(): string
{
    return 'Servidor MCP de Snoopy escuchando por stdin. PHP ' . PHP_VERSION
        . '. Token ' . (mcpCredencialLista('WHATSAPP_TOKEN') ? 'configurado' : 'NO configurado')
        . '. Phone number ID ' . (mcpCredencialLista('PHONE_NUMBER_ID') ? 'configurado' : 'NO configurado')
        . '. WABA ' . (mcpCredencialLista('WA_WABA_ID') ? 'configurado' : 'no configurado')
        . '.';
}

/**
 * @param array<string, mixed> $mensaje
 */
function mcpCodificar(array $mensaje): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($mensaje, $flags);
    if ($json === false) {
        $json = '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error"}}';
    }
    return $json;
}

/**
 * @param int|string|null $id
 * @return array<string, mixed>
 */
function mcpErrorRpc($id, int $codigo, string $mensaje): array
{
    return [
        'jsonrpc' => '2.0',
        'id'      => $id,
        'error'   => [
            'code'    => $codigo,
            'message' => $mensaje,
        ],
    ];
}

/**
 * @return array{content: list<array{type: string, text: string}>, isError: bool}
 */
function mcpContenido(bool $esError, string $texto): array
{
    return [
        'content' => [
            ['type' => 'text', 'text' => $texto],
        ],
        'isError' => $esError,
    ];
}

/**
 * Procesa una línea JSON-RPC. Devuelve la línea de respuesta, o null
 * si el mensaje era una notificación (no se contesta).
 */
function mcpProcesarLinea(string $linea, McpSesion $sesion): ?string
{
    try {
        $dato = json_decode($linea, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return mcpCodificar(mcpErrorRpc(null, -32700, 'Parse error'));
    }

    if (!is_array($dato) || (array_is_list($dato) && $dato !== [])) {
        return mcpCodificar(mcpErrorRpc(null, -32600, 'Invalid Request'));
    }
    // Un objeto JSON vacío se decodifica como [] y array_is_list es true.
    if ($dato === [] || array_is_list($dato)) {
        return mcpCodificar(mcpErrorRpc(null, -32600, 'Invalid Request'));
    }

    $tieneId = array_key_exists('id', $dato);
    $id = $tieneId ? $dato['id'] : null;
    $idRespuesta = is_int($id) || is_string($id) ? $id : null;
    $metodo = $dato['method'] ?? null;

    if (($dato['jsonrpc'] ?? null) !== '2.0' || !is_string($metodo) || $metodo === '') {
        if (!$tieneId) {
            return null;
        }
        return mcpCodificar(mcpErrorRpc($idRespuesta, -32600, 'Invalid Request'));
    }
    if ($tieneId && !is_int($id) && !is_string($id) && $id !== null) {
        return mcpCodificar(mcpErrorRpc(null, -32600, 'Invalid Request'));
    }

    $errorParams = mcpLeerParams($dato);
    if ($errorParams !== null) {
        if (!$tieneId) {
            return null;
        }
        return mcpCodificar(mcpErrorRpc($idRespuesta, -32602, $errorParams));
    }
    /** @var array<mixed> $params */
    $params = array_key_exists('params', $dato) && is_array($dato['params']) ? $dato['params'] : [];

    // Sin id es una notificación. No ejecutamos métodos con efecto
    // (un tools/call sin id enviaría un WhatsApp y nadie vería el resultado).
    if (!$tieneId && !str_starts_with($metodo, 'notifications/') && $metodo !== 'initialized') {
        mcpLog('info', 'Notificación ignorada: ' . mcpRecortar($metodo, 80) . '.');
        return null;
    }

    if ($metodo !== 'initialize' && !$sesion->inicializada) {
        if (!$tieneId || str_starts_with($metodo, 'notifications/')) {
            return null;
        }
        return mcpCodificar(mcpErrorRpc($idRespuesta, -32002, 'Server not initialized'));
    }

    try {
        $resultado = mcpDespachar($metodo, $params, $sesion);
    } catch (Throwable $e) {
        mcpLog('error', 'Error interno en ' . mcpRecortar($metodo, 80) . ' (' . $e::class . ').');
        if (!$tieneId) {
            return null;
        }
        return mcpCodificar(mcpErrorRpc($idRespuesta, -32603, 'Internal error'));
    }

    if (!$tieneId || $resultado === null) {
        return null;
    }
    if (isset($resultado['error']) && is_array($resultado['error'])) {
        return mcpCodificar([
            'jsonrpc' => '2.0',
            'id'      => $idRespuesta,
            'error'   => $resultado['error'],
        ]);
    }
    return mcpCodificar([
        'jsonrpc' => '2.0',
        'id'      => $id,
        'result'  => $resultado['result'] ?? new stdClass(),
    ]);
}

/**
 * @param array<mixed> $dato
 */
function mcpLeerParams(array $dato): ?string
{
    if (!array_key_exists('params', $dato)) {
        return null;
    }
    $params = $dato['params'];
    if (!is_array($params)) {
        return 'Invalid params';
    }
    if (array_is_list($params) && $params !== []) {
        return 'Invalid params';
    }
    return null;
}

/**
 * @param array<mixed> $params
 * @return array{result?: mixed, error?: array{code: int, message: string}}|null
 */
function mcpDespachar(string $metodo, array $params, McpSesion $sesion): ?array
{
    switch ($metodo) {
        case 'initialize':
            return ['result' => mcpResultadoInitialize($params, $sesion)];
        case 'notifications/initialized':
        case 'initialized':
            mcpLog('info', 'Cliente inicializado.');
            return null;
        case 'ping':
            return ['result' => new stdClass()];
        case 'tools/list':
            return ['result' => ['tools' => mcpHerramientasPublicas()]];
        case 'tools/call':
            return mcpDespacharLlamada($params);
        case 'logging/setLevel':
            return ['result' => new stdClass()];
        default:
            if (str_starts_with($metodo, 'notifications/')) {
                return null;
            }
            mcpLog('info', 'Método no implementado: ' . mcpRecortar($metodo, 80));
            return ['error' => ['code' => -32601, 'message' => 'Method not found']];
    }
}

/**
 * @param array<mixed> $params
 * @return array<string, mixed>
 */
function mcpResultadoInitialize(array $params, McpSesion $sesion): array
{
    $pedida = (string) ($params['protocolVersion'] ?? '');
    $version = in_array($pedida, MCP_VERSIONES_PROTOCOLO, true) ? $pedida : MCP_VERSION_PROTOCOLO;
    $sesion->inicializada = true;
    $sesion->versionProtocolo = $version;

    $cliente = '';
    if (isset($params['clientInfo']) && is_array($params['clientInfo'])) {
        $cliente = trim((string) ($params['clientInfo']['name'] ?? ''));
    }
    if ($cliente !== '') {
        mcpLog('info', 'initialize desde ' . mcpRecortar($cliente, 80) . ', protocolo ' . $version . '.');
    } else {
        mcpLog('info', 'initialize, protocolo ' . $version . '.');
    }

    return [
        'protocolVersion' => $version,
        'capabilities'    => [
            'tools' => ['listChanged' => false],
        ],
        'serverInfo'      => [
            'name'    => MCP_NOMBRE_SERVIDOR,
            'version' => MCP_VERSION_SERVIDOR,
        ],
        'instructions'    => mcpInstrucciones(),
    ];
}

/**
 * @param array<mixed> $params
 * @return array{result?: mixed, error?: array{code: int, message: string}}
 */
function mcpDespacharLlamada(array $params): array
{
    $nombre = $params['name'] ?? null;
    if (!is_string($nombre) || $nombre === '') {
        return ['error' => ['code' => -32602, 'message' => 'Invalid params: falta name']];
    }
    if (!array_key_exists('arguments', $params)) {
        $args = [];
    } elseif (!is_array($params['arguments']) || (array_is_list($params['arguments']) && $params['arguments'] !== [])) {
        return ['error' => ['code' => -32602, 'message' => 'Invalid params: arguments debe ser un objeto']];
    } else {
        $args = $params['arguments'];
    }

    $defs = mcpDefinicionesHerramientas();
    if (!isset($defs[$nombre])) {
        return ['error' => ['code' => -32602, 'message' => 'Herramienta desconocida: ' . $nombre]];
    }

    [$normal, $error] = mcpValidarEsquema($defs[$nombre]['inputSchema'], $args);
    if ($error !== null) {
        mcpLog('info', 'herramienta ' . $nombre . ' rechazada por validación');
        return ['result' => mcpContenido(true, $error)];
    }
    if (!is_array($normal)) {
        return ['result' => mcpContenido(true, 'La entrada no es válida.')];
    }

    try {
        $salida = mcpEjecutarHerramienta($nombre, $normal);
    } catch (Throwable $e) {
        mcpLog('error', 'herramienta ' . $nombre . ' falló (' . $e::class . ').');
        return ['result' => mcpContenido(true, 'La herramienta falló de forma inesperada. El detalle quedó en el registro del servidor (stderr), no en este texto.')];
    }

    mcpLog('info', 'herramienta ' . $nombre . ($salida['error'] ? ' error' : ' ok'));
    return ['result' => mcpContenido($salida['error'], $salida['texto'])];
}

/**
 * Bucle de stdio. Solo debe llamarse desde la consola.
 */
function mcpBucleStdio(): void
{
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    $sesion = new McpSesion();
    mcpLog('info', mcpTextoArranque());
    while (true) {
        $linea = fgets(STDIN);
        if ($linea === false) {
            break;
        }
        if (strlen($linea) > 1048576) {
            fwrite(STDOUT, mcpCodificar(mcpErrorRpc(null, -32700, 'Parse error')) . "\n");
            fflush(STDOUT);
            continue;
        }
        $linea = trim($linea);
        if ($linea === '') {
            continue;
        }
        $respuesta = mcpProcesarLinea($linea, $sesion);
        if ($respuesta !== null) {
            fwrite(STDOUT, $respuesta . "\n");
            fflush(STDOUT);
        }
    }
}
