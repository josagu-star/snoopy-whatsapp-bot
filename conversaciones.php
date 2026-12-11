<?php
/**
 * Estado de las conversaciones: modo humano (opción 3) e inactividad.
 *
 * Por defecto se guarda en data/conversaciones.json (carpeta protegida
 * con .htaccess). La interfaz AlmacenConversaciones permite cambiar
 * después a MySQL sin tocar el webhook: pon ASESOR_ALMACEN=mysql y
 * completa el stub AlmacenConversacionesMysql.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/whatsapp.php';

/**
 * Contrato del almacén. Implementa esta interfaz para pasar a MySQL.
 */
interface AlmacenConversaciones
{
    /**
     * @return array<string, mixed>|null
     */
    public function obtener(string $telefono): ?array;

    /**
     * @param array<string, mixed> $datos
     */
    public function guardar(string $telefono, array $datos): void;

    public function eliminar(string $telefono): void;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function listar(): array;
}

/**
 * Almacén en un único JSON, con bloqueo de archivo.
 */
class AlmacenConversacionesJson implements AlmacenConversaciones
{
    /** @var string */
    private $archivo;

    public function __construct(string $directorio)
    {
        if (!is_dir($directorio)) {
            @mkdir($directorio, 0750, true);
        }
        $htaccess = rtrim($directorio, '/\\') . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Deny from all\n");
        }
        $this->archivo = rtrim($directorio, '/\\') . '/conversaciones.json';
    }

    public function obtener(string $telefono): ?array
    {
        $todos = $this->leerTodos();
        $clave = normalizarIdentificador($telefono);
        if ($clave === '' || !isset($todos[$clave]) || !is_array($todos[$clave])) {
            return null;
        }
        return $todos[$clave];
    }

    public function guardar(string $telefono, array $datos): void
    {
        $clave = normalizarIdentificador($telefono);
        if ($clave === '') {
            return;
        }
        $this->conBloqueo(function (array $todos) use ($clave, $datos) {
            $todos[$clave] = $datos;
            return $todos;
        });
    }

    public function eliminar(string $telefono): void
    {
        $clave = normalizarIdentificador($telefono);
        if ($clave === '') {
            return;
        }
        $this->conBloqueo(function (array $todos) use ($clave) {
            unset($todos[$clave]);
            return $todos;
        });
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function listar(): array
    {
        return $this->leerTodos();
    }

    /**
     * @return array<string, array>
     */
    private function leerTodos(): array
    {
        if (!is_readable($this->archivo)) {
            return [];
        }
        $raw = file_get_contents($this->archivo);
        $datos = json_decode((string) $raw, true);
        return is_array($datos) ? $datos : [];
    }

    /**
     * Actualiza una conversación bajo el mismo bloqueo y reúne claves
     * distintas que normalizan al mismo identificador (evita avisos
     * repetidos si el registro quedó bajo el teléfono y un BSUID, o
     * bajo un número sin normalizar).
     *
     * @param callable(array): (array|false) $mutador
     */
    public function mutar(string $telefono, callable $mutador): bool
    {
        $clave = normalizarIdentificador($telefono);
        if ($clave === '') {
            return false;
        }
        return $this->conBloqueo(function (array $todos) use ($clave, $mutador) {
            $prev = [];
            foreach ($todos as $k => $v) {
                if (!is_array($v)) {
                    continue;
                }
                $idK = normalizarIdentificador((string) ($v['identificador'] ?? $v['telefono'] ?? $k));
                if ($idK === '') {
                    $idK = normalizarIdentificador((string) $k);
                }
                if ($idK !== $clave) {
                    continue;
                }
                $prev = array_merge($prev, $v);
                if ((string) $k !== $clave) {
                    unset($todos[$k]);
                }
            }
            if (isset($todos[$clave]) && is_array($todos[$clave])) {
                $prev = array_merge($prev, $todos[$clave]);
            }
            $nuevo = $mutador($prev);
            if ($nuevo === false || !is_array($nuevo)) {
                return false;
            }
            $nuevo['telefono'] = $clave;
            $nuevo['identificador'] = $clave;
            $todos[$clave] = $nuevo;
            return $todos;
        });
    }

    /**
     * @param callable(array): (array|false) $mutador
     *        Devuelve el arreglo nuevo, o false para abortar sin escribir.
     */
    private function conBloqueo(callable $mutador): bool
    {
        $dir = dirname($this->archivo);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $fh = fopen($this->archivo, 'c+');
        if ($fh === false) {
            registrarLog('error', 'No se pudo abrir el JSON de conversaciones');
            return false;
        }
        permisosCompartidos($this->archivo);
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            registrarLog('error', 'No se pudo bloquear el JSON de conversaciones');
            return false;
        }
        clearstatcache(true, $this->archivo);
        $tamano = filesize($this->archivo);
        $raw = $tamano ? fread($fh, (int) $tamano) : '';
        $todos = json_decode((string) $raw, true);
        if (!is_array($todos)) {
            $todos = [];
        }
        $nuevo = $mutador($todos);
        if ($nuevo === false) {
            flock($fh, LOCK_UN);
            fclose($fh);
            return false;
        }
        if (!is_array($nuevo)) {
            $nuevo = $todos;
        }
        $flags = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $json = json_encode($nuevo, $flags);
        if ($json === false) {
            registrarLog('error', 'No se pudo codificar el JSON de conversaciones');
            flock($fh, LOCK_UN);
            fclose($fh);
            return false;
        }
        rewind($fh);
        if (!ftruncate($fh, 0)) {
            registrarLog('error', 'No se pudo vaciar el JSON de conversaciones');
            flock($fh, LOCK_UN);
            fclose($fh);
            return false;
        }
        $escrito = fwrite($fh, $json);
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        if ($escrito === false || $escrito < strlen($json)) {
            registrarLog('error', 'No se pudo escribir el JSON de conversaciones');
            return false;
        }
        return true;
    }
}

/**
 * Stub para migrar a MySQL. Completa la conexión y las consultas
 * cuando tengas la tabla (sugerida: telefono PK, modo, desde, ultima_actividad, nombre).
 *
 * Variables previstas: ASESOR_MYSQL_DSN, ASESOR_MYSQL_USER, ASESOR_MYSQL_PASSWORD.
 */
class AlmacenConversacionesMysql implements AlmacenConversaciones
{
    public function obtener(string $telefono): ?array
    {
        registrarLog('warning', 'AlmacenConversacionesMysql aún no está implementado');
        return null;
    }

    public function guardar(string $telefono, array $datos): void
    {
        registrarLog('warning', 'AlmacenConversacionesMysql aún no está implementado', [
            'telefono' => normalizarTelefono($telefono),
        ]);
    }

    public function eliminar(string $telefono): void
    {
        registrarLog('warning', 'AlmacenConversacionesMysql aún no está implementado');
    }

    public function listar(): array
    {
        registrarLog('warning', 'AlmacenConversacionesMysql aún no está implementado');
        return [];
    }
}

function rutaCarpetaDatos(): string
{
    $dir = envValor('DATA_DIR');
    if ($dir === '') {
        $dir = __DIR__ . '/data';
    }
    return $dir;
}

function crearAlmacenConversaciones(): AlmacenConversaciones
{
    $tipo = enMinusculasSiExiste(envValor('ASESOR_ALMACEN', 'json'));
    if ($tipo === 'mysql') {
        registrarLog('warning', 'ASESOR_ALMACEN=mysql: el stub MySQL no está listo; se usa JSON. Implementa AlmacenConversacionesMysql.');
    }
    return new AlmacenConversacionesJson(rutaCarpetaDatos());
}

function enMinusculasSiExiste(string $texto): string
{
    if (function_exists('enMinusculas')) {
        return enMinusculas($texto);
    }
    return function_exists('mb_strtolower') ? mb_strtolower($texto, 'UTF-8') : strtolower($texto);
}

/**
 * Almacén en uso. Pasa una instancia para inyectar una de pruebas.
 */
function almacenConversaciones(?AlmacenConversaciones $forzar = null, bool $reiniciar = false): AlmacenConversaciones
{
    static $instancia = null;
    if ($forzar !== null) {
        $instancia = $forzar;
        return $instancia;
    }
    if ($reiniciar || $instancia === null) {
        $instancia = crearAlmacenConversaciones();
    }
    return $instancia;
}

function reiniciarAlmacenConversaciones(): void
{
    almacenConversaciones(null, true);
}

function normalizarTelefono(string $telefono): string
{
    $solo = preg_replace('/[^0-9]/', '', $telefono);
    return is_string($solo) ? $solo : '';
}

/**
 * Reloj inyectable para pruebas (segundos UNIX).
 */
function tiempoActual(): int
{
    if (isset($GLOBALS['tiempo_actual_prueba']) && is_int($GLOBALS['tiempo_actual_prueba'])) {
        return $GLOBALS['tiempo_actual_prueba'];
    }
    return time();
}

function horasRetornoAsesor(): float
{
    $v = envValor('ASESOR_HORAS_RETORNO', '2');
    $n = (float) $v;
    return $n > 0 ? $n : 2.0;
}

/**
 * @param array<string, mixed> $sesion
 */
function modoHumanoVencido(array $sesion): bool
{
    $ultima = (string) ($sesion['ultima_actividad'] ?? '');
    if ($ultima === '') {
        return true;
    }
    $ts = strtotime($ultima);
    if ($ts === false) {
        return true;
    }
    // Tras enviar una plantilla fuera de la ventana de 24 h, el cliente puede
    // tardar horas en contestar: la sesión guarda un plazo mayor (retorno_horas)
    // para que el modo humano (y la conversación del CRM) siga abierto.
    $horas = max(horasRetornoAsesor(), (float) ($sesion['retorno_horas'] ?? 0));
    $limite = (int) round($horas * 3600);
    return (tiempoActual() - $ts) >= $limite;
}

/**
 * Amplía el plazo de espera del modo humano de este cliente (en horas) hasta
 * que él vuelva a escribir. Lo usa el envío de plantillas del CRM.
 */
function ampliarRetornoHumano(string $telefono, float $horas): void
{
    if ($horas <= 0) {
        return;
    }
    mutarConversacion($telefono, function (array $datos) use ($horas) {
        $datos['retorno_horas'] = $horas;
        return $datos;
    });
}

function conversacionEnModoHumano(string $telefono): bool
{
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return false;
    }
    $sesion = almacenConversaciones()->obtener($tel);
    if ($sesion === null || ($sesion['modo'] ?? '') !== 'humano') {
        return false;
    }
    if (modoHumanoVencido($sesion)) {
        cerrarModoHumano($tel, 'timeout');
        registrarLog('info', 'Modo humano vencido por inactividad; vuelve el bot', [
            'telefono' => $tel,
        ]);
        return false;
    }
    return true;
}

function activarModoHumano(string $telefono, string $nombre = '', ?string $phoneNumberId = null): void
{
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return;
    }
    $ahora = date('Y-m-d H:i:s', tiempoActual());
    $prev = almacenConversaciones()->obtener($tel);
    $datos = is_array($prev) ? $prev : [];
    $desde = $ahora;
    if (is_array($prev) && ($prev['modo'] ?? '') === 'humano' && !modoHumanoVencido($prev)) {
        $desde = (string) ($prev['desde'] ?? $ahora);
    }
    $nombreGuardado = $nombre !== '' ? $nombre : (string) ($datos['nombre'] ?? '');
    $datos['telefono'] = $tel;
    $datos['identificador'] = $tel;
    $datos['modo'] = 'humano';
    $datos['desde'] = $desde;
    $datos['ultima_actividad'] = $ahora;
    $datos['nombre'] = $nombreGuardado;
    if ($phoneNumberId !== null && $phoneNumberId !== '') {
        $datos['phone_number_id'] = $phoneNumberId;
    }
    almacenConversaciones()->guardar($tel, $datos);
    registrarLog('info', 'Conversación pasó a modo humano', ['telefono' => $tel]);
}

function tocarActividadHumano(string $telefono): void
{
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return;
    }
    $prev = almacenConversaciones()->obtener($tel);
    if ($prev === null) {
        return;
    }
    $prev['ultima_actividad'] = date('Y-m-d H:i:s', tiempoActual());
    // El cliente ya contestó: vuelve el plazo normal (ASESOR_HORAS_RETORNO).
    unset($prev['retorno_horas']);
    almacenConversaciones()->guardar($tel, $prev);
}

function cerrarModoHumano(string $telefono, string $motivo = 'cliente'): bool
{
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return false;
    }
    // Chat del CRM (opcional): cierra la conversación abierta. No hace nada si CRM_HABILITADO=0.
    if (function_exists('crmAlCerrarModoHumano')) {
        crmAlCerrarModoHumano($tel, $motivo);
    }
    $prev = almacenConversaciones()->obtener($tel);
    if ($prev === null) {
        return false;
    }
    $habia = ($prev['modo'] ?? '') === 'humano';
    $prev['modo'] = 'bot';
    unset($prev['desde'], $prev['retorno_horas']);
    almacenConversaciones()->guardar($tel, $prev);
    if ($habia) {
        registrarLog('info', 'Conversación volvió al bot (modo humano cerrado)', ['telefono' => $tel]);
    }
    return $habia;
}

/**
 * El cliente pide volver al bot: "menu", "menú" o "bot".
 */
function pideVolverAlBot(string $texto): bool
{
    if (!function_exists('normalizarTexto')) {
        return false;
    }
    $n = normalizarTexto($texto);
    return $n === 'menu' || $n === 'bot';
}

/**
 * Números de asesor desde ASESOR_TELEFONO (separados por coma).
 * Por defecto: 573000000001.
 *
 * @return list<string>
 */
function telefonosAsesor(): array
{
    $raw = envValor('ASESOR_TELEFONO', '573000000001');
    $partes = preg_split('/\s*,\s*/', $raw);
    if (!is_array($partes)) {
        $partes = [$raw];
    }
    $out = [];
    foreach ($partes as $p) {
        $n = normalizarTelefono((string) $p);
        if ($n !== '' && !in_array($n, $out, true)) {
            $out[] = $n;
        }
    }
    if ($out === []) {
        $out[] = '573000000001';
    }
    return $out;
}

function textoAvisoAsesor(string $nombre, string $from, string $ultimoMensaje): string
{
    $id = normalizarIdentificador($from);
    if (esIdentificadorBsuid($id)) {
        $etiqueta = $id;
    } else {
        $etiqueta = '+' . ($id !== '' ? $id : $from);
    }
    $quien = $nombre !== ''
        ? 'Cliente ' . $nombre . ' (' . $etiqueta . ')'
        : 'Cliente (' . $etiqueta . ')';
    $ultimo = trim($ultimoMensaje);
    if ($ultimo === '') {
        $ultimo = '(sin texto)';
    }
    return '🔔 ' . $quien . ' pidió hablar con un asesor. Último mensaje: ' . $ultimo;
}

/**
 * Extrae el código de error de Graph (p. ej. 131047, fuera de la ventana de 24 h).
 *
 * @param array|string $cuerpo
 */
function codigoErrorGraph($cuerpo): ?int
{
    if (is_array($cuerpo) && isset($cuerpo['error']['code'])) {
        return (int) $cuerpo['error']['code'];
    }
    return null;
}

/**
 * Avisa a cada número de ASESOR_TELEFONO por separado.
 * Si un envío de texto falla (p. ej. error 131047 / fuera de ventana de 24 h),
 * lo registra y, si hay ASESOR_PLANTILLA, reintenta con esa plantilla
 * (parámetros de cuerpo: nombre y teléfono del cliente).
 *
 * @return list<array{to: string, ok: bool, via: string}>
 */
function avisarAsesores(string $from, string $nombre, string $ultimoMensaje, ?string $phoneNumberId = null): array
{
    $texto = textoAvisoAsesor($nombre, $from, $ultimoMensaje);
    $resultados = [];
    $plantilla = envValor('ASESOR_PLANTILLA');
    $idioma = envValor('ASESOR_PLANTILLA_IDIOMA', 'es');
    $nombreParam = $nombre !== '' ? $nombre : 'Cliente';
    $telCliente = normalizarIdentificador($from);

    foreach (telefonosAsesor() as $to) {
        $envio = enviarTexto($to, $texto, false, null, $phoneNumberId);
        if ($envio['ok']) {
            $resultados[] = ['to' => $to, 'ok' => true, 'via' => 'texto'];
            continue;
        }

        $codigo = codigoErrorGraph($envio['body'] ?? null);
        registrarLog('error', 'No se pudo avisar al asesor por texto (posible ventana de 24 h)', [
            'to'     => $to,
            'http'   => $envio['http'] ?? 0,
            'codigo' => $codigo,
            'error'  => $envio['error'] ?? null,
        ]);

        if ($plantilla === '') {
            $resultados[] = ['to' => $to, 'ok' => false, 'via' => 'texto'];
            continue;
        }

        $reintento = enviarPlantilla($to, $plantilla, $idioma, [
            [
                'type'       => 'body',
                'parameters' => [
                    ['type' => 'text', 'text' => $nombreParam],
                    ['type' => 'text', 'text' => $telCliente],
                ],
            ],
        ], $phoneNumberId);

        if ($reintento['ok']) {
            registrarLog('info', 'Aviso al asesor reenviado con plantilla', ['to' => $to]);
            $resultados[] = ['to' => $to, 'ok' => true, 'via' => 'plantilla'];
            continue;
        }

        registrarLog('error', 'Tampoco se pudo avisar al asesor con plantilla', [
            'to'     => $to,
            'http'   => $reintento['http'] ?? 0,
            'codigo' => codigoErrorGraph($reintento['body'] ?? null),
        ]);
        $resultados[] = ['to' => $to, 'ok' => false, 'via' => 'plantilla'];
    }

    return $resultados;
}

/** Estados de inactividad del bot (no aplica en modo humano). */
const ESTADO_CONV_ACTIVA = 'activa';
const ESTADO_CONV_ESPERANDO = 'esperando_respuesta';
const ESTADO_CONV_CERRADA = 'cerrada';

function textoAvisoInactividad(): string
{
    return '¿Sigues ahí? Si necesitas algo más, escríbeme. Si no, en unos minutos cierro la conversación.';
}

function textoCierreInactividad(): string
{
    return 'Cerré la conversación por inactividad. Cuando quieras, escribe hola y te atiendo de nuevo. ¡Que tengas un buen día!';
}

function minutosAvisoInactividad(): int
{
    $n = (int) envValor('INACTIVIDAD_MINUTOS_AVISO', '10');
    return $n > 0 ? $n : 10;
}

function minutosCierreInactividad(): int
{
    $n = (int) envValor('INACTIVIDAD_MINUTOS_CIERRE', '10');
    return $n > 0 ? $n : 10;
}

/**
 * Segundos desde el último mensaje del cliente a partir de los cuales
 * ya no se envía nada (la ventana de WhatsApp es de 24 h; se deja un
 * margen de 30 minutos: 23,5 h).
 */
function segundosVentanaSeguraInactividad(): int
{
    return (int) (23.5 * 3600);
}

/**
 * Marca un mensaje entrante del cliente: reinicia el estado de inactividad.
 */
function registrarActividadCliente(string $identificador, ?string $phoneNumberId = null, string $nombre = ''): void
{
    $id = normalizarIdentificador($identificador);
    if ($id === '') {
        return;
    }
    $ahora = date('Y-m-d H:i:s', tiempoActual());
    mutarConversacion($id, function (array $datos) use ($ahora, $phoneNumberId, $nombre) {
        $datos['ultima_mensaje_cliente'] = $ahora;
        $datos['ultimo_turno'] = 'cliente';
        $datos['estado'] = ESTADO_CONV_ACTIVA;
        unset($datos['aviso_inactividad'], $datos['aviso_enviado_en'], $datos['cierre_enviado_en']);
        if ($phoneNumberId !== null && $phoneNumberId !== '') {
            $datos['phone_number_id'] = $phoneNumberId;
        }
        if ($nombre !== '') {
            $datos['nombre'] = $nombre;
        }
        return $datos;
    });
}

/**
 * Registra que el bot acaba de escribir (menú, opción o aviso de inactividad).
 */
function registrarActividadBot(string $identificador, ?string $phoneNumberId = null): void
{
    $id = normalizarIdentificador($identificador);
    if ($id === '') {
        return;
    }
    $ahora = date('Y-m-d H:i:s', tiempoActual());
    // No toca estado ni el marcador de aviso/cierre: solo el cliente, al
    // escribir, reinicia el ciclo de inactividad.
    mutarConversacion($id, function (array $datos) use ($ahora, $phoneNumberId) {
        $datos['ultima_mensaje_bot'] = $ahora;
        $datos['ultimo_turno'] = 'bot';
        if ($phoneNumberId !== null && $phoneNumberId !== '') {
            $datos['phone_number_id'] = $phoneNumberId;
        }
        return $datos;
    });
}

function estadoConversacion(string $identificador): string
{
    $id = normalizarIdentificador($identificador);
    if ($id === '') {
        return ESTADO_CONV_ACTIVA;
    }
    $sesion = almacenConversaciones()->obtener($id);
    if ($sesion === null) {
        return ESTADO_CONV_ACTIVA;
    }
    $estado = (string) ($sesion['estado'] ?? ESTADO_CONV_ACTIVA);
    if ($estado === '') {
        return ESTADO_CONV_ACTIVA;
    }
    return $estado;
}

/**
 * @param array<string, mixed> $sesion
 */
function timestampSesion(array $sesion, string $campo): ?int
{
    $raw = (string) ($sesion[$campo] ?? '');
    if ($raw === '') {
        return null;
    }
    $ts = strtotime($raw);
    return $ts === false ? null : $ts;
}

/**
 * Actualiza una conversación bajo bloqueo si el almacén lo soporta.
 *
 * @param callable(array): (array|false) $mutador
 */
function mutarConversacion(string $identificador, callable $mutador): bool
{
    $id = normalizarIdentificador($identificador);
    if ($id === '') {
        return false;
    }
    $almacen = almacenConversaciones();
    if (method_exists($almacen, 'mutar')) {
        return (bool) $almacen->mutar($id, $mutador);
    }
    $prev = $almacen->obtener($id);
    $datos = is_array($prev) ? $prev : [];
    $nuevo = $mutador($datos);
    if ($nuevo === false || !is_array($nuevo)) {
        return false;
    }
    $nuevo['telefono'] = $id;
    $nuevo['identificador'] = $id;
    $almacen->guardar($id, $nuevo);
    return true;
}

/**
 * @param array<string, mixed> $sesion
 */
function timestampAvisoInactividad(array $sesion): ?int
{
    $ts = timestampSesion($sesion, 'aviso_enviado_en');
    if ($ts !== null) {
        return $ts;
    }
    return timestampSesion($sesion, 'aviso_inactividad');
}

/**
 * @param array<string, mixed> $sesion
 */
function conversacionYaCerrada(array $sesion): bool
{
    if ((string) ($sesion['estado'] ?? '') === ESTADO_CONV_CERRADA) {
        return true;
    }
    return timestampSesion($sesion, 'cierre_enviado_en') !== null;
}

/**
 * @param array<string, mixed> $sesion
 */
function identificadorDeSesion(array $sesion, $clave): string
{
    return normalizarIdentificador((string) ($sesion['identificador'] ?? $sesion['telefono'] ?? $clave));
}

/**
 * Marca el aviso (o el cierre) en disco ANTES de enviarlo. Si no se puede
 * persistir, no se envía: así el cron no spamea cuando falla la escritura.
 */
function persistirAvisoInactividad(string $id, ?string $phoneNumberId, int $ts): bool
{
    $marca = date('Y-m-d H:i:s', $ts);
    return mutarConversacion($id, function (array $d) use ($marca, $phoneNumberId) {
        if (timestampAvisoInactividad($d) === null) {
            $d['aviso_enviado_en'] = $marca;
            $d['aviso_inactividad'] = $marca;
        } elseif (empty($d['aviso_enviado_en']) && !empty($d['aviso_inactividad'])) {
            $d['aviso_enviado_en'] = $d['aviso_inactividad'];
        }
        $d['estado'] = ESTADO_CONV_ESPERANDO;
        if ($phoneNumberId !== null && $phoneNumberId !== '') {
            $d['phone_number_id'] = $phoneNumberId;
        }
        return $d;
    });
}

function revertirAvisoInactividad(string $id): void
{
    mutarConversacion($id, function (array $d) {
        if (conversacionYaCerrada($d) || (string) ($d['ultimo_turno'] ?? '') === 'cliente') {
            return $d;
        }
        $d['estado'] = ESTADO_CONV_ACTIVA;
        unset($d['aviso_enviado_en'], $d['aviso_inactividad']);
        return $d;
    });
}

function persistirCierreInactividad(string $id, ?string $phoneNumberId, int $ts): bool
{
    $marca = date('Y-m-d H:i:s', $ts);
    return mutarConversacion($id, function (array $d) use ($marca, $phoneNumberId) {
        if (conversacionYaCerrada($d)) {
            return $d;
        }
        $d['estado'] = ESTADO_CONV_CERRADA;
        $d['cierre_enviado_en'] = $marca;
        $d['ultima_mensaje_bot'] = $marca;
        $d['ultimo_turno'] = 'bot';
        if (function_exists('limpiarFlujoPerfilPorCierreInactividad')) {
            $d = limpiarFlujoPerfilPorCierreInactividad($d);
        }
        if ($phoneNumberId !== null && $phoneNumberId !== '') {
            $d['phone_number_id'] = $phoneNumberId;
        }
        return $d;
    });
}

function revertirCierreInactividad(string $id): void
{
    mutarConversacion($id, function (array $d) {
        if ((string) ($d['ultimo_turno'] ?? '') === 'cliente') {
            return $d;
        }
        if (!conversacionYaCerrada($d)) {
            return $d;
        }
        $d['estado'] = ESTADO_CONV_ESPERANDO;
        unset($d['cierre_enviado_en']);
        return $d;
    });
}

/**
 * Recorre las conversaciones y envía el aviso o el cierre por inactividad.
 * No toca chats en modo humano. No envía si el último mensaje del cliente
 * tiene más de 23,5 horas (fuera de la ventana de 24 h de WhatsApp).
 * El aviso y el cierre se persisten antes de enviarlos: cada uno va una
 * sola vez, aunque el cron corra cada 2 minutos o falle el envío a Graph
 * después de haber guardado el marcador. El marcador solo se borra cuando
 * entra un mensaje del cliente.
 *
 * @return array{avisos: int, cierres: int, omitidas: int, errores: int}
 */
function procesarConversacionesInactivas(): array
{
    $avisos = 0;
    $cierres = 0;
    $omitidas = 0;
    $errores = 0;
    $ahora = tiempoActual();
    $segAviso = minutosAvisoInactividad() * 60;
    $segCierre = minutosCierreInactividad() * 60;
    $segVentana = segundosVentanaSeguraInactividad();

    $pendientes = [];
    foreach (almacenConversaciones()->listar() as $clave => $sesion) {
        if (!is_array($sesion)) {
            continue;
        }
        $id = identificadorDeSesion($sesion, $clave);
        if ($id === '') {
            $omitidas++;
            continue;
        }
        if (!isset($pendientes[$id])) {
            $pendientes[$id] = $sesion;
            continue;
        }
        // Dos claves para la misma persona: nos quedamos con la que ya
        // tiene aviso o cierre, para no reenviar.
        $prev = $pendientes[$id];
        $prevMarca = conversacionYaCerrada($prev) || timestampAvisoInactividad($prev) !== null;
        $estaMarca = conversacionYaCerrada($sesion) || timestampAvisoInactividad($sesion) !== null;
        if (!$prevMarca && $estaMarca) {
            $pendientes[$id] = $sesion;
        } elseif ((string) $clave === $id) {
            $pendientes[$id] = array_merge($prev, $sesion);
        }
    }

    foreach ($pendientes as $id => $sesion) {
        if (($sesion['modo'] ?? '') === 'humano') {
            if (modoHumanoVencido($sesion)) {
                cerrarModoHumano($id, 'timeout');
                $sesion = almacenConversaciones()->obtener($id);
                if (!is_array($sesion) || ($sesion['modo'] ?? '') === 'humano') {
                    $omitidas++;
                    continue;
                }
            } else {
                $omitidas++;
                continue;
            }
        }

        if (conversacionYaCerrada($sesion)) {
            $omitidas++;
            continue;
        }

        $tsCliente = timestampSesion($sesion, 'ultima_mensaje_cliente');
        $tsBot = timestampSesion($sesion, 'ultima_mensaje_bot');
        if ($tsBot === null) {
            $omitidas++;
            continue;
        }
        $turno = (string) ($sesion['ultimo_turno'] ?? '');
        $clienteHabloUltimo = $turno === 'cliente'
            || ($turno !== 'bot' && $tsCliente !== null && $tsCliente > $tsBot);
        if ($clienteHabloUltimo) {
            $omitidas++;
            continue;
        }
        if ($tsCliente === null || ($ahora - $tsCliente) >= $segVentana) {
            $omitidas++;
            continue;
        }

        $phoneId = (string) ($sesion['phone_number_id'] ?? '');
        $phoneArg = $phoneId !== '' ? $phoneId : null;
        $tsAviso = timestampAvisoInactividad($sesion);
        $yaAviso = $tsAviso !== null || (string) ($sesion['estado'] ?? '') === ESTADO_CONV_ESPERANDO;

        if ($yaAviso) {
            if ($tsAviso === null) {
                $tsAviso = $tsBot;
            }
            if (($ahora - $tsAviso) < $segCierre) {
                $omitidas++;
                continue;
            }
            if (!persistirCierreInactividad($id, $phoneArg, $ahora)) {
                $errores++;
                registrarLog('error', 'No se pudo guardar el cierre por inactividad; no se envía', [
                    'identificador' => $id,
                ]);
                continue;
            }
            $envio = enviarTexto($id, textoCierreInactividad(), false, null, $phoneArg);
            if (!$envio['ok']) {
                revertirCierreInactividad($id);
                $errores++;
                registrarLog('error', 'No se pudo enviar el cierre por inactividad', [
                    'identificador' => $id,
                    'http'          => $envio['http'] ?? 0,
                    'error'         => $envio['error'] ?? null,
                ]);
                continue;
            }
            $cierres++;
            registrarLog('info', 'Conversación cerrada por inactividad', ['identificador' => $id]);
            continue;
        }

        if (($ahora - $tsBot) < $segAviso) {
            $omitidas++;
            continue;
        }

        if (!persistirAvisoInactividad($id, $phoneArg, $ahora)) {
            $errores++;
            registrarLog('error', 'No se pudo guardar el aviso de inactividad; no se envía', [
                'identificador' => $id,
            ]);
            continue;
        }
        $envio = enviarTexto($id, textoAvisoInactividad(), false, null, $phoneArg);
        if (!$envio['ok']) {
            revertirAvisoInactividad($id);
            $errores++;
            registrarLog('error', 'No se pudo enviar el aviso de inactividad', [
                'identificador' => $id,
                'http'          => $envio['http'] ?? 0,
                'error'         => $envio['error'] ?? null,
            ]);
            continue;
        }
        registrarActividadBot($id, $phoneArg);
        $avisos++;
        registrarLog('info', 'Aviso de inactividad enviado', ['identificador' => $id]);
    }

    return [
        'avisos'    => $avisos,
        'cierres'   => $cierres,
        'omitidas'  => $omitidas,
        'errores'   => $errores,
    ];
}

/**
 * Autorización del script de cron: en CLI siempre se permite;
 * por HTTP hace falta ?clave=ADMIN_CLAVE (hash_equals).
 */
function autorizarEjecucionInactividad(string $clave, ?bool $esCli = null): bool
{
    if ($esCli === null) {
        $esCli = (PHP_SAPI === 'cli');
    }
    if ($esCli) {
        return true;
    }
    $esperada = envValor('ADMIN_CLAVE');
    if ($esperada === '' || $clave === '') {
        return false;
    }
    return hash_equals($esperada, $clave);
}

// Ganchos del chat del CRM (módulo opcional; inactivo si CRM_HABILITADO=0).
// Si la carpeta crm/ no está en el servidor (subida a medias), el bot sigue
// funcionando con ganchos vacíos en lugar de fallar.
if (is_file(__DIR__ . '/crm/hooks.php')) {
    require_once __DIR__ . '/crm/hooks.php';
} elseif (!function_exists('crmHabilitado')) {
    function crmHabilitado(): bool { return false; }
    function crmHistorialBot(string $telefono, string $direccion, string $texto, ?string $wamid = null, string $tipo = 'text'): void {}
    function crmHistorialPerfilOmitido(string $telefono, string $textoEntrante, bool $eraLaOpcion, ?string $wamidEntrante = null): void {}
    function crmAbrirConversacionPendiente(string $telefono, string $nombre = ''): ?int { return null; }
    function crmGuardarEntranteHumano(string $telefono, string $nombre, string $texto, string $tipo = 'text', ?string $wamid = null): ?int { return null; }
    function crmClienteTieneConversacionAbierta(string $telefono): bool { return false; }
    function crmAlCerrarModoHumano(string $telefono, string $motivo = 'cliente'): bool { return false; }
    function crmActualizarEstadosEntrega(array $estados): int { return 0; }
    function crmWamidDeEnvio(array $resultado): ?string { return null; }
}
