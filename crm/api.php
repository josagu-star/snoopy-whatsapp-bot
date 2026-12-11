<?php
/**
 * API JSON del chat del CRM (para el panel de los asesores).
 *
 * Los archivos de crm/api/ son solo la puerta de entrada; la lógica está acá
 * en crmApiManejar(), que además se prueba sin servidor web.
 *
 * Seguridad:
 *   - Todas las rutas exigen  Authorization: Bearer <CRM_API_TOKEN>  (hash_equals).
 *   - Sin CRM_API_TOKEN en el .env la API responde 503: nunca queda abierta.
 *   - Con CRM_HABILITADO=0 responde 404.
 *   - Este token es de servidor a servidor: NO lo pongas en JavaScript del
 *     navegador. El panel de ejemplo llama a través de un proxy en PHP.
 *   - Usa siempre HTTPS.
 *
 * Rutas (todas devuelven JSON; los errores traen "error" y "mensaje"):
 *   GET  conversaciones.php?estado=abiertas|pendiente|en_atencion|cerrada|todas&limite=50
 *   GET  mensajes.php?conversacion_id=12&desde_id=0
 *   POST tomar.php    {"conversacion_id":12,"asesor_id":"7","asesor_nombre":"Laura"}
 *   POST enviar.php   {"conversacion_id":12,"asesor_id":"7","texto":"Hola, ¿en qué te ayudo?"}
 *   POST cerrar.php   {"conversacion_id":12,"asesor_id":"7","despedida":true}
 *   GET  plantillas.php?idioma=es&categoria=UTILITY&refrescar=1
 *        Plantillas APPROVED de la WABA (necesita WA_WABA_ID y el permiso
 *        whatsapp_business_management del token). Caché de 10 min en data/.
 *        Errores: 503 falta_waba_id, 502 meta_error.
 *   POST enviar_plantilla.php
 *        {"conversacion_id":12 | "wa_id":"573001112233","asesor_id":"7","asesor_nombre":"Laura",
 *         "plantilla":"seguimiento","idioma":"es","variables":["Ana"],
 *         "variables_encabezado":[],"idempotencia":"abc12345"}
 *        Escribe con una plantilla aprobada cuando la ventana de 24 h está cerrada (no la valida).
 *        Pendiente → la toma el asesor; en_atencion → solo ese asesor (403 otro_asesor);
 *        cerrada o solo wa_id → conversación NUEVA en_atencion y modo humano (la respuesta del
 *        cliente le llega al asesor). Errores: 400 datos_invalidos / plantilla_invalida,
 *        404 no_existe, 403 otro_asesor, 502 whatsapp_rechazo (codigo_meta).
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../whatsapp.php';
require_once __DIR__ . '/../conversaciones.php';
require_once __DIR__ . '/bd.php';

const CRM_API_ACCIONES_GET = ['conversaciones', 'mensajes', 'plantillas'];
const CRM_API_ACCIONES_POST = ['tomar', 'enviar', 'enviar_plantilla', 'cerrar'];

/**
 * @return array{http: int, body: array<string, mixed>}
 */
function crmApiRespuesta(int $http, array $cuerpo): array
{
    return ['http' => $http, 'body' => $cuerpo];
}

/**
 * @return array{http: int, body: array<string, mixed>}
 */
function crmApiError(int $http, string $codigo, string $mensaje, array $extra = []): array
{
    return crmApiRespuesta($http, array_merge(['ok' => false, 'error' => $codigo, 'mensaje' => $mensaje], $extra));
}

/**
 * Convierte una fecha de SQL Server / PDO / texto a timestamp UNIX (UTC).
 * Tolera DateTime, datetime2 con 7 decimales ('2026-12-07 18:41:00.0000000')
 * e ISO 8601. Si no trae zona, se asume UTC.
 *
 * @param mixed $fecha
 */
function crmParsearFechaUtc($fecha): ?int
{
    if ($fecha === null || $fecha === false || $fecha === '') {
        return null;
    }
    if ($fecha instanceof DateTimeInterface) {
        return $fecha->getTimestamp();
    }
    if (is_int($fecha) || is_float($fecha)) {
        $n = (int) $fecha;
        if ($n > 100000000000) {
            $n = (int) floor($n / 1000);
        }
        return $n > 0 ? $n : null;
    }
    if (!is_scalar($fecha)) {
        return null;
    }
    $s = trim((string) $fecha);
    if ($s === '') {
        return null;
    }
    if (is_numeric($s) && !preg_match('/^\d{4}-/', $s)) {
        $n = (int) $s;
        if ($n > 100000000000) {
            $n = (int) floor($n / 1000);
        }
        return $n > 0 ? $n : null;
    }
    $s = preg_replace('/(\.\d{6})\d+/', '$1', $s);
    if (!is_string($s) || $s === '') {
        return null;
    }
    if (!preg_match('/(?:Z|[+\-]\d{2}:?\d{2}|GMT|UTC)\s*$/i', $s)) {
        $s .= ' UTC';
    }
    $ts = strtotime($s);
    return $ts === false ? null : $ts;
}

/** '2026-12-04 21:24:00' (UTC) → '2026-12-04T21:24:00Z' */
function crmFechaIso($fecha): ?string
{
    $ts = crmParsearFechaUtc($fecha);
    return $ts === null ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
}

/** Cuándo se cierra la ventana de 24 h (timestamp UNIX) o null si no hay dato usable. */
function crmVentanaCierraTs(array $conv): ?int
{
    $ts = crmParsearFechaUtc($conv['ultimo_entrante_fecha'] ?? null);
    return $ts === null ? null : $ts + 24 * 3600;
}

function crmVentanaAbierta(array $conv): bool
{
    $cierra = crmVentanaCierraTs($conv);
    // Sin fecha del último entrante no bloqueamos: Meta responde 131047
    // si la ventana sí está cerrada, y crmApiEnviar ya traduce ese error.
    if ($cierra === null) {
        return true;
    }
    return tiempoActual() < $cierra;
}

/** @return array<string, mixed> */
function crmApiConversacionSalida(array $c): array
{
    $cierra = crmVentanaCierraTs($c);
    return [
        'id'                   => (int) $c['id'],
        'wa_id'                => $c['wa_id'],
        'nombre'               => $c['nombre'] ?? null,
        'estado'               => $c['estado'],
        'asesor_id'            => $c['asesor_id'] ?? null,
        'asesor_nombre'        => $c['asesor_nombre'] ?? null,
        'creada'               => crmFechaIso($c['creada'] ?? null),
        'actualizada'          => crmFechaIso($c['actualizada'] ?? null),
        'tomada_en'            => crmFechaIso($c['tomada_en'] ?? null),
        'cerrada_en'           => crmFechaIso($c['cerrada_en'] ?? null),
        'cerrada_por'          => $c['cerrada_por'] ?? null,
        'ultimo_mensaje'       => $c['ultimo_mensaje'] ?? null,
        'ultimo_mensaje_fecha' => crmFechaIso($c['ultimo_mensaje_fecha'] ?? null),
        'ventana_24h_abierta'  => crmVentanaAbierta($c),
        'ventana_cierra_en'    => $cierra !== null ? gmdate('Y-m-d\TH:i:s\Z', $cierra) : null,
    ];
}

/** @return array<string, mixed> */
function crmApiMensajeSalida(array $m): array
{
    return [
        'id'             => (int) $m['id'],
        'direccion'      => $m['direccion'],
        'autor'          => $m['autor'],
        'texto'          => $m['texto'],
        'tipo'           => $m['tipo'],
        'wamid'          => $m['wamid'] ?? null,
        'estado_entrega' => $m['estado_entrega'] ?? null,
        'error_entrega'  => $m['error_entrega'] ?? null,
        'asesor_id'      => $m['asesor_id'] ?? null,
        'fecha'          => crmFechaIso($m['fecha'] ?? null),
    ];
}

/**
 * Lee el Bearer token de la petición. Apache a veces no pasa la cabecera
 * Authorization a PHP; crm/api/.htaccess lo corrige.
 */
function crmApiCabeceraAuthorization(): string
{
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
        if (!empty($_SERVER[$k])) {
            return (string) $_SERVER[$k];
        }
    }
    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $nombre => $valor) {
            if (strtolower((string) $nombre) === 'authorization') {
                return (string) $valor;
            }
        }
    }
    return '';
}

/**
 * @return array{http: int, body: array<string, mixed>}|null null si el token es válido
 */
function crmApiAutenticar(string $cabeceraAuthorization): ?array
{
    $esperado = envValor('CRM_API_TOKEN');
    if ($esperado === '') {
        registrarLog('error', 'CRM API: falta CRM_API_TOKEN en .env; se rechaza todo');
        return crmApiError(503, 'api_sin_token', 'La API no está configurada (falta CRM_API_TOKEN).');
    }
    $recibido = '';
    if (preg_match('/^Bearer\s+(.+)$/i', trim($cabeceraAuthorization), $m)) {
        $recibido = trim($m[1]);
    }
    if ($recibido === '' || !hash_equals($esperado, $recibido)) {
        registrarLog('warning', 'CRM API: token ausente o inválido');
        return crmApiError(401, 'no_autorizado', 'Falta el token o no es válido.');
    }
    return null;
}

/**
 * Despachador. $query = $_GET, $cuerpo = JSON o formulario ya decodificado.
 *
 * @param array<string, mixed> $query
 * @param array<string, mixed> $cuerpo
 * @return array{http: int, body: array<string, mixed>}
 */
function crmApiManejar(string $accion, string $metodo, array $query, array $cuerpo, string $cabeceraAuthorization): array
{
    if (!crmHabilitado()) {
        return crmApiError(404, 'modulo_desactivado', 'El chat del CRM está desactivado (CRM_HABILITADO=0).');
    }
    $fallo = crmApiAutenticar($cabeceraAuthorization);
    if ($fallo !== null) {
        return $fallo;
    }

    $metodo = strtoupper($metodo);
    $esGet = in_array($accion, CRM_API_ACCIONES_GET, true);
    $esPost = in_array($accion, CRM_API_ACCIONES_POST, true);
    if (!$esGet && !$esPost) {
        return crmApiError(404, 'ruta_desconocida', 'Ruta desconocida.');
    }
    if (($esGet && $metodo !== 'GET') || ($esPost && $metodo !== 'POST')) {
        return crmApiError(405, 'metodo_no_permitido', 'Usa ' . ($esGet ? 'GET' : 'POST') . ' en esta ruta.');
    }

    try {
        switch ($accion) {
            case 'conversaciones':
                return crmApiListarConversaciones($query);
            case 'mensajes':
                return crmApiListarMensajes($query);
            case 'tomar':
                return crmApiTomar($cuerpo);
            case 'enviar':
                return crmApiEnviar($cuerpo);
            case 'plantillas':
                return crmApiListarPlantillas($query);
            case 'enviar_plantilla':
                return crmApiEnviarPlantilla($cuerpo);
            default:
                return crmApiCerrar($cuerpo);
        }
    } catch (Throwable $e) {
        // El detalle va al log; al cliente solo un mensaje genérico (sin credenciales ni SQL).
        registrarLog('error', 'CRM API: error en ' . $accion, ['error' => $e->getMessage()]);
        return crmApiError(500, 'error_interno', 'No se pudo completar la operación. Revisa logs/whatsapp.log.');
    }
}

/**
 * @param array<string, mixed> $query
 */
function crmApiListarConversaciones(array $query): array
{
    $estado = strtolower(trim((string) ($query['estado'] ?? 'abiertas')));
    if ($estado === 'todas' || $estado === '') {
        $estado = null;
    } elseif (!in_array($estado, ['abiertas', 'pendiente', 'en_atencion', 'cerrada'], true)) {
        return crmApiError(400, 'estado_invalido', 'estado debe ser abiertas, pendiente, en_atencion, cerrada o todas.');
    }
    $limite = (int) ($query['limite'] ?? 50);
    $filas = crmRepositorio()->listarConversaciones($estado, $limite > 0 ? $limite : 50);
    return crmApiRespuesta(200, [
        'ok'             => true,
        'conversaciones' => array_map('crmApiConversacionSalida', $filas),
    ]);
}

/**
 * @param array<string, mixed> $query
 */
function crmApiListarMensajes(array $query): array
{
    $id = (int) ($query['conversacion_id'] ?? 0);
    if ($id <= 0) {
        return crmApiError(400, 'falta_conversacion_id', 'Falta conversacion_id.');
    }
    $repo = crmRepositorio();
    $conv = $repo->obtenerConversacion($id);
    if ($conv === null) {
        return crmApiError(404, 'no_existe', 'La conversación no existe.');
    }
    $desde = max(0, (int) ($query['desde_id'] ?? 0));
    $limite = (int) ($query['limite'] ?? 200);
    $mensajes = $repo->listarMensajes($id, $desde, $limite > 0 ? $limite : 200);
    $ultimo = $desde;
    foreach ($mensajes as $m) {
        $ultimo = max($ultimo, (int) $m['id']);
    }
    // El polling no vuelve a traer mensajes con id <= desde_id, así que
    // enviamos sus estados de entrega para actualizar las palomitas en el panel
    // sin volver a pintarlos.
    $estados = [];
    if ($desde > 0) {
        foreach ($repo->listarMensajes($id, 0, 500) as $m) {
            if ((int) $m['id'] <= $desde && ($m['estado_entrega'] ?? '') !== '') {
                $estados[] = [
                    'id'             => (int) $m['id'],
                    'estado_entrega' => $m['estado_entrega'],
                    'error_entrega'  => $m['error_entrega'] ?? null,
                ];
            }
        }
    }
    return crmApiRespuesta(200, [
        'ok'              => true,
        'conversacion'    => crmApiConversacionSalida($conv),
        'mensajes'        => array_map('crmApiMensajeSalida', $mensajes),
        // Úsalo como desde_id en la siguiente consulta (polling).
        'ultimo_id'       => $ultimo,
        'estados_entrega' => $estados,
    ]);
}

/** @param array<string, mixed> $cuerpo */
function crmApiLeerAsesor(array $cuerpo): array
{
    $id = trim((string) ($cuerpo['asesor_id'] ?? ''));
    $nombre = trim((string) ($cuerpo['asesor_nombre'] ?? ''));
    return [$id, function_exists('mb_substr') ? mb_substr($nombre, 0, 150, 'UTF-8') : substr($nombre, 0, 150)];
}

/** Teléfono → sesión JSON → phone_number_id con el que se escribe al cliente. */
function crmApiPhoneIdDe(string $waId): ?string
{
    $sesion = almacenConversaciones()->obtener(normalizarIdentificador($waId));
    $id = is_array($sesion) ? (string) ($sesion['phone_number_id'] ?? '') : '';
    return $id !== '' ? $id : null;
}

/**
 * @param array<string, mixed> $cuerpo
 */
function crmApiTomar(array $cuerpo): array
{
    $id = (int) ($cuerpo['conversacion_id'] ?? 0);
    [$asesorId, $asesorNombre] = crmApiLeerAsesor($cuerpo);
    if ($id <= 0 || $asesorId === '' || strlen($asesorId) > 64) {
        return crmApiError(400, 'datos_invalidos', 'Se necesita conversacion_id y asesor_id (máx. 64 caracteres).');
    }
    $repo = crmRepositorio();
    $res = $repo->tomarConversacion($id, $asesorId, $asesorNombre, crmAhoraUtc());
    if (!$res['ok']) {
        $motivo = (string) ($res['motivo'] ?? '');
        if ($motivo === 'no_existe') {
            return crmApiError(404, 'no_existe', 'La conversación no existe.');
        }
        if ($motivo === 'cerrada') {
            return crmApiError(409, 'conversacion_cerrada', 'La conversación ya está cerrada.');
        }
        $conv = $repo->obtenerConversacion($id);
        return crmApiError(409, 'tomada_por_otro', 'Otro asesor ya tomó esta conversación.', [
            'asesor_id' => $conv['asesor_id'] ?? null,
            'asesor_nombre' => $conv['asesor_nombre'] ?? null,
        ]);
    }
    $conv = $repo->obtenerConversacion($id);
    if ($conv !== null) {
        // Mientras un asesor la atiende, Snoopy sigue callado y el reloj de ASESOR_HORAS_RETORNO se reinicia.
        activarModoHumano((string) $conv['wa_id'], (string) ($conv['nombre'] ?? ''), crmApiPhoneIdDe((string) $conv['wa_id']));
    }
    return crmApiRespuesta(200, ['ok' => true, 'conversacion' => $conv !== null ? crmApiConversacionSalida($conv) : null]);
}

/** Error estándar cuando la ventana de 24 h está cerrada. */
function crmApiErrorVentana(array $conv): array
{
    return crmApiError(
        409,
        'ventana_24h_cerrada',
        'Pasaron más de 24 horas desde el último mensaje del cliente: WhatsApp solo permite enviarle una plantilla aprobada. '
        . 'Con texto libre no se puede hasta que el cliente vuelva a escribir.',
        ['requiere_plantilla' => true, 'ultimo_mensaje_del_cliente' => crmFechaIso($conv['ultimo_entrante_fecha'] ?? null)]
    );
}

/**
 * @param array<string, mixed> $cuerpo
 */
function crmApiEnviar(array $cuerpo): array
{
    $id = (int) ($cuerpo['conversacion_id'] ?? 0);
    [$asesorId] = crmApiLeerAsesor($cuerpo);
    $texto = trim((string) ($cuerpo['texto'] ?? ''));
    if ($id <= 0 || $asesorId === '' || $texto === '') {
        return crmApiError(400, 'datos_invalidos', 'Se necesita conversacion_id, asesor_id y texto.');
    }
    $largo = function_exists('mb_strlen') ? mb_strlen($texto, 'UTF-8') : strlen($texto);
    if ($largo > 4096) {
        return crmApiError(400, 'texto_muy_largo', 'WhatsApp permite máximo 4096 caracteres por mensaje.');
    }

    $repo = crmRepositorio();
    $conv = $repo->obtenerConversacion($id);
    if ($conv === null) {
        return crmApiError(404, 'no_existe', 'La conversación no existe.');
    }
    if ($conv['estado'] === CRM_ESTADO_CERRADA) {
        return crmApiError(409, 'conversacion_cerrada', 'La conversación está cerrada.');
    }
    if ($conv['estado'] === CRM_ESTADO_PENDIENTE) {
        return crmApiError(409, 'no_tomada', 'Primero toma la conversación (tomar.php).');
    }
    if ((string) $conv['asesor_id'] !== $asesorId) {
        return crmApiError(403, 'otro_asesor', 'Esta conversación la atiende otro asesor.');
    }
    if (!crmVentanaAbierta($conv)) {
        return crmApiErrorVentana($conv);
    }

    $idem = trim((string) ($cuerpo['idempotencia'] ?? ''));
    if ($idem !== '') {
        $prev = crmApiIdempotenciaLeer($idem);
        if ($prev !== null) {
            return crmApiRespuesta(200, $prev);
        }
    }

    $envio = enviarTexto((string) $conv['wa_id'], $texto, false, null, crmApiPhoneIdDe((string) $conv['wa_id']));
    if (!$envio['ok']) {
        // 131047 = "re-engagement": pasó la ventana de 24 h (Meta lo sabe mejor que nuestro reloj).
        if (codigoErrorGraph($envio['body'] ?? null) === 131047) {
            return crmApiErrorVentana($conv);
        }
        return crmApiError(502, 'whatsapp_rechazo', 'WhatsApp no aceptó el mensaje.', [
            'http' => $envio['http'] ?? 0,
            'codigo_meta' => codigoErrorGraph($envio['body'] ?? null),
        ]);
    }

    $wamid = crmWamidDeEnvio($envio);
    activarModoHumano((string) $conv['wa_id'], (string) ($conv['nombre'] ?? ''), crmApiPhoneIdDe((string) $conv['wa_id']));
    $salida = ['ok' => true, 'wamid' => $wamid];
    try {
        $idMsg = $repo->agregarMensaje($id, [
            'direccion' => 'saliente',
            'autor'     => 'asesor',
            'texto'     => $texto,
            'tipo'      => 'text',
            'wamid'     => $wamid,
            'estado_entrega' => 'enviado',
            'asesor_id' => $asesorId,
            'fecha'     => crmAhoraUtc(),
        ]);
        $salida['mensaje_id'] = $idMsg;
    } catch (Throwable $e) {
        registrarLog('error', 'CRM API: el mensaje salió pero no se guardó', ['error' => $e->getMessage()]);
        $salida['aviso'] = 'El mensaje se envió al cliente pero no se pudo guardar en el historial.';
    }
    if ($idem !== '') {
        crmApiIdempotenciaGuardar($idem, $salida);
    }
    return crmApiRespuesta(200, $salida);
}

// ---------------------------------------------------------------------------
// Plantillas de WhatsApp (para escribirle al cliente con la ventana de 24 h cerrada)
// ---------------------------------------------------------------------------

/** Segundos que se reutiliza la lista de plantillas de Meta (?refrescar=1 la fuerza). */
const CRM_API_PLANTILLAS_TTL = 600;

function crmApiRutaCachePlantillas(): string
{
    return rtrim(rutaCarpetaDatosCrm(), '/\\') . '/plantillas_cache.json';
}

/** @return array{ts: int, plantillas: list<array<string, mixed>>}|null */
function crmApiPlantillasLeerCache(string $wabaId): ?array
{
    $ruta = crmApiRutaCachePlantillas();
    if (!is_readable($ruta)) {
        return null;
    }
    $datos = json_decode((string) file_get_contents($ruta), true);
    if (!is_array($datos) || ($datos['waba_id'] ?? '') !== $wabaId || !isset($datos['ts'], $datos['plantillas']) || !is_array($datos['plantillas'])) {
        return null;
    }
    return ['ts' => (int) $datos['ts'], 'plantillas' => $datos['plantillas']];
}

/** @param list<array<string, mixed>> $plantillas */
function crmApiPlantillasGuardarCache(string $wabaId, array $plantillas, int $ts): void
{
    $ruta = crmApiRutaCachePlantillas();
    $dir = dirname($ruta);
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    @file_put_contents(
        $ruta,
        json_encode(['waba_id' => $wabaId, 'ts' => $ts, 'plantillas' => $plantillas], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
    if (function_exists('permisosCompartidos')) {
        permisosCompartidos($ruta);
    }
}

/** Mensaje de error que devuelve Graph (sin tokens), recortado. */
function crmApiMensajeMeta($cuerpo): ?string
{
    if (is_array($cuerpo) && isset($cuerpo['error']) && is_array($cuerpo['error'])) {
        $m = (string) ($cuerpo['error']['error_user_msg'] ?? $cuerpo['error']['message'] ?? '');
        if ($m !== '') {
            return function_exists('mb_substr') ? mb_substr($m, 0, 300, 'UTF-8') : substr($m, 0, 300);
        }
    }
    return null;
}

/**
 * Lista de plantillas aprobadas, de la caché (CRM_API_PLANTILLAS_TTL) o de Meta.
 *
 * @return array{plantillas?: list<array<string, mixed>>, desde_cache?: bool, ts?: int, error?: array{http: int, body: array<string, mixed>}}
 */
function crmApiPlantillasCargar(bool $refrescar): array
{
    $waba = envValor('WA_WABA_ID');
    if ($waba === '' || empiezaCon($waba, 'REEMPLAZA_')) {
        return ['error' => crmApiError(503, 'falta_waba_id', 'Falta WA_WABA_ID en el .env del bot (ID de la cuenta de WhatsApp Business) para listar plantillas.')];
    }
    if (!preg_match('/^[0-9]+$/', $waba)) {
        return ['error' => crmApiError(503, 'falta_waba_id', 'WA_WABA_ID no es válido: debe ser el ID numérico de la cuenta de WhatsApp Business.')];
    }
    $ahora = tiempoActual();
    if (!$refrescar) {
        $cache = crmApiPlantillasLeerCache($waba);
        if ($cache !== null && $ahora - $cache['ts'] >= 0 && $ahora - $cache['ts'] < CRM_API_PLANTILLAS_TTL) {
            return ['plantillas' => $cache['plantillas'], 'desde_cache' => true, 'ts' => $cache['ts']];
        }
    }
    $r = listarPlantillasAprobadas($waba);
    if (!$r['ok']) {
        registrarLog('error', 'CRM API: no se pudo leer message_templates de Meta', [
            'http' => $r['http'] ?? 0,
            'codigo_meta' => codigoErrorGraph($r['body'] ?? null),
            'error' => $r['error'] ?? null,
        ]);
        return ['error' => crmApiError(502, 'meta_error', 'Meta no devolvió las plantillas. Revisa WA_WABA_ID y que el token tenga el permiso whatsapp_business_management.', [
            'http' => $r['http'] ?? 0,
            'codigo_meta' => codigoErrorGraph($r['body'] ?? null),
            'mensaje_meta' => crmApiMensajeMeta($r['body'] ?? null) ?? (($r['error'] ?? '') !== '' ? (string) $r['error'] : null),
        ])];
    }
    crmApiPlantillasGuardarCache($waba, $r['plantillas'], $ahora);
    return ['plantillas' => $r['plantillas'], 'desde_cache' => false, 'ts' => $ahora];
}

/** 'es-CO' y 'es_co' se tratan igual. */
function crmApiCodigoIdioma(string $idioma): string
{
    return strtolower(str_replace('-', '_', trim($idioma)));
}

/**
 * GET plantillas.php?idioma=&categoria=&refrescar=1
 *
 * @param array<string, mixed> $query
 */
function crmApiListarPlantillas(array $query): array
{
    $idioma = trim((string) ($query['idioma'] ?? ''));
    $categoria = strtoupper(trim((string) ($query['categoria'] ?? '')));
    if ($categoria !== '' && !in_array($categoria, ['UTILITY', 'MARKETING', 'AUTHENTICATION'], true)) {
        return crmApiError(400, 'categoria_invalida', 'categoria debe ser UTILITY, MARKETING o AUTHENTICATION.');
    }
    $refrescar = in_array(strtolower(trim((string) ($query['refrescar'] ?? ''))), ['1', 'true', 'si', 'sí'], true);

    $carga = crmApiPlantillasCargar($refrescar);
    if (isset($carga['error'])) {
        return $carga['error'];
    }
    $lista = [];
    foreach ($carga['plantillas'] as $p) {
        if ($idioma !== '' && crmApiCodigoIdioma((string) $p['idioma']) !== crmApiCodigoIdioma($idioma)) {
            continue;
        }
        if ($categoria !== '' && (string) $p['categoria'] !== $categoria) {
            continue;
        }
        $lista[] = $p;
    }
    return crmApiRespuesta(200, [
        'ok'          => true,
        'total'       => count($lista),
        'desde_cache' => (bool) $carga['desde_cache'],
        'actualizado' => gmdate('Y-m-d\TH:i:s\Z', (int) $carga['ts']),
        'plantillas'  => $lista,
    ]);
}

/**
 * Valida los valores de variables contra los nombres que espera la plantilla.
 * Acepta una lista (en orden) o un objeto {"nombre": "valor"} para plantillas
 * con parámetros con nombre.
 *
 * @param mixed $valor
 * @param list<string> $nombres
 * @return array{0: list<string>, 1: ?string, 2: int} [valores, error, recibidas]
 */
function crmApiNormalizarVariables($valor, array $nombres, string $campo): array
{
    if ($valor === null || $valor === '') {
        $valor = [];
    }
    if (!is_array($valor)) {
        return [[], "$campo debe ser una lista de textos.", 0];
    }
    $recibidas = count($valor);
    $esLista = $valor === [] || array_keys($valor) === range(0, count($valor) - 1);
    if (!$esLista) {
        $ordenados = [];
        foreach ($nombres as $n) {
            if (!array_key_exists($n, $valor)) {
                return [[], "Falta la variable \"$n\" en $campo.", $recibidas];
            }
            $ordenados[] = $valor[$n];
        }
        if ($recibidas !== count($nombres)) {
            return [[], "$campo trae $recibidas variables y la plantilla espera " . count($nombres) . '.', $recibidas];
        }
        $valor = $ordenados;
    } elseif ($recibidas !== count($nombres)) {
        return [[], "$campo trae $recibidas variables y la plantilla espera " . count($nombres) . '.', $recibidas];
    }
    $salida = [];
    foreach ($valor as $i => $v) {
        if (!is_string($v) && !is_int($v) && !is_float($v)) {
            return [[], "La variable " . ($i + 1) . " de $campo debe ser texto o número.", $recibidas];
        }
        $v = limpiarValorVariablePlantilla((string) $v);
        if ($v === '') {
            return [[], "La variable " . ($i + 1) . " de $campo está vacía (Meta no la acepta).", $recibidas];
        }
        $salida[] = $v;
    }
    return [$salida, null, $recibidas];
}

function crmApiTelefonoValido(string $waId): bool
{
    if ($waId === '') {
        return false;
    }
    return esIdentificadorBsuid($waId) || (bool) preg_match('/^[0-9]{8,15}$/', $waId);
}

/**
 * POST enviar_plantilla.php
 *
 * @param array<string, mixed> $cuerpo
 */
function crmApiEnviarPlantilla(array $cuerpo): array
{
    $id = (int) ($cuerpo['conversacion_id'] ?? 0);
    $waEntrada = trim((string) ($cuerpo['wa_id'] ?? ''));
    [$asesorId, $asesorNombre] = crmApiLeerAsesor($cuerpo);
    $nombrePlantilla = trim((string) ($cuerpo['plantilla'] ?? ''));
    $idioma = trim((string) ($cuerpo['idioma'] ?? ''));
    if (($id <= 0 && $waEntrada === '') || $asesorId === '' || strlen($asesorId) > 64 || $nombrePlantilla === '' || $idioma === '') {
        return crmApiError(400, 'datos_invalidos', 'Se necesita conversacion_id o wa_id, asesor_id, plantilla e idioma.');
    }
    if ($id <= 0 && !crmApiTelefonoValido(normalizarIdentificador($waEntrada))) {
        return crmApiError(400, 'datos_invalidos', 'wa_id no es un teléfono con código de país (solo dígitos) ni un BSUID.');
    }

    // Repetición del mismo envío (doble clic, reintento): devuelve el resultado anterior.
    $idem = trim((string) ($cuerpo['idempotencia'] ?? ''));
    $idemClave = strlen(crmApiIdempotenciaClave($idem)) >= 8 ? 'tpl.' . $idem : '';
    if ($idemClave !== '') {
        $prev = crmApiIdempotenciaLeer($idemClave);
        if ($prev !== null) {
            return crmApiRespuesta(200, $prev);
        }
    }

    // 1) La plantilla debe existir (aprobada, con ese idioma) y las variables cuadrar.
    $carga = crmApiPlantillasCargar(false);
    if (isset($carga['error'])) {
        return $carga['error'];
    }
    $plantilla = null;
    $idiomasDisponibles = [];
    foreach ($carga['plantillas'] as $p) {
        if ((string) $p['nombre'] !== $nombrePlantilla) {
            continue;
        }
        $idiomasDisponibles[] = (string) $p['idioma'];
        if (crmApiCodigoIdioma((string) $p['idioma']) === crmApiCodigoIdioma($idioma)) {
            $plantilla = $p;
        }
    }
    if ($plantilla === null) {
        return crmApiError(400, 'plantilla_invalida', 'No hay una plantilla aprobada con ese nombre e idioma.', [
            'detalle' => $idiomasDisponibles === []
                ? "No existe una plantilla aprobada llamada \"$nombrePlantilla\"."
                : "La plantilla \"$nombrePlantilla\" existe, pero no en el idioma \"$idioma\".",
            'idiomas_disponibles' => $idiomasDisponibles,
        ]);
    }
    if (empty($plantilla['enviable'])) {
        return crmApiError(400, 'plantilla_invalida', 'Esta plantilla no se puede enviar desde esta API.', [
            'detalle' => 'Requiere: ' . (string) ($plantilla['motivo_no_enviable'] ?? 'componentes no soportados') . '.',
        ]);
    }
    [$valoresCuerpo, $errCuerpo, $recibidasCuerpo] = crmApiNormalizarVariables(
        $cuerpo['variables'] ?? null,
        (array) $plantilla['nombres_variables_cuerpo'],
        'variables'
    );
    [$valoresEnc, $errEnc, $recibidasEnc] = crmApiNormalizarVariables(
        $cuerpo['variables_encabezado'] ?? null,
        (array) $plantilla['nombres_variables_encabezado'],
        'variables_encabezado'
    );
    if ($errCuerpo !== null || $errEnc !== null) {
        return crmApiError(400, 'plantilla_invalida', 'Las variables no coinciden con la plantilla.', [
            'detalle' => trim(($errCuerpo ?? '') . ' ' . ($errEnc ?? '')),
            'variables_cuerpo_esperadas' => (int) $plantilla['variables_cuerpo'],
            'variables_cuerpo_recibidas' => $recibidasCuerpo,
            'variables_encabezado_esperadas' => (int) $plantilla['variables_encabezado'],
            'variables_encabezado_recibidas' => $recibidasEnc,
        ]);
    }

    // 2) Conversación destino y regla de estado.
    $repo = crmRepositorio();
    $conv = null;
    $nombreCliente = '';
    if ($id > 0) {
        $conv = $repo->obtenerConversacion($id);
        if ($conv === null) {
            return crmApiError(404, 'no_existe', 'La conversación no existe.');
        }
        $waId = (string) $conv['wa_id'];
        if ($waEntrada !== '' && normalizarIdentificador($waEntrada) !== normalizarIdentificador($waId)) {
            return crmApiError(400, 'datos_invalidos', 'wa_id no corresponde a esa conversación.');
        }
    } else {
        $waId = normalizarIdentificador($waEntrada);
        $conv = $repo->obtenerConversacionAbierta($waId);
    }
    if ($conv !== null && $conv['estado'] === CRM_ESTADO_CERRADA) {
        // Una cerrada no se reabre: si el cliente ya tiene otra abierta se usa esa; si no, se crea una nueva.
        $nombreCliente = (string) ($conv['nombre'] ?? '');
        $conv = $repo->obtenerConversacionAbierta($waId);
    }
    if ($conv !== null) {
        $nombreCliente = $nombreCliente !== '' ? $nombreCliente : (string) ($conv['nombre'] ?? '');
        if ($conv['estado'] === CRM_ESTADO_EN_ATENCION && (string) $conv['asesor_id'] !== $asesorId) {
            return crmApiError(403, 'otro_asesor', 'Esta conversación la atiende otro asesor.');
        }
        if ($conv['estado'] === CRM_ESTADO_PENDIENTE) {
            // Se toma antes de enviar: es atómico y evita que dos asesores escriban a la vez.
            $res = $repo->tomarConversacion((int) $conv['id'], $asesorId, $asesorNombre, crmAhoraUtc());
            if (!$res['ok']) {
                if (($res['motivo'] ?? '') === 'tomada_por_otro') {
                    return crmApiError(403, 'otro_asesor', 'Esta conversación la atiende otro asesor.');
                }
                $conv = null; // se cerró justo ahora: se creará una nueva
            }
        }
    }

    // 3) Envío. La ventana de 24 h no aplica: las plantillas son lo que Meta permite fuera de ella.
    $phoneId = crmApiPhoneIdDe($waId);
    $envio = enviarPlantilla(
        $waId,
        (string) $plantilla['nombre'],
        (string) $plantilla['idioma'],
        componentesPlantilla($plantilla, $valoresCuerpo, $valoresEnc),
        $phoneId
    );
    if (!$envio['ok']) {
        return crmApiError(502, 'whatsapp_rechazo', 'WhatsApp no aceptó la plantilla.', [
            'http' => $envio['http'] ?? 0,
            'codigo_meta' => codigoErrorGraph($envio['body'] ?? null),
            'mensaje_meta' => crmApiMensajeMeta($envio['body'] ?? null),
        ]);
    }
    $wamid = crmWamidDeEnvio($envio);

    // 4) Conversación nueva si hacía falta (después del envío: sin envío no quedan filas vacías).
    $aviso = null;
    $nueva = false;
    if ($conv === null) {
        if ($nombreCliente === '') {
            $sesionPrev = almacenConversaciones()->obtener($waId);
            $nombreCliente = is_array($sesionPrev) ? (string) ($sesionPrev['nombre'] ?? '') : '';
        }
        $idConv = $repo->crearConversacion($waId, $nombreCliente, crmAhoraUtc());
        $nueva = true;
        $res = $repo->tomarConversacion($idConv, $asesorId, $asesorNombre, crmAhoraUtc());
        if (!$res['ok']) {
            $aviso = 'La plantilla se envió, pero la conversación quedó con otro asesor.';
        }
    } else {
        $idConv = (int) $conv['id'];
    }

    // Que la respuesta del cliente le llegue al asesor (no a Snoopy): modo humano con plazo largo
    // y el id de la conversación recordado en la sesión.
    activarModoHumano($waId, $nombreCliente, $phoneId);
    ampliarRetornoHumano($waId, (float) envValor('WA_PLANTILLA_HORAS_RETORNO', '24'));
    if (function_exists('crmRecordarIdConversacion')) {
        crmRecordarIdConversacion($waId, $idConv);
    }

    $salida = ['ok' => true, 'wamid' => $wamid];
    $texto = textoPlantillaRenderizado($plantilla, $valoresCuerpo);
    if ($texto === '') {
        $texto = '[plantilla ' . $plantilla['nombre'] . ']';
    }
    try {
        $salida['mensaje_id'] = $repo->agregarMensaje($idConv, [
            'direccion'      => 'saliente',
            'autor'          => 'asesor',
            'texto'          => $texto,
            'tipo'           => 'template',
            'wamid'          => $wamid,
            'estado_entrega' => 'enviado',
            'asesor_id'      => $asesorId,
            'fecha'          => crmAhoraUtc(),
        ]);
    } catch (Throwable $e) {
        registrarLog('error', 'CRM API: la plantilla salió pero no se guardó', ['error' => $e->getMessage()]);
        $aviso = 'La plantilla se envió al cliente pero no se pudo guardar en el historial.';
    }
    $salida['conversacion_id'] = $idConv;
    $salida['conversacion_nueva'] = $nueva;
    if ($aviso !== null) {
        $salida['aviso'] = $aviso;
    }
    if ($idemClave !== '') {
        crmApiIdempotenciaGuardar($idemClave, $salida);
    }
    return crmApiRespuesta(200, $salida);
}

/**
 * @param array<string, mixed> $cuerpo
 */
function crmApiCerrar(array $cuerpo): array
{
    $id = (int) ($cuerpo['conversacion_id'] ?? 0);
    [$asesorId] = crmApiLeerAsesor($cuerpo);
    if ($id <= 0) {
        return crmApiError(400, 'falta_conversacion_id', 'Falta conversacion_id.');
    }
    $repo = crmRepositorio();
    $conv = $repo->obtenerConversacion($id);
    if ($conv === null) {
        return crmApiError(404, 'no_existe', 'La conversación no existe.');
    }
    if ($conv['estado'] === CRM_ESTADO_CERRADA) {
        return crmApiRespuesta(200, ['ok' => true, 'ya_cerrada' => true, 'despedida_enviada' => false]);
    }
    if ($asesorId !== '' && $conv['estado'] === CRM_ESTADO_EN_ATENCION && (string) $conv['asesor_id'] !== $asesorId) {
        return crmApiError(403, 'otro_asesor', 'Esta conversación la atiende otro asesor.');
    }

    // Despedida opcional: true = texto por defecto; texto = ese texto.
    $despedida = $cuerpo['despedida'] ?? false;
    $textoDespedida = '';
    if (is_string($despedida) && trim($despedida) !== '' && !in_array(strtolower(trim($despedida)), ['0', 'false'], true)) {
        $textoDespedida = in_array(strtolower(trim($despedida)), ['1', 'true'], true) ? textoDespedidaCrm() : trim($despedida);
    } elseif ($despedida === true || $despedida === 1) {
        $textoDespedida = textoDespedidaCrm();
    }

    // Cierra primero (atómico). Si se manda la despedida antes, un doble clic
    // o dos peticiones a la vez envían el texto varias veces (como en la conv. 5).
    $cerreYo = $repo->cerrarConversacion($id, 'asesor', crmAhoraUtc());
    cerrarModoHumano((string) $conv['wa_id'], 'asesor');
    if (!$cerreYo) {
        return crmApiRespuesta(200, ['ok' => true, 'ya_cerrada' => true, 'despedida_enviada' => false]);
    }

    $salida = ['ok' => true, 'despedida_enviada' => false];
    if ($textoDespedida !== '') {
        if (!crmVentanaAbierta($conv)) {
            $salida['despedida_motivo'] = 'ventana_24h_cerrada';
        } else {
            $envio = enviarTexto((string) $conv['wa_id'], $textoDespedida, false, null, crmApiPhoneIdDe((string) $conv['wa_id']));
            if ($envio['ok']) {
                $salida['despedida_enviada'] = true;
                try {
                    $repo->agregarMensaje($id, [
                        'direccion' => 'saliente', 'autor' => 'asesor', 'texto' => $textoDespedida, 'tipo' => 'text',
                        'wamid' => crmWamidDeEnvio($envio), 'estado_entrega' => 'enviado',
                        'asesor_id' => $asesorId !== '' ? $asesorId : null, 'fecha' => crmAhoraUtc(),
                    ]);
                } catch (Throwable $e) {
                    registrarLog('error', 'CRM API: despedida enviada pero no guardada', ['error' => $e->getMessage()]);
                }
            } else {
                $salida['despedida_motivo'] = 'whatsapp_rechazo';
            }
        }
    }
    return crmApiRespuesta(200, $salida);
}

function textoDespedidaCrm(): string
{
    $t = envValor('CRM_TEXTO_DESPEDIDA');
    if ($t !== '') {
        return $t;
    }
    return 'Gracias por escribirnos. Cerramos esta conversación; cuando quieras, escribe *menu* y Snoopy te ayuda de nuevo.';
}

/**
 * Cuerpo de la petición: JSON (Content-Type: application/json) o formulario.
 *
 * @return array<string, mixed>
 */

function crmApiRutaIdempotencia(): string
{
    return rtrim(rutaCarpetaDatosCrm(), '/\\') . '/crm_idempotencia.json';
}

function crmApiIdempotenciaClave(string $idem): string
{
    return preg_replace('/[^A-Za-z0-9._-]/', '', $idem);
}

/** @return array<string, mixed>|null */
function crmApiIdempotenciaLeer(string $idem): ?array
{
    $clave = crmApiIdempotenciaClave($idem);
    if ($clave === '' || strlen($clave) < 8) {
        return null;
    }
    $ruta = crmApiRutaIdempotencia();
    if (!is_readable($ruta)) {
        return null;
    }
    $fh = fopen($ruta, 'c+');
    if ($fh === false) {
        return null;
    }
    flock($fh, LOCK_SH);
    $crudo = stream_get_contents($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    $datos = json_decode((string) $crudo, true);
    if (!is_array($datos) || !isset($datos[$clave]) || !is_array($datos[$clave])) {
        return null;
    }
    $exp = (int) ($datos[$clave]['expira'] ?? 0);
    if ($exp > 0 && tiempoActual() > $exp) {
        return null;
    }
    return isset($datos[$clave]['body']) && is_array($datos[$clave]['body']) ? $datos[$clave]['body'] : null;
}

/** @param array<string, mixed> $body */
function crmApiIdempotenciaGuardar(string $idem, array $body): void
{
    $clave = crmApiIdempotenciaClave($idem);
    if ($clave === '' || strlen($clave) < 8) {
        return;
    }
    $ruta = crmApiRutaIdempotencia();
    $dir = dirname($ruta);
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $fh = fopen($ruta, 'c+');
    if ($fh === false) {
        return;
    }
    flock($fh, LOCK_EX);
    $crudo = stream_get_contents($fh);
    $datos = json_decode((string) $crudo, true);
    if (!is_array($datos)) {
        $datos = [];
    }
    $ahora = tiempoActual();
    foreach ($datos as $k => $v) {
        if (!is_array($v) || (int) ($v['expira'] ?? 0) < $ahora) {
            unset($datos[$k]);
        }
    }
    $datos[$clave] = ['expira' => $ahora + 900, 'body' => $body];
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if (function_exists('permisosCompartidos')) {
        permisosCompartidos($ruta);
    }
}

function crmApiLeerCuerpo(): array
{
    $crudo = file_get_contents('php://input');
    if (is_string($crudo) && trim($crudo) !== '') {
        $json = json_decode($crudo, true);
        if (is_array($json)) {
            return $json;
        }
    }
    return $_POST;
}

/**
 * Punto de entrada de cada archivo de crm/api/. Lee la petición, la
 * despacha y escribe el JSON.
 */
function crmApiAtenderPeticion(string $accion): void
{
    $resultado = crmApiManejar(
        $accion,
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        $_GET,
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? crmApiLeerCuerpo() : [],
        crmApiCabeceraAuthorization()
    );
    http_response_code($resultado['http']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($resultado['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
