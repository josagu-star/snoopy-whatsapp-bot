<?php
/**
 * Capa de datos del chat del CRM (módulo opcional, CRM_HABILITADO=1).
 *
 * Una sola interfaz (RepositorioCrm) y tres implementaciones:
 *
 *   pdo     (por defecto) PDO + pdo_sqlsrv contra SQL Server. Usa las tablas
 *           de crm/esquema.sql (o los nombres de CRM_BD_ESQUEMA,
 *           CRM_TABLA_CONVERSACIONES y CRM_TABLA_MENSAJES). Credenciales en .env:
 *             CRM_BD_DSN=sqlsrv:Server=127.0.0.1,1433;Database=MiCRM;Encrypt=yes;TrustServerCertificate=yes
 *             CRM_BD_USUARIO=...
 *             CRM_BD_CLAVE=...
 *             CRM_BD_ESQUEMA=dbo
 *             CRM_TABLA_CONVERSACIONES=wa_conversaciones
 *             CRM_TABLA_MENSAJES=wa_mensajes
 *           Los modos http y archivo no usan esos nombres de tabla.
 *   http    Alternativa: en vez de abrir SQL Server desde este PHP, el bot llama
 *           a la API HTTP de tu propio CRM (un solo endpoint, ver README):
 *             CRM_BD_TIPO=http
 *             CRM_HTTP_URL=https://crm.tudominio.com/api/whatsapp/repositorio
 *             CRM_HTTP_TOKEN=...
 *   archivo Solo para pruebas y demos: guarda todo en data/crm_demo.json
 *           (crm/bd_archivo.php). No usar en producción.
 *
 * Fechas: siempre texto 'Y-m-d H:i:s' en UTC.
 * Un error de BD nunca debe romper al bot: crm/hooks.php atrapa las
 * excepciones y las manda a logs/whatsapp.log.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/../config.php';

const CRM_ESTADO_PENDIENTE = 'pendiente';
const CRM_ESTADO_EN_ATENCION = 'en_atencion';
const CRM_ESTADO_CERRADA = 'cerrada';

interface RepositorioCrm
{
    /** @return array<string, mixed>|null */
    public function obtenerConversacion(int $id): ?array;

    /** Conversación pendiente o en atención de ese cliente (solo puede haber una). */
    public function obtenerConversacionAbierta(string $waId): ?array;

    /** Crea una conversación en estado pendiente y devuelve su id. */
    public function crearConversacion(string $waId, string $nombre, string $ahora): int;

    /**
     * @param string|null $estado pendiente | en_atencion | cerrada | abiertas | null (todas)
     * @return list<array<string, mixed>> más recientes primero
     */
    public function listarConversaciones(?string $estado, int $limite): array;

    /**
     * Asigna la conversación a un asesor. Es atómico: si otro asesor ya la
     * tomó, no la pisa.
     *
     * @return array{ok: bool, motivo?: string}  motivo: no_existe | cerrada | tomada_por_otro
     */
    public function tomarConversacion(int $id, string $asesorId, string $asesorNombre, string $ahora): array;

    public function cerrarConversacion(int $id, string $cerradaPor, string $ahora): bool;

    /**
     * Guarda un mensaje y actualiza la conversación (ultimo_mensaje, fechas).
     *
     * @param array{direccion: string, autor: string, texto: string, tipo?: string, wamid?: string|null,
     *              estado_entrega?: string|null, asesor_id?: string|null, fecha: string} $mensaje
     * @return int id del mensaje (si el wamid ya existía, el id existente)
     */
    public function agregarMensaje(int $conversacionId, array $mensaje): int;

    /** @return list<array<string, mixed>> mensajes con id > $desdeId, del más viejo al más nuevo */
    public function listarMensajes(int $conversacionId, int $desdeId, int $limite): array;

    public function obtenerMensajePorWamid(string $wamid): ?array;

    /** @return bool true si se actualizó */
    public function actualizarEstadoEntrega(string $wamid, string $estado, ?string $error): bool;
}

/**
 * Orden de los estados de entrega: nunca se retrocede (llega "delivered"
 * después de "read" y se ignora). "fallido" solo aplica si aún no fue
 * entregado.
 */
function crmEstadoEntregaAplica(?string $anterior, string $nuevo): bool
{
    $orden = ['enviado' => 1, 'entregado' => 2, 'leido' => 3];
    if ($anterior === null || $anterior === '') {
        return true;
    }
    if ($nuevo === 'fallido') {
        return $anterior === 'enviado';
    }
    if (!isset($orden[$nuevo])) {
        return false;
    }
    if ($anterior === 'fallido') {
        return true;
    }
    return ($orden[$anterior] ?? 0) < $orden[$nuevo];
}

/** Traduce el status de Meta (sent/delivered/read/failed) al texto de la BD. */
function crmEstadoEntregaDesdeMeta(string $status): ?string
{
    $mapa = ['sent' => 'enviado', 'delivered' => 'entregado', 'read' => 'leido', 'failed' => 'fallido'];
    return $mapa[strtolower($status)] ?? null;
}

function crmVistaPrevia(string $texto): string
{
    $texto = trim(preg_replace('/\s+/u', ' ', $texto) ?? $texto);
    if (function_exists('mb_substr')) {
        return mb_substr($texto, 0, 200, 'UTF-8');
    }
    return substr($texto, 0, 200);
}

/**
 * Identificador de esquema o tabla leído del .env.
 * Solo se acepta /^[A-Za-z_][A-Za-z0-9_]{0,127}$/. Si no cumple, se escribe
 * un error en el log y se lanza RuntimeException: nunca se concatena un
 * nombre no validado a una consulta. Un valor vacío usa el valor por defecto.
 */
function crmIdentificadorSql(string $clave, string $porDefecto): string
{
    $valor = trim(envValor($clave, $porDefecto));
    if ($valor === '') {
        $valor = $porDefecto;
    }
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $valor) !== 1) {
        $vista = preg_replace('/[^A-Za-z0-9_.\-]/', '?', $valor) ?? '?';
        if (strlen($vista) > 80) {
            $vista = substr($vista, 0, 80) . '...';
        }
        registrarLog(
            'error',
            "CRM: {$clave} no es un identificador válido (valor rechazado: {$vista}). "
            . 'Use solo letras, números y guion bajo, máximo 128 caracteres, empezando por letra o _.'
        );
        throw new RuntimeException("CRM: {$clave} no es un identificador válido; no se usará ese valor.");
    }
    return $valor;
}

/**
 * Nombre calificado [esquema].[tabla] para las consultas de CRM_BD_TIPO=pdo.
 * Los modos http y archivo no consultan estas variables.
 */
function crmTablaCalificada(string $claveTabla, string $porDefectoTabla): string
{
    $esquema = crmIdentificadorSql('CRM_BD_ESQUEMA', 'dbo');
    $tabla = crmIdentificadorSql($claveTabla, $porDefectoTabla);
    return '[' . $esquema . '].[' . $tabla . ']';
}

/**
 * PDO + pdo_sqlsrv (SQL Server). Acepta cualquier objeto PDO ya conectado,
 * así se puede probar con un PDO falso.
 */
class RepositorioCrmPdo implements RepositorioCrm
{
    /** @var \PDO */
    private $pdo;

    /** @var string [esquema].[tabla] ya validado */
    private $tablaConversaciones;

    /** @var string [esquema].[tabla] ya validado */
    private $tablaMensajes;

    /** @param \PDO $pdo */
    public function __construct($pdo)
    {
        $this->pdo = $pdo;
        $this->tablaConversaciones = crmTablaCalificada('CRM_TABLA_CONVERSACIONES', 'wa_conversaciones');
        $this->tablaMensajes = crmTablaCalificada('CRM_TABLA_MENSAJES', 'wa_mensajes');
    }

    /**
     * Abre la conexión con CRM_BD_DSN / CRM_BD_USUARIO / CRM_BD_CLAVE.
     */
    public static function desdeEnv(): self
    {
        $dsn = envValor('CRM_BD_DSN');
        if ($dsn === '') {
            throw new RuntimeException('Falta CRM_BD_DSN en .env');
        }
        if (!extension_loaded('pdo_sqlsrv') && strpos($dsn, 'sqlsrv:') === 0) {
            throw new RuntimeException('Falta la extensión pdo_sqlsrv (ver README, sección Chat del CRM)');
        }
        $pdo = new PDO($dsn, envValor('CRM_BD_USUARIO'), envValor('CRM_BD_CLAVE'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        return new self($pdo);
    }

    /**
     * @param array<int|string, mixed> $params enteros se envían como INT
     * @return \PDOStatement
     */
    private function ejecutar(string $sql, array $params = [])
    {
        $st = $this->pdo->prepare($sql);
        $i = 1;
        foreach ($params as $valor) {
            if (is_int($valor)) {
                $st->bindValue($i, $valor, PDO::PARAM_INT);
            } elseif ($valor === null) {
                $st->bindValue($i, null, PDO::PARAM_NULL);
            } else {
                $st->bindValue($i, (string) $valor, PDO::PARAM_STR);
            }
            $i++;
        }
        $st->execute();
        return $st;
    }

    /**
     * @param array<string, mixed>|false|null $fila
     * @return array<string, mixed>|null
     */
    private function normalizar($fila): ?array
    {
        if (!is_array($fila)) {
            return null;
        }
        foreach ($fila as $k => $v) {
            if ($v instanceof DateTimeInterface) {
                // Siempre UTC, aunque el driver entregue la fecha en otra zona.
                $fila[$k] = (new DateTimeImmutable('@' . $v->getTimestamp()))->format('Y-m-d H:i:s');
            } elseif ($v !== null && in_array($k, ['id', 'conversacion_id'], true)) {
                $fila[$k] = (int) $v;
            }
        }
        return $fila;
    }

    private const COLUMNAS_CONV = 'id, wa_id, nombre, estado, asesor_id, asesor_nombre, creada, actualizada, tomada_en, '
        . 'cerrada_en, cerrada_por, ultimo_mensaje, ultimo_mensaje_fecha, ultimo_entrante_fecha';

    public function obtenerConversacion(int $id): ?array
    {
        $st = $this->ejecutar('SELECT ' . self::COLUMNAS_CONV . ' FROM ' . $this->tablaConversaciones . ' WHERE id = ?', [$id]);
        return $this->normalizar($st->fetch(PDO::FETCH_ASSOC));
    }

    public function obtenerConversacionAbierta(string $waId): ?array
    {
        $st = $this->ejecutar(
            'SELECT TOP (1) ' . self::COLUMNAS_CONV . ' FROM ' . $this->tablaConversaciones . " WHERE wa_id = ? AND estado IN ('pendiente', 'en_atencion') ORDER BY id DESC",
            [$waId]
        );
        return $this->normalizar($st->fetch(PDO::FETCH_ASSOC));
    }

    public function crearConversacion(string $waId, string $nombre, string $ahora): int
    {
        try {
            $st = $this->ejecutar(
                'INSERT INTO ' . $this->tablaConversaciones . ' (wa_id, nombre, estado, creada, actualizada) '
                . "OUTPUT INSERTED.id VALUES (?, ?, 'pendiente', ?, ?)",
                [$waId, $nombre !== '' ? $nombre : null, $ahora, $ahora]
            );
            return (int) $st->fetchColumn();
        } catch (PDOException $e) {
            // Carrera: otro proceso la creó justo antes (índice único de abiertas).
            $abierta = $this->obtenerConversacionAbierta($waId);
            if ($abierta !== null) {
                return (int) $abierta['id'];
            }
            throw $e;
        }
    }

    public function listarConversaciones(?string $estado, int $limite): array
    {
        $limite = max(1, min(500, $limite));
        $donde = '';
        $params = [];
        if ($estado === 'abiertas') {
            $donde = " WHERE estado IN ('pendiente', 'en_atencion')";
        } elseif ($estado !== null && $estado !== '') {
            $donde = ' WHERE estado = ?';
            $params[] = $estado;
        }
        $st = $this->ejecutar(
            'SELECT TOP (' . $limite . ') ' . self::COLUMNAS_CONV . ' FROM ' . $this->tablaConversaciones . $donde
            . ' ORDER BY actualizada DESC, id DESC',
            $params
        );
        $filas = [];
        while (($fila = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
            $filas[] = $this->normalizar($fila);
        }
        return $filas;
    }

    public function tomarConversacion(int $id, string $asesorId, string $asesorNombre, string $ahora): array
    {
        $st = $this->ejecutar(
            'UPDATE ' . $this->tablaConversaciones . " SET estado = 'en_atencion', asesor_id = ?, asesor_nombre = ?, "
            . 'tomada_en = COALESCE(tomada_en, ?), actualizada = ? '
            . "WHERE id = ? AND (estado = 'pendiente' OR (estado = 'en_atencion' AND asesor_id = ?))",
            [$asesorId, $asesorNombre !== '' ? $asesorNombre : null, $ahora, $ahora, $id, $asesorId]
        );
        if ($st->rowCount() > 0) {
            return ['ok' => true];
        }
        $conv = $this->obtenerConversacion($id);
        if ($conv === null) {
            return ['ok' => false, 'motivo' => 'no_existe'];
        }
        if (($conv['estado'] ?? '') === CRM_ESTADO_CERRADA) {
            return ['ok' => false, 'motivo' => 'cerrada'];
        }
        return ['ok' => false, 'motivo' => 'tomada_por_otro'];
    }

    public function cerrarConversacion(int $id, string $cerradaPor, string $ahora): bool
    {
        // OUTPUT INSERTED.id: en pdo_sqlsrv rowCount() de un UPDATE suele ser 0/-1
        // aunque sí se cerró. Solo devuelve true si esta petición ganó el cierre.
        $st = $this->ejecutar(
            'UPDATE ' . $this->tablaConversaciones . " SET estado = 'cerrada', cerrada_en = ?, cerrada_por = ?, actualizada = ? "
            . "OUTPUT INSERTED.id WHERE id = ? AND estado <> 'cerrada'",
            [$ahora, $cerradaPor, $ahora, $id]
        );
        $salida = $st->fetchColumn();
        return $salida !== false && $salida !== null && (int) $salida > 0;
    }

    public function agregarMensaje(int $conversacionId, array $mensaje): int
    {
        $wamid = isset($mensaje['wamid']) && $mensaje['wamid'] !== '' ? (string) $mensaje['wamid'] : null;
        if ($wamid !== null) {
            $existente = $this->obtenerMensajePorWamid($wamid);
            if ($existente !== null) {
                return (int) $existente['id'];
            }
        }
        $texto = (string) $mensaje['texto'];
        $fecha = (string) $mensaje['fecha'];
        $entrante = $mensaje['direccion'] === 'entrante';

        $this->pdo->beginTransaction();
        try {
            $st = $this->ejecutar(
                'INSERT INTO ' . $this->tablaMensajes . ' (conversacion_id, direccion, autor, texto, tipo, wamid, estado_entrega, asesor_id, fecha) '
                . 'OUTPUT INSERTED.id VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $conversacionId,
                    $mensaje['direccion'],
                    $mensaje['autor'],
                    $texto,
                    $mensaje['tipo'] ?? 'text',
                    $wamid,
                    $mensaje['estado_entrega'] ?? null,
                    $mensaje['asesor_id'] ?? null,
                    $fecha,
                ]
            );
            $id = (int) $st->fetchColumn();
            $this->ejecutar(
                'UPDATE ' . $this->tablaConversaciones . ' SET ultimo_mensaje = ?, ultimo_mensaje_fecha = ?, actualizada = ?'
                . ($entrante ? ', ultimo_entrante_fecha = ?' : '') . ' WHERE id = ?',
                array_merge([crmVistaPrevia($texto), $fecha, $fecha], $entrante ? [$fecha] : [], [$conversacionId])
            );
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function listarMensajes(int $conversacionId, int $desdeId, int $limite): array
    {
        $limite = max(1, min(500, $limite));
        $st = $this->ejecutar(
            'SELECT TOP (' . $limite . ') id, conversacion_id, direccion, autor, texto, tipo, wamid, estado_entrega, '
            . 'error_entrega, asesor_id, fecha FROM ' . $this->tablaMensajes . ' WHERE conversacion_id = ? AND id > ? ORDER BY id ASC',
            [$conversacionId, $desdeId]
        );
        $filas = [];
        while (($fila = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
            $filas[] = $this->normalizar($fila);
        }
        return $filas;
    }

    public function obtenerMensajePorWamid(string $wamid): ?array
    {
        $st = $this->ejecutar(
            'SELECT TOP (1) id, conversacion_id, direccion, autor, texto, tipo, wamid, estado_entrega, error_entrega, asesor_id, fecha '
            . 'FROM ' . $this->tablaMensajes . ' WHERE wamid = ?',
            [$wamid]
        );
        return $this->normalizar($st->fetch(PDO::FETCH_ASSOC));
    }

    public function actualizarEstadoEntrega(string $wamid, string $estado, ?string $error): bool
    {
        $msg = $this->obtenerMensajePorWamid($wamid);
        if ($msg === null || ($msg['direccion'] ?? '') !== 'saliente') {
            return false;
        }
        if (!crmEstadoEntregaAplica($msg['estado_entrega'] ?? null, $estado)) {
            return false;
        }
        $st = $this->ejecutar(
            'UPDATE ' . $this->tablaMensajes . ' SET estado_entrega = ?, error_entrega = ? WHERE wamid = ?',
            [$estado, $error !== null ? substr($error, 0, 300) : null, $wamid]
        );
        return $st->rowCount() > 0;
    }
}

/**
 * Adaptador HTTP: el bot llama a TU API del CRM en lugar de abrir SQL Server.
 * Contrato (un solo endpoint, POST JSON, Authorization: Bearer CRM_HTTP_TOKEN):
 *
 *   petición:  {"op": "obtenerConversacionAbierta", "args": ["573001112233"]}
 *   respuesta: {"ok": true, "datos": <lo que devuelve esa operación>}
 *              {"ok": false, "error": "texto"}
 *
 * Las operaciones y sus argumentos son los métodos de RepositorioCrm, en
 * el mismo orden. Detalle y ejemplo de CRM en PHP: README, "Alternativa sin PDO".
 */
class RepositorioCrmHttp implements RepositorioCrm
{
    /** @var string */
    private $url;
    /** @var string */
    private $token;

    public function __construct(string $url, string $token)
    {
        $this->url = $url;
        $this->token = $token;
    }

    public static function desdeEnv(): self
    {
        $url = envValor('CRM_HTTP_URL');
        if ($url === '') {
            throw new RuntimeException('Falta CRM_HTTP_URL en .env');
        }
        return new self($url, envValor('CRM_HTTP_TOKEN'));
    }

    /**
     * @param list<mixed> $args
     * @return mixed
     */
    private function llamar(string $op, array $args)
    {
        $cuerpo = json_encode(['op' => $op, 'args' => $args], JSON_UNESCAPED_UNICODE);

        if (isset($GLOBALS['crm_http_falso']) && is_callable($GLOBALS['crm_http_falso'])) {
            $texto = call_user_func($GLOBALS['crm_http_falso'], $this->url, (string) $cuerpo, $this->token);
            $http = 200;
        } else {
            $cabeceras = ['Content-Type: application/json'];
            if ($this->token !== '') {
                $cabeceras[] = 'Authorization: Bearer ' . $this->token;
            }
            $ch = curl_init($this->url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => $cabeceras,
                CURLOPT_POSTFIELDS     => $cuerpo,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            $texto = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errorCurl = curl_error($ch);
            curl_close($ch);
            if ($texto === false) {
                throw new RuntimeException('CRM HTTP: ' . $errorCurl);
            }
        }

        $json = json_decode((string) $texto, true);
        if ($http < 200 || $http >= 300 || !is_array($json) || empty($json['ok'])) {
            $msg = is_array($json) && isset($json['error']) ? (string) $json['error'] : 'HTTP ' . $http;
            throw new RuntimeException('CRM HTTP ' . $op . ': ' . $msg);
        }
        return $json['datos'] ?? null;
    }

    public function obtenerConversacion(int $id): ?array
    {
        $r = $this->llamar(__FUNCTION__, [$id]);
        return is_array($r) ? $r : null;
    }

    public function obtenerConversacionAbierta(string $waId): ?array
    {
        $r = $this->llamar(__FUNCTION__, [$waId]);
        return is_array($r) ? $r : null;
    }

    public function crearConversacion(string $waId, string $nombre, string $ahora): int
    {
        return (int) $this->llamar(__FUNCTION__, [$waId, $nombre, $ahora]);
    }

    public function listarConversaciones(?string $estado, int $limite): array
    {
        $r = $this->llamar(__FUNCTION__, [$estado, $limite]);
        return is_array($r) ? array_values($r) : [];
    }

    public function tomarConversacion(int $id, string $asesorId, string $asesorNombre, string $ahora): array
    {
        $r = $this->llamar(__FUNCTION__, [$id, $asesorId, $asesorNombre, $ahora]);
        return is_array($r) ? $r : ['ok' => false, 'motivo' => 'respuesta_invalida'];
    }

    public function cerrarConversacion(int $id, string $cerradaPor, string $ahora): bool
    {
        return (bool) $this->llamar(__FUNCTION__, [$id, $cerradaPor, $ahora]);
    }

    public function agregarMensaje(int $conversacionId, array $mensaje): int
    {
        return (int) $this->llamar(__FUNCTION__, [$conversacionId, $mensaje]);
    }

    public function listarMensajes(int $conversacionId, int $desdeId, int $limite): array
    {
        $r = $this->llamar(__FUNCTION__, [$conversacionId, $desdeId, $limite]);
        return is_array($r) ? array_values($r) : [];
    }

    public function obtenerMensajePorWamid(string $wamid): ?array
    {
        $r = $this->llamar(__FUNCTION__, [$wamid]);
        return is_array($r) ? $r : null;
    }

    public function actualizarEstadoEntrega(string $wamid, string $estado, ?string $error): bool
    {
        return (bool) $this->llamar(__FUNCTION__, [$wamid, $estado, $error]);
    }
}

/**
 * Repositorio activo según CRM_BD_TIPO (pdo | http | archivo).
 * En pruebas se puede forzar uno con $forzar; $reiniciar lo olvida.
 */
function crmRepositorio(?RepositorioCrm $forzar = null, bool $reiniciar = false): RepositorioCrm
{
    static $repo = null;
    if ($forzar !== null) {
        $repo = $forzar;
        return $repo;
    }
    if ($reiniciar) {
        $repo = null;
    }
    if ($repo !== null) {
        return $repo;
    }
    $tipo = strtolower(envValor('CRM_BD_TIPO', 'pdo'));
    if ($tipo === 'http') {
        $repo = RepositorioCrmHttp::desdeEnv();
    } elseif ($tipo === 'archivo') {
        require_once __DIR__ . '/bd_archivo.php';
        $repo = new RepositorioCrmArchivo(rutaCarpetaDatosCrm() . '/crm_demo.json');
    } else {
        $repo = RepositorioCrmPdo::desdeEnv();
    }
    return $repo;
}

function rutaCarpetaDatosCrm(): string
{
    $dir = envValor('DATA_DIR');
    return $dir !== '' ? rtrim($dir, '/\\') : dirname(__DIR__) . '/data';
}
