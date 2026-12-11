<?php
/**
 * Ganchos (hooks) que conectan el bot con el chat del CRM.
 *
 * Todo esto es opcional: con CRM_HABILITADO=0 (por defecto) cada función
 * sale de inmediato y el bot se comporta como siempre. Con CRM_HABILITADO=1:
 *
 *   - En modo bot se guarda un historial corto (últimos CRM_HISTORIAL_MAX
 *     mensajes, 10 por defecto) en data/conversaciones.json. No toca la BD.
 *   - Al elegir "3. Hablar con un asesor" se crea la conversación en estado
 *     pendiente en la BD y se vuelca ese historial.
 *   - En modo humano cada mensaje del cliente se guarda en wa_mensajes.
 *   - Los "statuses" de Meta (sent/delivered/read/failed) actualizan
 *     wa_mensajes.estado_entrega por wamid.
 *   - Al salir del modo humano se cierra la conversación del CRM.
 *
 * Un fallo de la BD NUNCA rompe al bot: se registra en logs/whatsapp.log y
 * el flujo sigue (el aviso por WhatsApp al asesor sale igual).
 *
 * Privacidad: lo que el cliente escribe durante la consulta de perfil
 * (cédula, código) y las respuestas con datos del perfil NO se guardan; en
 * su lugar queda un texto genérico.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/../config.php';

function crmHabilitado(): bool
{
    return envValor('CRM_HABILITADO', '0') === '1';
}

/** Fecha actual en UTC como 'Y-m-d H:i:s' (usa el reloj inyectable de pruebas). */
function crmAhoraUtc(): string
{
    $ts = function_exists('tiempoActual') ? tiempoActual() : time();
    return gmdate('Y-m-d H:i:s', $ts);
}

/**
 * Ejecuta $f; si lanza un error lo registra y devuelve $porDefecto.
 *
 * @param mixed $porDefecto
 * @return mixed
 */
function crmSeguro(callable $f, string $donde, $porDefecto = null)
{
    try {
        return $f();
    } catch (Throwable $e) {
        registrarLog('error', 'CRM: fallo en ' . $donde, ['error' => $e->getMessage()]);
        return $porDefecto;
    }
}

function crmRepo(): RepositorioCrm
{
    require_once __DIR__ . '/bd.php';
    return crmRepositorio();
}

/** Texto a guardar: si el mensaje no es texto (imagen, audio...) queda un marcador. */
function crmTextoParaMensaje(string $texto, string $tipo): string
{
    $texto = trim($texto);
    if ($texto !== '') {
        return $texto;
    }
    return '[' . ($tipo !== '' ? $tipo : 'mensaje') . ']';
}

/** El wamid de simulación no sirve como identificador único. */
function crmWamidUtil(?string $wamid): ?string
{
    if ($wamid === null || $wamid === '' || $wamid === 'wamid.simulacion') {
        return null;
    }
    return $wamid;
}

/** wamid de la respuesta de Graph a un envío. */
function crmWamidDeEnvio(array $resultado): ?string
{
    $cuerpo = $resultado['body'] ?? null;
    if (is_array($cuerpo) && isset($cuerpo['messages'][0]['id'])) {
        return crmWamidUtil((string) $cuerpo['messages'][0]['id']);
    }
    return null;
}

/**
 * Anota un mensaje en el historial corto de la sesión (modo bot).
 *
 * @param string $direccion entrante | saliente
 */
function crmHistorialBot(string $telefono, string $direccion, string $texto, ?string $wamid = null, string $tipo = 'text'): void
{
    if (!crmHabilitado()) {
        return;
    }
    $max = (int) envValor('CRM_HISTORIAL_MAX', '10');
    if ($max < 1) {
        return;
    }
    $item = [
        'd' => $direccion === 'entrante' ? 'entrante' : 'saliente',
        'a' => $direccion === 'entrante' ? 'cliente' : 'bot',
        't' => crmTextoParaMensaje($texto, $tipo),
        'tipo' => $tipo !== '' ? $tipo : 'text',
        'w' => crmWamidUtil($wamid),
        'f' => crmAhoraUtc(),
    ];
    mutarConversacion($telefono, function (array $datos) use ($item, $max) {
        $hist = isset($datos['crm_historial']) && is_array($datos['crm_historial']) ? $datos['crm_historial'] : [];
        $hist[] = $item;
        $datos['crm_historial'] = array_slice($hist, -$max);
        return $datos;
    });
}

/**
 * Historial de un mensaje de la consulta de perfil: no se guarda lo que
 * escribió el cliente (cédula, código) ni la respuesta con sus datos.
 * Solo se conserva el texto si el cliente eligió la opción "2".
 */
function crmHistorialPerfilOmitido(string $telefono, string $textoEntrante, bool $eraLaOpcion, ?string $wamidEntrante = null): void
{
    crmHistorialBot(
        $telefono,
        'entrante',
        $eraLaOpcion ? $textoEntrante : '[dato de verificación omitido]',
        $wamidEntrante
    );
    crmHistorialBot($telefono, 'saliente', '[respuesta de consulta de perfil omitida]');
}

/**
 * ¿La fila es una conversación abierta de este cliente?
 *
 * @param array<string, mixed>|null $conv
 */
function crmConversacionAbiertaValida(?array $conv, string $tel): bool
{
    if ($conv === null) {
        return false;
    }
    $estado = (string) ($conv['estado'] ?? '');
    if (!in_array($estado, ['pendiente', 'en_atencion'], true)) {
        return false;
    }
    return normalizarIdentificador((string) ($conv['wa_id'] ?? '')) === $tel;
}

function crmIdConversacionEnSesion(?array $sesion): ?int
{
    if (!is_array($sesion)) {
        return null;
    }
    $id = (int) ($sesion['crm_conversacion_id'] ?? 0);
    return $id > 0 ? $id : null;
}

function crmRecordarIdConversacion(string $tel, int $id): void
{
    mutarConversacion($tel, function (array $datos) use ($id) {
        $datos['crm_conversacion_id'] = $id;
        return $datos;
    });
}

function crmOlvidarIdConversacion(string $tel): void
{
    mutarConversacion($tel, function (array $datos) {
        unset($datos['crm_conversacion_id']);
        return $datos;
    });
}

/**
 * Vuelca el historial corto. Si un mensaje falla, los demás siguen y el id
 * de la conversación no se pierde (el llamador puede guardar el entrante).
 */
function crmVolcarHistorialPendiente($repo, int $id, string $tel): void
{
    $sesion = almacenConversaciones()->obtener($tel);
    $hist = is_array($sesion) && isset($sesion['crm_historial']) && is_array($sesion['crm_historial'])
        ? $sesion['crm_historial'] : [];
    if ($hist === []) {
        return;
    }
    $pendientes = [];
    foreach ($hist as $h) {
        try {
            $repo->agregarMensaje($id, [
                'direccion' => (string) ($h['d'] ?? 'entrante'),
                'autor'     => (string) ($h['a'] ?? 'cliente'),
                'texto'     => (string) ($h['t'] ?? ''),
                'tipo'      => (string) ($h['tipo'] ?? 'text'),
                'wamid'     => $h['w'] ?? null,
                'estado_entrega' => null,
                'fecha'     => (string) ($h['f'] ?? crmAhoraUtc()),
            ]);
        } catch (Throwable $e) {
            registrarLog('error', 'CRM: no se pudo volcar un mensaje del historial corto', [
                'error' => $e->getMessage(),
                'conversacion_id' => $id,
            ]);
            $pendientes[] = $h;
        }
    }
    mutarConversacion($tel, function (array $datos) use ($pendientes) {
        if ($pendientes === []) {
            unset($datos['crm_historial']);
        } else {
            $datos['crm_historial'] = $pendientes;
        }
        return $datos;
    });
}

/**
 * Devuelve el id de la conversación abierta del cliente. Si no hay una
 * válida (no existe, está cerrada o el id cacheado en la sesión apunta a
 * otra fila), la crea. Un fallo al volcar el historial no impide devolver el id.
 */
function crmAsegurarConversacionAbierta(string $tel, string $nombre = ''): ?int
{
    $repo = crmRepo();
    $conv = $repo->obtenerConversacionAbierta($tel);
    if (crmConversacionAbiertaValida($conv, $tel)) {
        $id = (int) $conv['id'];
        crmRecordarIdConversacion($tel, $id);
        crmVolcarHistorialPendiente($repo, $id, $tel);
        return $id;
    }

    $cache = crmIdConversacionEnSesion(almacenConversaciones()->obtener($tel));
    if ($cache !== null) {
        $porId = $repo->obtenerConversacion($cache);
        if (crmConversacionAbiertaValida($porId, $tel)) {
            crmVolcarHistorialPendiente($repo, $cache, $tel);
            return $cache;
        }
        crmOlvidarIdConversacion($tel);
        registrarLog('warning', 'CRM: se ignoró crm_conversacion_id porque la fila no es una conversación abierta de este cliente', [
            'telefono' => $tel,
            'crm_conversacion_id' => $cache,
        ]);
    }

    $id = $repo->crearConversacion($tel, $nombre, crmAhoraUtc());
    crmRecordarIdConversacion($tel, $id);
    crmVolcarHistorialPendiente($repo, $id, $tel);
    return $id;
}

/** ¿Hay una conversación pendiente o en atención para este cliente? */
function crmClienteTieneConversacionAbierta(string $telefono): bool
{
    if (!crmHabilitado()) {
        return false;
    }
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return false;
    }
    return (bool) crmSeguro(function () use ($tel) {
        return crmConversacionAbiertaValida(crmRepo()->obtenerConversacionAbierta($tel), $tel);
    }, 'consultar conversación abierta', false);
}

/**
 * Crea (o reutiliza) la conversación pendiente del cliente y vuelca el
 * historial corto. Se llama justo después de activar el modo humano.
 *
 * @return int|null id de la conversación, o null si el CRM está apagado o falló
 */
function crmAbrirConversacionPendiente(string $telefono, string $nombre = ''): ?int
{
    if (!crmHabilitado()) {
        return null;
    }
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return null;
    }
    return crmSeguro(function () use ($tel, $nombre) {
        return crmAsegurarConversacionAbierta($tel, $nombre);
    }, 'abrir conversación', null);
}

/**
 * Guarda un mensaje del cliente que llegó en modo humano. Si no hay
 * conversación CRM válida/abierta, la crea y después guarda el mensaje.
 */
function crmGuardarEntranteHumano(string $telefono, string $nombre, string $texto, string $tipo = 'text', ?string $wamid = null): ?int
{
    if (!crmHabilitado()) {
        return null;
    }
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return null;
    }
    return crmSeguro(function () use ($tel, $nombre, $texto, $tipo, $wamid) {
        $id = crmAsegurarConversacionAbierta($tel, $nombre);
        if ($id === null || $id <= 0) {
            registrarLog('error', 'CRM: no se pudo abrir o reutilizar la conversación para guardar el mensaje del cliente', [
                'telefono' => $tel,
            ]);
            return null;
        }
        $idMsg = crmRepo()->agregarMensaje($id, [
            'direccion' => 'entrante',
            'autor'     => 'cliente',
            'texto'     => crmTextoParaMensaje($texto, $tipo),
            'tipo'      => $tipo !== '' ? $tipo : 'text',
            'wamid'     => crmWamidUtil($wamid),
            'estado_entrega' => null,
            'fecha'     => crmAhoraUtc(),
        ]);
        registrarLog('info', 'CRM: mensaje del cliente guardado', [
            'telefono'        => $tel,
            'conversacion_id' => $id,
            'mensaje_id'      => $idMsg,
        ]);
        return $idMsg;
    }, 'guardar mensaje del cliente', null);
}

/**
 * Cierra la conversación abierta del CRM cuando el cliente sale del modo
 * humano (cerrarModoHumano en conversaciones.php).
 *
 * @param string $motivo cliente | timeout | admin | asesor
 */
function crmAlCerrarModoHumano(string $telefono, string $motivo = 'cliente'): bool
{
    if (!crmHabilitado()) {
        return false;
    }
    $tel = normalizarIdentificador($telefono);
    if ($tel === '') {
        return false;
    }
    return (bool) crmSeguro(function () use ($tel, $motivo) {
        $repo = crmRepo();
        $conv = $repo->obtenerConversacionAbierta($tel);
        if ($conv === null) {
            crmOlvidarIdConversacion($tel);
            return false;
        }
        $ok = $repo->cerrarConversacion((int) $conv['id'], $motivo, crmAhoraUtc());
        crmOlvidarIdConversacion($tel);
        return $ok;
    }, 'cerrar conversación', false);
}

/**
 * Procesa los estados de entrega de Meta (sent/delivered/read/failed).
 *
 * @param list<array{id: string, status: string, error: string}> $estados
 * @return int cuántos mensajes se actualizaron
 */
function crmActualizarEstadosEntrega(array $estados): int
{
    if (!crmHabilitado() || $estados === []) {
        return 0;
    }
    $n = 0;
    foreach ($estados as $e) {
        $estado = crmEstadoEntregaDesdeMetaSeguro((string) ($e['status'] ?? ''));
        $wamid = (string) ($e['id'] ?? '');
        if ($estado === null || $wamid === '') {
            continue;
        }
        $error = ($e['error'] ?? '') !== '' ? (string) $e['error'] : null;
        $ok = crmSeguro(function () use ($wamid, $estado, $error) {
            return crmRepo()->actualizarEstadoEntrega($wamid, $estado, $error);
        }, 'actualizar estado de entrega', false);
        if ($ok) {
            $n++;
        }
    }
    return $n;
}

function crmEstadoEntregaDesdeMetaSeguro(string $status): ?string
{
    require_once __DIR__ . '/bd.php';
    return crmEstadoEntregaDesdeMeta($status);
}
