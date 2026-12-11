<?php
/**
 * Configuración: lee .env directamente a un arreglo (no depende de putenv/getenv,
 * que algunos hostings bloquean). Compatible con PHP 7.4+.
 */

/**
 * Lee (o, en pruebas, sustituye) las variables del archivo .env.
 *
 * @param array<string, string>|null $forzar
 *        Si se pasa un arreglo, queda como entorno en memoria.
 *        Si se pasa null y $reiniciar es true, vuelve a leer el archivo.
 * @param bool $reiniciar
 * @return array<string, string>
 */
function leerEnv(?array $forzar = null, bool $reiniciar = false): array
{
    static $env = null;

    if ($forzar !== null) {
        $env = $forzar;
        return $env;
    }

    if ($reiniciar) {
        $env = null;
    }

    if ($env !== null) {
        return $env;
    }

    $env = [];
    $ruta = __DIR__ . '/.env';
    if (!is_readable($ruta)) {
        return $env;
    }
    $contenido = file_get_contents($ruta);
    // Quita BOM UTF-8 si el editor lo agregó.
    $contenido = preg_replace('/^\xEF\xBB\xBF/', '', (string) $contenido);
    foreach (preg_split('/\r\n|\r|\n/', $contenido) as $linea) {
        $linea = trim($linea);
        if ($linea === '' || $linea[0] === '#' || strpos($linea, '=') === false) {
            continue;
        }
        $partes = explode('=', $linea, 2);
        $clave = trim($partes[0]);
        $valor = trim($partes[1]);
        if (strlen($valor) >= 2 && ($valor[0] === '"' || $valor[0] === "'") && substr($valor, -1) === $valor[0]) {
            $valor = substr($valor, 1, -1);
        }
        $env[$clave] = $valor;
    }
    return $env;
}

/**
 * Inyecta variables en memoria para pruebas locales. null recarga el .env.
 *
 * @param array<string, string>|null $valores
 */
function establecerEnvParaPruebas(?array $valores): void
{
    if ($valores === null) {
        leerEnv(null, true);
        return;
    }
    leerEnv($valores);
}

function envValor(string $clave, string $porDefecto = ''): string
{
    $env = leerEnv();
    if (isset($env[$clave]) && $env[$clave] !== '') {
        return $env[$clave];
    }
    return $porDefecto;
}

function config(): array
{
    return [
        'whatsapp_token'              => envValor('WHATSAPP_TOKEN'),
        'phone_number_id'             => envValor('PHONE_NUMBER_ID'),
        'verify_token'                => envValor('VERIFY_TOKEN'),
        'app_secret'                  => envValor('APP_SECRET'),
        'graph_api_version'           => envValor('GRAPH_API_VERSION', 'v27.0'),
        'graph_base_url'              => envValor('GRAPH_BASE_URL', 'https://graph.facebook.com'),
        'log_file'                    => __DIR__ . '/logs/whatsapp.log',
        'snoopy_webhook_url'          => envValor('SNOOPY_WEBHOOK_URL'),
        'snoopy_webhook_secret'       => envValor('SNOOPY_WEBHOOK_SECRET'),
        'snoopy_reenviar_texto_libre' => envValor('SNOOPY_REENVIAR_TEXTO_LIBRE', '0'),
        'asesor_telefono'             => envValor('ASESOR_TELEFONO', '570000000001'),
        'asesor_horas_retorno'        => envValor('ASESOR_HORAS_RETORNO', '2'),
        'asesor_plantilla'            => envValor('ASESOR_PLANTILLA'),
        'admin_clave'                 => envValor('ADMIN_CLAVE'),
        'inactividad_minutos_aviso'   => envValor('INACTIVIDAD_MINUTOS_AVISO', '10'),
        'inactividad_minutos_cierre'  => envValor('INACTIVIDAD_MINUTOS_CIERRE', '10'),
    ];
}

function registrarLog(string $nivel, string $mensaje, array $contexto = []): void
{
    $cfg = config();
    $dir = dirname($cfg['log_file']);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $linea = sprintf(
        "[%s] [%s] %s%s\n",
        date('Y-m-d H:i:s'),
        strtoupper($nivel),
        $mensaje,
        $contexto !== [] ? ' ' . json_encode($contexto, JSON_UNESCAPED_UNICODE) : ''
    );
    @file_put_contents($cfg['log_file'], $linea, FILE_APPEND | LOCK_EX);
    permisosCompartidos($cfg['log_file']);
}

/**
 * Deja un archivo de datos/log con permisos 0666 para que el webhook (usuario
 * del servidor web, p. ej. apache o www-data) y el cron (que puede correr con
 * otro usuario) puedan escribirlo. Solo el dueño puede hacer chmod; si no lo
 * es, se ignora en silencio.
 */
function permisosCompartidos(string $archivo): void
{
    if (is_file($archivo) && (fileperms($archivo) & 0666) !== 0666) {
        @chmod($archivo, 0666);
    }
}
