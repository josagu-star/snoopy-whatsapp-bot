<?php
/**
 * Arranque del servidor MCP.
 *
 * Carga el cliente de WhatsApp del bot (config.php, whatsapp.php,
 * conversaciones.php) y superpone las variables de entorno sobre el .env
 * de la raíz. Así el webhook sigue leyendo el .env como siempre, y este
 * proceso usa las credenciales que le inyectan Claude Desktop o Cursor.
 *
 * Precedencia, de mayor a menor:
 *   1. Entorno del proceso (bloque "env" del cliente MCP, o export).
 *   2. mcp-server/.env (no se sube al repositorio).
 *   3. .env de la raíz del bot, el mismo archivo que usa el webhook.
 *
 * No escribe en stdout: los logs van a stderr.
 */

declare(strict_types=1);

/**
 * Claves que este proceso puede pisar. El resto del .env del bot
 * (perfil, asesor, correo) se conserva para no cambiar el comportamiento
 * del almacén de conversaciones.
 */
const MCP_CLAVES_ENTORNO = [
    'WHATSAPP_TOKEN',
    'PHONE_NUMBER_ID',
    'WA_WABA_ID',
    'GRAPH_API_VERSION',
    'GRAPH_BASE_URL',
    'WHATSAPP_SIMULAR',
    'DATA_DIR',
    'CRM_HABILITADO',
    'CRM_BD_TIPO',
    'CRM_BD_DSN',
    'CRM_BD_USUARIO',
    'CRM_BD_CLAVE',
    'CRM_BD_ESQUEMA',
    'CRM_TABLA_CONVERSACIONES',
    'CRM_TABLA_MENSAJES',
    'CRM_HTTP_URL',
    'CRM_HTTP_TOKEN',
    'ASESOR_ALMACEN',
    'ASESOR_HORAS_RETORNO',
    'CRM_HISTORIAL_MAX',
];

function mcpRaizBot(): string
{
    return dirname(__DIR__);
}

/**
 * Lee un .env con las mismas reglas que leerEnv() en config.php:
 * ignora vacíos y comentarios, quita comillas simples o dobles y
 * parte solo en el primer "=".
 *
 * @return array<string, string>
 */
function mcpLeerArchivoEnv(string $ruta): array
{
    if (!is_readable($ruta)) {
        return [];
    }
    $contenido = file_get_contents($ruta);
    $contenido = preg_replace('/^\xEF\xBB\xBF/', '', (string) $contenido);
    $env = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) $contenido) ?: [] as $linea) {
        $linea = trim((string) $linea);
        if ($linea === '' || $linea[0] === '#' || strpos($linea, '=') === false) {
            continue;
        }
        $partes = explode('=', $linea, 2);
        $clave = trim($partes[0]);
        $valor = trim($partes[1]);
        $largo = strlen($valor);
        if ($largo >= 2 && ($valor[0] === '"' || $valor[0] === "'") && $valor[$largo - 1] === $valor[0]) {
            $valor = substr($valor, 1, -1);
        }
        if ($clave !== '') {
            $env[$clave] = $valor;
        }
    }
    return $env;
}

/** Valor ya presente en el entorno del proceso. Cadena vacía si no está. */
function mcpValorProceso(string $clave): string
{
    $valor = getenv($clave);
    if (is_string($valor) && $valor !== '') {
        return $valor;
    }
    if (isset($_ENV[$clave]) && is_string($_ENV[$clave]) && $_ENV[$clave] !== '') {
        return $_ENV[$clave];
    }
    if (isset($_SERVER[$clave]) && is_string($_SERVER[$clave]) && $_SERVER[$clave] !== '') {
        return $_SERVER[$clave];
    }
    return '';
}

function mcpLog(string $nivel, string $mensaje): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [' . strtoupper($nivel) . '] ' . $mensaje . "\n");
}

function mcpRecortar(string $texto, int $max): string
{
    $texto = trim($texto);
    if ($max < 1) {
        return '';
    }
    if (function_exists('mb_strlen') && mb_strlen($texto, 'UTF-8') > $max) {
        return mb_substr($texto, 0, $max, 'UTF-8') . '…';
    }
    if (strlen($texto) > $max) {
        return substr($texto, 0, $max) . '…';
    }
    return $texto;
}

/**
 * Sustituye cURL por un error local. Lo activa la suite con MCP_SIN_RED=1
 * para que un descuido en las pruebas no llame a Graph. Un mock que la
 * prueba instale después pisa estos callables.
 */
function mcpInstalarBloqueoDeRed(): void
{
    $GLOBALS['whatsapp_enviar_http'] = static function (): array {
        return [
            'ok'    => false,
            'http'  => 0,
            'body'  => '',
            'error' => 'Red bloqueada (MCP_SIN_RED)',
        ];
    };
    $GLOBALS['whatsapp_graph_get_http'] = static function (): array {
        return [
            'ok'    => false,
            'http'  => 0,
            'body'  => '',
            'error' => 'Red bloqueada (MCP_SIN_RED)',
        ];
    };
}

function mcpPrepararConfiguracion(): void
{
    $raiz = mcpRaizBot();
    require_once $raiz . '/config.php';
    require_once $raiz . '/whatsapp.php';
    require_once $raiz . '/conversaciones.php';

    $memoria = leerEnv();
    $local = mcpLeerArchivoEnv(__DIR__ . '/.env');
    foreach (MCP_CLAVES_ENTORNO as $clave) {
        $proceso = mcpValorProceso($clave);
        if ($proceso !== '') {
            $memoria[$clave] = $proceso;
            continue;
        }
        if (isset($local[$clave]) && $local[$clave] !== '') {
            $memoria[$clave] = $local[$clave];
        }
    }
    establecerEnvParaPruebas($memoria);

    if (mcpValorProceso('MCP_SIN_RED') === '1') {
        mcpInstalarBloqueoDeRed();
    }
}

mcpPrepararConfiguracion();
