<?php
/**
 * Herramientas MCP del bot de WhatsApp.
 *
 * Reutilizan enviarTexto(), enviarPlantilla(), graphGet() y el almacén
 * de conversaciones. Los errores de Meta (131047, 131042, …) se devuelven
 * como texto con isError, no como excepción.
 *
 * El listado de conversaciones nunca vuelca la sesión en crudo: ahí viven
 * el hash del código de verificación y la cédula, y no salen de este archivo.
 */

declare(strict_types=1);

/**
 * @return array<string, array<string, mixed>>
 */
function mcpDefinicionesHerramientas(): array
{
    static $defs = null;
    if ($defs !== null) {
        return $defs;
    }

    $lista = [
        mcpDefEnviarTexto(),
        mcpDefEnviarPlantilla(),
        mcpDefListarPlantillas(),
        mcpDefListarConversaciones(),
        mcpDefListarHandoffs(),
        mcpDefVerConversacion(),
    ];
    $defs = [];
    foreach ($lista as $def) {
        $defs[$def['name']] = $def;
    }
    return $defs;
}

/**
 * @return list<array<string, mixed>>
 */
function mcpHerramientasPublicas(): array
{
    $publicas = [];
    foreach (mcpDefinicionesHerramientas() as $def) {
        $publicas[] = [
            'name'        => $def['name'],
            'title'       => $def['title'],
            'description' => $def['description'],
            'inputSchema' => mcpEsquemaPublico($def['inputSchema']),
            'annotations' => $def['annotations'],
        ];
    }
    return $publicas;
}

/**
 * @param array<string, mixed> $args ya validados
 * @return array{error: bool, texto: string}
 */
function mcpEjecutarHerramienta(string $nombre, array $args): array
{
    return match ($nombre) {
        'enviar_texto' => mcpHerramientaEnviarTexto($args),
        'enviar_plantilla' => mcpHerramientaEnviarPlantilla($args),
        'listar_plantillas' => mcpHerramientaListarPlantillas($args),
        'listar_conversaciones' => mcpHerramientaListarConversaciones($args),
        'listar_handoffs_pendientes' => mcpHerramientaListarHandoffs($args),
        'ver_conversacion' => mcpHerramientaVerConversacion($args),
        default => mcpFallo('Herramienta desconocida.'),
    };
}

/**
 * @return array{error: bool, texto: string}
 */
function mcpOk(string $texto): array
{
    return ['error' => false, 'texto' => $texto];
}

/**
 * @return array{error: bool, texto: string}
 */
function mcpFallo(string $texto): array
{
    return ['error' => true, 'texto' => $texto];
}

function mcpCredencialLista(string $clave): bool
{
    $valor = envValor($clave);
    if ($valor === '') {
        return false;
    }
    return !empiezaCon($valor, 'REEMPLAZA_') && !empiezaCon($valor, 'PON_AQUI');
}

function mcpFaltaToken(): ?string
{
    if (!mcpCredencialLista('WHATSAPP_TOKEN')) {
        return 'Falta WHATSAPP_TOKEN. Defínelo en el bloque env de Claude Desktop o Cursor, o en mcp-server/.env. No lo pongas en la línea de comandos.';
    }
    $phone = envValor('PHONE_NUMBER_ID');
    if (!mcpCredencialLista('PHONE_NUMBER_ID') || preg_match('/^[0-9]+$/', $phone) !== 1) {
        return 'Falta PHONE_NUMBER_ID. Es el Phone number ID numérico del panel de Meta, no el número de teléfono con +57.';
    }
    return null;
}

/**
 * @return array{0: string, 1: ?string} identificador normalizado y error
 */
function mcpValidarDestinatario(string $to): array
{
    $id = normalizarIdentificador($to);
    if ($id === '') {
        return ['', 'El destinatario está vacío. Usa el número con código de país (solo dígitos, por ejemplo 573000000001) o un BSUID.'];
    }
    if (esIdentificadorBsuid($id)) {
        return [$id, null];
    }
    if (preg_match('/^[0-9]{8,15}$/', $id) !== 1) {
        return ['', 'El número debe incluir el código de país y tener entre 8 y 15 dígitos, sin el signo +. Ejemplo: 573000000001. También vale un BSUID (CO.123…).'];
    }
    return [$id, null];
}

/**
 * Traduce un fallo de Graph a un texto que el modelo pueda usar.
 * No incluye el token ni el cuerpo crudo de la petición.
 *
 * @param array{ok?: bool, http?: int, body?: array|string, error?: string} $resultado
 */
function mcpExplicarFalloMeta(array $resultado): string
{
    $cuerpo = $resultado['body'] ?? null;
    $codigo = codigoErrorGraph(is_array($cuerpo) || is_string($cuerpo) ? $cuerpo : '');
    $subcodigo = null;
    $mensajeMeta = '';
    if (is_array($cuerpo) && isset($cuerpo['error']) && is_array($cuerpo['error'])) {
        $error = $cuerpo['error'];
        if (isset($error['error_subcode'])) {
            $subcodigo = (int) $error['error_subcode'];
        }
        $mensajeMeta = trim((string) ($error['error_user_msg'] ?? $error['message'] ?? ''));
        $detalle = trim((string) ($error['error_data']['details'] ?? ''));
        if ($detalle !== '' && $detalle !== $mensajeMeta) {
            $mensajeMeta = trim($mensajeMeta . ' ' . $detalle);
        }
    }

    $http = (int) ($resultado['http'] ?? 0);
    $red = trim((string) ($resultado['error'] ?? ''));
    $codigoTexto = $codigo !== null ? (string) $codigo : '';

    $ayuda = match ($codigo) {
        131047 => 'Meta rechazó el mensaje con el código 131047: la ventana de atención de 24 horas está cerrada. El cliente no ha escrito a este número en las últimas 24 horas, así que WhatsApp no acepta texto libre. Usa enviar_plantilla con una plantilla en estado APPROVED. No reintentes el texto.',
        131042 => 'Meta rechazó la operación con el código 131042: problema de pago o de elegibilidad de la cuenta de WhatsApp Business. Revisa el método de pago, el límite de gasto y el estado de la cuenta en Meta Business Suite.',
        131026 => 'Meta no pudo entregar el mensaje (código 131026). El número puede no tener WhatsApp, ser inválido o haber bloqueado al negocio.',
        131048 => 'Meta limitó el envío (código 131048) porque el número de negocio tiene una tasa alta de bloqueos o de spam. Baja la frecuencia y revisa la calidad del número.',
        131056 => 'Meta limitó los mensajes a este destinatario (código 131056, pair rate limit). Espera antes de volver a escribirle.',
        130429, 4, 80007 => 'Meta aplicó un límite de frecuencia (código ' . $codigoTexto . '). Espera un momento y reintenta.',
        132000 => 'La plantilla no coincide con los parámetros enviados (código 132000): sobran o faltan variables. Consulta listar_plantillas y reenvía la cantidad exacta.',
        132001 => 'La plantilla no existe, no está aprobada o el idioma no coincide (código 132001). Revisa el nombre y el código de idioma con listar_plantillas.',
        132005 => 'El texto de la plantilla, ya con las variables, supera el límite de Meta (código 132005). Acorta los parámetros.',
        132007 => 'Un parámetro viola el formato de las plantillas (código 132007). Meta no admite saltos de línea, tabuladores ni más de cuatro espacios seguidos dentro de una variable.',
        132012 => 'El formato de los parámetros no coincide con la plantilla (código 132012). Si las variables tienen nombre, usa parametros_nombrados; si son {{1}}, {{2}}, usa parametros en ese orden.',
        132015 => 'La plantilla está en pausa (código 132015). No se puede enviar hasta que Meta la reactive.',
        132016 => 'La plantilla está deshabilitada (código 132016).',
        133010 => 'El número de WhatsApp Business no está registrado en Cloud API (código 133010). Completa el registro del número en el panel de Meta.',
        190 => 'El token de acceso no es válido o caducó (código 190). Genera un token nuevo de usuario del sistema con whatsapp_business_messaging y whatsapp_business_management.',
        10, 200 => 'El token no tiene permiso para esta operación (código ' . $codigoTexto . '). Hace falta whatsapp_business_messaging para enviar y whatsapp_business_management para listar plantillas.',
        100 => 'Meta informó un parámetro inválido (código 100). Revisa el destinatario, el nombre de la plantilla y las variables.',
        368, 131031 => 'La cuenta de WhatsApp Business está restringida o bloqueada (código ' . $codigoTexto . '). Revisa la calidad de la cuenta en Meta Business Suite.',
        default => $codigo !== null
            ? 'Meta rechazó la operación (código ' . $codigoTexto . ').'
            : ($red !== ''
                ? 'No se pudo contactar con la API de Meta.'
                : 'La API de Meta no aceptó la operación.'),
    };

    $extras = [];
    if ($subcodigo) {
        $extras[] = 'Subcódigo ' . $subcodigo . '.';
    }
    if ($mensajeMeta !== '') {
        $extras[] = 'Mensaje de Meta: ' . mcpRecortar($mensajeMeta, 400) . '.';
    }
    if ($http > 0) {
        $extras[] = 'HTTP ' . $http . '.';
    }
    if ($red !== '' && $codigo === null) {
        $extras[] = 'Detalle: ' . mcpRecortar($red, 240) . '.';
    }
    if ($extras === []) {
        return $ayuda;
    }
    return $ayuda . ' ' . implode(' ', $extras);
}

/**
 * @param array{ok?: bool, http?: int, body?: array|string, error?: string} $envio
 */
function mcpTextoEnvioAceptado(string $que, string $destino, array $envio): string
{
    $cuerpo = is_array($envio['body'] ?? null) ? $envio['body'] : [];
    $wamid = '';
    if (isset($cuerpo['messages'][0]['id'])) {
        $wamid = (string) $cuerpo['messages'][0]['id'];
    }
    $simulado = !empty($cuerpo['simulacion']) || $wamid === 'wamid.simulacion';
    $lineas = [];
    if ($simulado) {
        $lineas[] = 'Simulación (WHATSAPP_SIMULAR=1): no se llamó a Meta.';
    } else {
        $lineas[] = 'WhatsApp aceptó el envío.';
    }
    $lineas[] = 'Tipo: ' . $que . '.';
    $lineas[] = 'Destinatario: ' . $destino . '.';
    $lineas[] = 'Phone number ID: ' . envValor('PHONE_NUMBER_ID') . '.';
    if ($wamid !== '') {
        $lineas[] = 'wamid: ' . $wamid . '.';
    }
    return implode("\n", $lineas);
}

/**
 * @param list<string> $valores
 * @param list<string> $nombres solo si $conNombre
 * @return array{0: list<array<string, string>>, 1: ?string}
 */
function mcpParametrosDeTexto(array $valores, bool $conNombre, array $nombres = []): array
{
    $params = [];
    foreach (array_values($valores) as $i => $valor) {
        $original = (string) $valor;
        $limpio = limpiarValorVariablePlantilla($original);
        if ($limpio === '') {
            return [[], 'Una variable quedó vacía. Meta no acepta variables vacías ni una variable que solo tenga saltos de línea.'];
        }
        $parametro = ['type' => 'text', 'text' => $limpio];
        if ($conNombre) {
            $parametro['parameter_name'] = (string) ($nombres[$i] ?? '');
        }
        $params[] = $parametro;
    }
    return [$params, null];
}

// --- definiciones -------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function mcpDefEnviarTexto(): array
{
    return [
        'name'        => 'enviar_texto',
        'title'       => 'Enviar texto de WhatsApp',
        'description' => 'Envía un mensaje de texto real por la WhatsApp Cloud API. Úsala solo cuando la persona que opera el bot lo haya pedido. Solo llega si la ventana de servicio de 24 horas está abierta (el cliente escribió en las últimas 24 horas). Si Meta responde 131047, la ventana está cerrada: no reintentes el texto y usa enviar_plantilla. El código 131042 indica un problema de pago o de elegibilidad de la cuenta.',
        'inputSchema' => [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['to', 'texto'],
            'properties'           => [
                'to' => [
                    'type'        => 'string',
                    'minLength'   => 4,
                    'maxLength'   => 80,
                    'description' => 'Destinatario: número con código de país, solo dígitos (ejemplo 573000000001), o un BSUID (CO.123…). Se aceptan espacios o un + inicial; se normalizan.',
                ],
                'texto' => [
                    'type'        => 'string',
                    'minLength'   => 1,
                    'maxLength'   => 4096,
                    'description' => 'Cuerpo del mensaje. Máximo 4096 caracteres.',
                ],
                'preview_url' => [
                    'type'        => 'boolean',
                    'default'     => false,
                    'description' => 'Si es true, WhatsApp intenta mostrar la vista previa del primer enlace.',
                ],
            ],
        ],
        'annotations' => [
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => false,
            'openWorldHint'   => true,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function mcpDefEnviarPlantilla(): array
{
    return [
        'name'        => 'enviar_plantilla',
        'title'       => 'Enviar plantilla de WhatsApp',
        'description' => 'Envía una plantilla aprobada en WhatsApp Manager. Es el único tipo de mensaje que Meta acepta fuera de la ventana de 24 horas (primer contacto o retomar una conversación cerrada). Úsala solo cuando la persona que opera el bot lo haya pedido. El nombre va en minúsculas tal como está en el administrador (ejemplo aviso_asesor). parametros es la lista en orden para {{1}}, {{2}}; parametros_nombrados es un objeto para plantillas con variables con nombre. No combines los dos. Si la plantilla no está APPROVED, Meta responde 132001, 132015 o 132016.',
        'inputSchema' => [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['to', 'nombre'],
            'properties'           => [
                'to' => [
                    'type'        => 'string',
                    'minLength'   => 4,
                    'maxLength'   => 80,
                    'description' => 'Destinatario: número con código de país (ejemplo 573000000001) o BSUID.',
                ],
                'nombre' => [
                    'type'        => 'string',
                    'minLength'   => 1,
                    'maxLength'   => 512,
                    'pattern'     => '^[a-z0-9_]+$',
                    'x-formato'   => 'El nombre de la plantilla va en minúsculas, números y guion bajo, tal como aparece en WhatsApp Manager (ejemplo: aviso_asesor).',
                    'description' => 'Nombre de la plantilla aprobada, en minúsculas y con guion bajo.',
                ],
                'idioma' => [
                    'type'        => 'string',
                    'default'     => 'es',
                    'minLength'   => 2,
                    'maxLength'   => 10,
                    'pattern'     => '^[A-Za-z]{2,3}([_-][A-Za-z]{2})?$',
                    'x-formato'   => 'idioma debe ser un código como es, es_CO o en_US.',
                    'description' => 'Código de idioma de la plantilla. Por defecto es. es-CO se envía como es_CO.',
                ],
                'parametros' => [
                    'type'        => 'array',
                    'maxItems'    => 20,
                    'items'       => ['type' => 'string', 'maxLength' => 1024],
                    'description' => 'Valores del cuerpo en orden ({{1}}, {{2}}…). Omítelo si la plantilla no tiene variables. No lo combines con parametros_nombrados.',
                ],
                'parametros_nombrados' => [
                    'type'                 => 'object',
                    'additionalProperties' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1024],
                    'description'          => 'Valores del cuerpo por nombre de variable, para plantillas NAMED. No lo combines con parametros.',
                ],
                'parametros_encabezado' => [
                    'type'        => 'array',
                    'maxItems'    => 5,
                    'items'       => ['type' => 'string', 'maxLength' => 1024],
                    'description' => 'Valores del encabezado de texto, en orden. Solo si la plantilla tiene variables en el HEADER.',
                ],
            ],
        ],
        'annotations' => [
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => false,
            'openWorldHint'   => true,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function mcpDefListarPlantillas(): array
{
    return [
        'name'        => 'listar_plantillas',
        'title'       => 'Listar plantillas de la cuenta',
        'description' => 'Lista las plantillas de la cuenta de WhatsApp Business (WABA) y el estado de cada una: APPROVED, PENDING, REJECTED, PAUSED, DISABLED, IN_APPEAL, PENDING_DELETION o LIMIT_EXCEEDED. Necesita WA_WABA_ID y un token con el permiso whatsapp_business_management. No envía mensajes. Sirve para elegir el nombre, el idioma y el número de variables antes de llamar a enviar_plantilla.',
        'inputSchema' => [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'estado' => [
                    'type'        => 'string',
                    'maxLength'   => 32,
                    'description' => 'Filtro opcional: APPROVED, PENDING, REJECTED, PAUSED, DISABLED, IN_APPEAL, PENDING_DELETION o LIMIT_EXCEEDED. Si se omite, se listan todos los estados.',
                ],
                'idioma' => [
                    'type'        => 'string',
                    'maxLength'   => 10,
                    'description' => 'Filtro opcional de idioma (es, es_CO, en_US). es-CO y es_CO se tratan igual.',
                ],
                'limite' => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 100,
                    'default'     => 50,
                    'description' => 'Cuántas plantillas devolver como máximo (1–100, por defecto 50).',
                ],
            ],
        ],
        'annotations' => [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => true,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function mcpDefListarConversaciones(): array
{
    return [
        'name'        => 'listar_conversaciones',
        'title'       => 'Listar conversaciones recientes',
        'description' => 'Lee las conversaciones recientes que el bot guarda en data/conversaciones.json (modo bot o humano, inactividad y, si el CRM está activo, un historial corto). No es el historial completo de WhatsApp y no devuelve cédula, código de verificación ni otros datos del flujo de perfil. No escribe en WhatsApp.',
        'inputSchema' => [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'limite' => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 50,
                    'default'     => 20,
                    'description' => 'Cuántas conversaciones devolver (1–50, por defecto 20), las más recientes primero.',
                ],
            ],
        ],
        'annotations' => [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function mcpDefListarHandoffs(): array
{
    return [
        'name'        => 'listar_handoffs_pendientes',
        'title'       => 'Listar handoffs a un asesor',
        'description' => 'Lista los clientes que pidieron hablar con un asesor y siguen en modo humano (opción 3 del menú), más las conversaciones del CRM en estado pendiente si CRM_HABILITADO=1. No cierra ni toma ninguna conversación. No devuelve datos del flujo de perfil.',
        'inputSchema' => [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => [
                'limite' => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 50,
                    'default'     => 20,
                    'description' => 'Máximo de filas por cada lista (1–50, por defecto 20).',
                ],
            ],
        ],
        'annotations' => [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function mcpDefVerConversacion(): array
{
    return [
        'name'        => 'ver_conversacion',
        'title'       => 'Ver una conversación',
        'description' => 'Muestra el estado de una conversación guardada por el bot (modo, inactividad, historial corto) y, si el CRM está activo y hay un id asociado, los últimos mensajes de esa conversación. No incluye cédula ni códigos de verificación. No escribe en WhatsApp.',
        'inputSchema' => [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['to'],
            'properties'           => [
                'to' => [
                    'type'        => 'string',
                    'minLength'   => 4,
                    'maxLength'   => 80,
                    'description' => 'Número con código de país o BSUID de la conversación.',
                ],
            ],
        ],
        'annotations' => [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ],
    ];
}

// --- envíos -------------------------------------------------------------

/**
 * @param array<string, mixed> $args
 * @return array{error: bool, texto: string}
 */
function mcpHerramientaEnviarTexto(array $args): array
{
    $falta = mcpFaltaToken();
    if ($falta !== null) {
        return mcpFallo($falta);
    }
    [$destino, $errorDestino] = mcpValidarDestinatario((string) $args['to']);
    if ($errorDestino !== null) {
        return mcpFallo($errorDestino);
    }
    $texto = (string) $args['texto'];
    $preview = (bool) ($args['preview_url'] ?? false);
    $envio = enviarTexto($destino, $texto, $preview, null, null);
    if (empty($envio['ok'])) {
        return mcpFallo(mcpExplicarFalloMeta($envio));
    }
    $respuesta = mcpTextoEnvioAceptado('texto', $destino, $envio);
    $respuesta .= "\nLa ventana de 24 horas sigue siendo la regla: este texto solo se entrega si el cliente escribió en las últimas 24 horas.";
    return mcpOk($respuesta);
}

/**
 * @param array<string, mixed> $args
 * @return array{error: bool, texto: string}
 */
function mcpHerramientaEnviarPlantilla(array $args): array
{
    $falta = mcpFaltaToken();
    if ($falta !== null) {
        return mcpFallo($falta);
    }
    [$destino, $errorDestino] = mcpValidarDestinatario((string) $args['to']);
    if ($errorDestino !== null) {
        return mcpFallo($errorDestino);
    }

    $nombre = (string) $args['nombre'];
    $idioma = str_replace('-', '_', trim((string) ($args['idioma'] ?? 'es')));
    $posicionales = isset($args['parametros']) && is_array($args['parametros']) ? $args['parametros'] : [];
    $nombrados = isset($args['parametros_nombrados']) && is_array($args['parametros_nombrados']) ? $args['parametros_nombrados'] : [];
    $encabezado = isset($args['parametros_encabezado']) && is_array($args['parametros_encabezado']) ? $args['parametros_encabezado'] : [];

    if ($posicionales !== [] && $nombrados !== []) {
        return mcpFallo('Usa parametros ({{1}}, {{2}}…) o parametros_nombrados, no los dos a la vez.');
    }

    $conNombre = $nombrados !== [];
    if ($conNombre) {
        $valores = array_values($nombrados);
        $nombres = array_map('strval', array_keys($nombrados));
    } else {
        $valores = array_map('strval', $posicionales);
        $nombres = [];
    }
    [$paramsCuerpo, $errorCuerpo] = mcpParametrosDeTexto($valores, $conNombre, $nombres);
    if ($errorCuerpo !== null) {
        return mcpFallo($errorCuerpo);
    }
    [$paramsEnc, $errorEnc] = mcpParametrosDeTexto(array_map('strval', $encabezado), false);
    if ($errorEnc !== null) {
        return mcpFallo($errorEnc);
    }

    $componentes = [];
    if ($paramsEnc !== []) {
        $componentes[] = ['type' => 'header', 'parameters' => $paramsEnc];
    }
    if ($paramsCuerpo !== []) {
        $componentes[] = ['type' => 'body', 'parameters' => $paramsCuerpo];
    }

    $envio = enviarPlantilla($destino, $nombre, $idioma, $componentes, null);
    if (empty($envio['ok'])) {
        return mcpFallo(mcpExplicarFalloMeta($envio));
    }
    $respuesta = mcpTextoEnvioAceptado('plantilla ' . $nombre . ' (' . $idioma . ')', $destino, $envio);
    $respuesta .= "\nLas plantillas aprobadas se pueden enviar con la ventana de 24 horas cerrada. El texto libre no.";
    return mcpOk($respuesta);
}

// --- plantillas ---------------------------------------------------------

/**
 * @return array{ok: bool, http: int, body?: array|string, error?: string, plantillas: list<array<string, mixed>>}
 */
function mcpDescargarPlantillas(string $wabaId, string $estado): array
{
    $resumenes = [];
    $despues = '';
    for ($pagina = 0; $pagina < 30; $pagina++) {
        $query = [
            'fields' => 'name,language,status,category,parameter_format,components',
            'limit'  => 100,
        ];
        if ($estado !== '') {
            $query['status'] = $estado;
        }
        if ($despues !== '') {
            $query['after'] = $despues;
        }
        $respuesta = graphGet(rawurlencode($wabaId) . '/message_templates', $query);
        if (empty($respuesta['ok']) || !is_array($respuesta['body'])) {
            $respuesta['plantillas'] = [];
            return $respuesta;
        }
        foreach ((array) ($respuesta['body']['data'] ?? []) as $plantilla) {
            if (!is_array($plantilla)) {
                continue;
            }
            $resumen = resumirPlantillaMeta($plantilla);
            $resumen['estado'] = strtoupper((string) ($plantilla['status'] ?? ($estado !== '' ? $estado : '')));
            $resumenes[] = $resumen;
        }
        $despues = (string) ($respuesta['body']['paging']['cursors']['after'] ?? '');
        if ($despues === '' || empty($respuesta['body']['paging']['next'])) {
            break;
        }
    }
    return ['ok' => true, 'http' => 200, 'plantillas' => $resumenes];
}

function mcpIdiomaIgual(string $a, string $b): bool
{
    $normal = static function (string $codigo): string {
        return strtolower(str_replace('-', '_', trim($codigo)));
    };
    return $normal($a) === $normal($b);
}

/**
 * @param array<string, mixed> $args
 * @return array{error: bool, texto: string}
 */
function mcpHerramientaListarPlantillas(array $args): array
{
    if (!mcpCredencialLista('WHATSAPP_TOKEN')) {
        return mcpFallo('Falta WHATSAPP_TOKEN para consultar las plantillas.');
    }
    $waba = envValor('WA_WABA_ID');
    if (!mcpCredencialLista('WA_WABA_ID') || preg_match('/^[0-9]+$/', $waba) !== 1) {
        return mcpFallo('Falta WA_WABA_ID (el ID numérico de la cuenta de WhatsApp Business). Sin él no se pueden listar las plantillas. El token además necesita el permiso whatsapp_business_management.');
    }

    $permitidos = ['APPROVED', 'PENDING', 'REJECTED', 'PAUSED', 'DISABLED', 'IN_APPEAL', 'PENDING_DELETION', 'LIMIT_EXCEEDED'];
    $estado = strtoupper(trim((string) ($args['estado'] ?? '')));
    if ($estado !== '' && !in_array($estado, $permitidos, true)) {
        return mcpFallo('estado debe ser uno de: ' . implode(', ', $permitidos) . '. Omítelo para listar todos.');
    }
    $idioma = trim((string) ($args['idioma'] ?? ''));
    $limite = (int) ($args['limite'] ?? 50);

    $descarga = mcpDescargarPlantillas($waba, $estado);
    if (empty($descarga['ok'])) {
        return mcpFallo(mcpExplicarFalloMeta($descarga));
    }

    $filas = [];
    foreach ($descarga['plantillas'] as $plantilla) {
        if ($idioma !== '' && !mcpIdiomaIgual((string) ($plantilla['idioma'] ?? ''), $idioma)) {
            continue;
        }
        if ($estado !== '' && strtoupper((string) ($plantilla['estado'] ?? '')) !== $estado) {
            continue;
        }
        $filas[] = $plantilla;
    }

    $total = count($filas);
    $visibles = array_slice($filas, 0, $limite);
    if ($total === 0) {
        $filtro = $estado !== '' ? ' con estado ' . $estado : '';
        $filtroIdioma = $idioma !== '' ? ' e idioma ' . $idioma : '';
        return mcpOk('No hay plantillas' . $filtro . $filtroIdioma . ' en esta cuenta de WhatsApp Business.');
    }

    $lineas = [];
    $lineas[] = 'Plantillas: ' . $total . ($total > count($visibles) ? ' (se muestran ' . count($visibles) . ')' : '') . '.';
    $lineas[] = '';
    foreach ($visibles as $plantilla) {
        $enviable = !empty($plantilla['enviable']);
        $nombres = isset($plantilla['nombres_variables_cuerpo']) && is_array($plantilla['nombres_variables_cuerpo'])
            ? $plantilla['nombres_variables_cuerpo']
            : [];
        $vars = $nombres === []
            ? 'sin variables en el cuerpo'
            : count($nombres) . ' variable(s) en el cuerpo: ' . implode(', ', array_map('strval', $nombres));
        $lineas[] = '- ' . ($plantilla['nombre'] ?? '')
            . ' (' . ($plantilla['idioma'] ?? '') . ')'
            . ' — ' . ($plantilla['estado'] ?? '')
            . ' — ' . ($plantilla['categoria'] ?? '')
            . ' — ' . ($enviable ? 'enviable por enviar_plantilla' : 'no enviable por aquí');
        if (!$enviable && !empty($plantilla['motivo_no_enviable'])) {
            $lineas[] = '  Motivo: ' . $plantilla['motivo_no_enviable'];
        }
        $lineas[] = '  ' . $vars . '.';
        $muestra = trim((string) ($plantilla['texto_muestra'] ?? ''));
        if ($muestra !== '') {
            $lineas[] = '  Cuerpo: ' . mcpRecortar($muestra, 240);
        }
    }
    $lineas[] = '';
    $lineas[] = 'Solo las que están APPROVED se pueden enviar. enviar_plantilla no cubre encabezados de imagen, vídeo o documento ni botones con URL variable.';
    return mcpOk(implode("\n", $lineas));
}

// --- conversaciones y handoffs ------------------------------------------

/**
 * @param array<string, mixed> $sesion
 */
function mcpMarcaTiempoSesion(array $sesion): int
{
    $mejor = 0;
    foreach (['ultima_actividad', 'ultima_mensaje_cliente', 'ultima_mensaje_bot', 'desde'] as $campo) {
        $marca = (string) ($sesion[$campo] ?? '');
        if ($marca === '') {
            continue;
        }
        $ts = strtotime($marca);
        if ($ts !== false && $ts > $mejor) {
            $mejor = $ts;
        }
    }
    return $mejor;
}

/**
 * @return list<array{clave: string, sesion: array<string, mixed>, ts: int}>
 */
function mcpSesionesOrdenadas(): array
{
    $filas = [];
    foreach (almacenConversaciones()->listar() as $clave => $sesion) {
        if (!is_array($sesion)) {
            continue;
        }
        $filas[] = [
            'clave'  => (string) $clave,
            'sesion' => $sesion,
            'ts'     => mcpMarcaTiempoSesion($sesion),
        ];
    }
    usort($filas, static function (array $a, array $b): int {
        return $b['ts'] <=> $a['ts'];
    });
    return $filas;
}

/**
 * @param array<string, mixed> $sesion
 * @return list<array{direccion: string, autor: string, texto: string, fecha: string}>
 */
function mcpHistorialCorto(array $sesion, int $max): array
{
    $crudo = isset($sesion['crm_historial']) && is_array($sesion['crm_historial']) ? $sesion['crm_historial'] : [];
    $salida = [];
    foreach (array_slice($crudo, -$max) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $salida[] = [
            'direccion' => (string) ($item['d'] ?? ''),
            'autor'     => (string) ($item['a'] ?? ''),
            'texto'     => mcpRecortar((string) ($item['t'] ?? ''), 240),
            'fecha'     => (string) ($item['f'] ?? ''),
        ];
    }
    return $salida;
}

/**
 * @param array<string, mixed> $sesion
 */
function mcpTextoSesion(string $clave, array $sesion, bool $detalle): string
{
    $id = normalizarIdentificador((string) ($sesion['identificador'] ?? $sesion['telefono'] ?? $clave));
    if ($id === '') {
        $id = $clave;
    }
    $nombre = trim((string) ($sesion['nombre'] ?? ''));
    $modo = (string) ($sesion['modo'] ?? 'bot');
    if ($modo === '') {
        $modo = 'bot';
    }
    $humanoActivo = $modo === 'humano' && !modoHumanoVencido($sesion);
    $etiquetaModo = $modo === 'humano'
        ? ($humanoActivo ? 'humano (activo)' : 'humano (plazo vencido)')
        : 'bot';

    $lineas = [];
    $lineas[] = $id . ($nombre !== '' ? ' — ' . $nombre : ' — sin nombre');
    $lineas[] = '  Modo: ' . $etiquetaModo . '.';
    $estado = trim((string) ($sesion['estado'] ?? ''));
    if ($estado !== '') {
        $lineas[] = '  Inactividad: ' . $estado . '.';
    }
    $turno = trim((string) ($sesion['ultimo_turno'] ?? ''));
    $cuandoCliente = trim((string) ($sesion['ultima_mensaje_cliente'] ?? ''));
    if ($turno !== '' || $cuandoCliente !== '') {
        $lineas[] = '  Último turno: ' . ($turno !== '' ? $turno : 'desconocido')
            . ($cuandoCliente !== '' ? ' (último mensaje del cliente: ' . $cuandoCliente . ')' : '') . '.';
    }
    $actividad = trim((string) ($sesion['ultima_actividad'] ?? ''));
    if ($actividad !== '') {
        $lineas[] = '  Última actividad del modo humano: ' . $actividad . '.';
    }
    $crmId = (int) ($sesion['crm_conversacion_id'] ?? 0);
    if ($crmId > 0) {
        $lineas[] = '  Conversación CRM: #' . $crmId . '.';
    }

    $historial = mcpHistorialCorto($sesion, $detalle ? 8 : 1);
    if ($historial === []) {
        if ($detalle) {
            $lineas[] = '  Sin historial corto guardado (solo se copia si el CRM está habilitado).';
        }
    } elseif ($detalle) {
        $lineas[] = '  Historial corto:';
        foreach ($historial as $item) {
            $quien = $item['autor'] !== '' ? $item['autor'] : $item['direccion'];
            $fecha = $item['fecha'] !== '' ? $item['fecha'] . ' ' : '';
            $lineas[] = '  - ' . $fecha . $quien . ': ' . $item['texto'];
        }
    } else {
        $ultimo = $historial[count($historial) - 1];
        $lineas[] = '  Último texto guardado: ' . $ultimo['texto'];
    }
    return implode("\n", $lineas);
}

/**
 * @param array<string, mixed> $args
 * @return array{error: bool, texto: string}
 */
function mcpHerramientaListarConversaciones(array $args): array
{
    $limite = (int) ($args['limite'] ?? 20);
    $filas = mcpSesionesOrdenadas();
    if ($filas === []) {
        return mcpOk('No hay conversaciones en el almacén local del bot (data/conversaciones.json). Esto no consulta el historial de la app de WhatsApp.');
    }
    $total = count($filas);
    $visibles = array_slice($filas, 0, $limite);
    $lineas = [];
    $lineas[] = 'Conversaciones recientes en el almacén local: ' . $total
        . ($total > count($visibles) ? ' (se muestran ' . count($visibles) . ')' : '') . '.';
    $lineas[] = '';
    $n = 1;
    foreach ($visibles as $fila) {
        $lineas[] = $n . '. ' . mcpTextoSesion($fila['clave'], $fila['sesion'], false);
        $lineas[] = '';
        $n++;
    }
    $lineas[] = 'No se incluyen cédula, códigos de verificación ni el historial completo de WhatsApp. Para el detalle de una, usa ver_conversacion.';
    return mcpOk(trim(implode("\n", $lineas)));
}

/**
 * @param array<string, mixed> $args
 * @return array{error: bool, texto: string}
 */
function mcpHerramientaListarHandoffs(array $args): array
{
    $limite = (int) ($args['limite'] ?? 20);
    $activos = [];
    foreach (mcpSesionesOrdenadas() as $fila) {
        $sesion = $fila['sesion'];
        if (($sesion['modo'] ?? '') !== 'humano') {
            continue;
        }
        if (modoHumanoVencido($sesion)) {
            continue;
        }
        $activos[] = $fila;
    }
    $activos = array_slice($activos, 0, $limite);

    $lineas = [];
    $lineas[] = 'Handoffs a un asesor';
    $lineas[] = '';
    if ($activos === []) {
        $lineas[] = 'Modo humano (almacén local): no hay clientes esperando a un asesor ahora mismo.';
    } else {
        $lineas[] = 'Modo humano (almacén local): ' . count($activos) . '.';
        foreach ($activos as $fila) {
            $lineas[] = '- ' . mcpTextoSesion($fila['clave'], $fila['sesion'], false);
        }
    }
    $lineas[] = '';
    $lineas[] = mcpTextoHandoffsCrm($limite);
    $lineas[] = '';
    $lineas[] = 'Listar no cierra el modo humano ni toma la conversación en el CRM.';
    return mcpOk(trim(implode("\n", $lineas)));
}

function mcpTextoHandoffsCrm(int $limite): string
{
    if (!function_exists('crmHabilitado') || !crmHabilitado()) {
        return 'CRM: apagado (CRM_HABILITADO no es 1). No se consultaron conversaciones en estado pendiente.';
    }
    try {
        $filas = crmRepo()->listarConversaciones('pendiente', $limite);
    } catch (Throwable $e) {
        mcpLog('error', 'No se pudo leer el CRM (' . $e::class . ').');
        registrarLog('error', 'MCP: no se pudo leer el CRM', ['error' => $e->getMessage()]);
        return 'CRM: no se pudo consultar. Revisa la conexión y logs/whatsapp.log. El listado local de arriba sigue siendo válido.';
    }
    if ($filas === []) {
        return 'CRM en estado pendiente: no hay conversaciones.';
    }
    $lineas = ['CRM en estado pendiente: ' . count($filas) . '.'];
    foreach ($filas as $fila) {
        if (!is_array($fila)) {
            continue;
        }
        $nombre = trim((string) ($fila['nombre'] ?? ''));
        $ultimo = trim((string) ($fila['ultimo_mensaje'] ?? ''));
        $lineas[] = '- #' . (int) ($fila['id'] ?? 0)
            . ' ' . (string) ($fila['wa_id'] ?? '')
            . ($nombre !== '' ? ' — ' . $nombre : '')
            . ' — actualizada ' . (string) ($fila['actualizada'] ?? '')
            . ($ultimo !== '' ? ' — último mensaje: ' . mcpRecortar($ultimo, 160) : '');
    }
    return implode("\n", $lineas);
}

/**
 * @param array<string, mixed> $args
 * @return array{error: bool, texto: string}
 */
function mcpHerramientaVerConversacion(array $args): array
{
    [$destino, $errorDestino] = mcpValidarDestinatario((string) $args['to']);
    if ($errorDestino !== null) {
        return mcpFallo($errorDestino);
    }
    $sesion = almacenConversaciones()->obtener($destino);
    if ($sesion === null) {
        return mcpFallo('No hay una conversación guardada para ' . $destino . ' en el almacén local del bot.');
    }
    $texto = "Conversación\n\n" . mcpTextoSesion($destino, $sesion, true);
    $crmId = (int) ($sesion['crm_conversacion_id'] ?? 0);
    $extra = mcpTextoMensajesCrm($crmId);
    if ($extra !== '') {
        $texto .= "\n\n" . $extra;
    }
    return mcpOk($texto);
}

function mcpTextoMensajesCrm(int $id): string
{
    if ($id <= 0 || !function_exists('crmHabilitado') || !crmHabilitado()) {
        return '';
    }
    try {
        $repo = crmRepo();
        $conv = $repo->obtenerConversacion($id);
        if ($conv === null) {
            return 'CRM: la conversación #' . $id . ' no existe.';
        }
        $mensajes = $repo->listarMensajes($id, 0, 30);
    } catch (Throwable $e) {
        mcpLog('error', 'No se pudo leer mensajes del CRM (' . $e::class . ').');
        registrarLog('error', 'MCP: no se pudo leer mensajes del CRM', ['error' => $e->getMessage()]);
        return 'CRM: no se pudieron leer los mensajes. Revisa logs/whatsapp.log.';
    }
    $lineas = [];
    $lineas[] = 'CRM #' . $id . ' — estado ' . (string) ($conv['estado'] ?? '') . '.';
    if ($mensajes === []) {
        $lineas[] = 'Sin mensajes guardados en el CRM.';
        return implode("\n", $lineas);
    }
    $lineas[] = 'Últimos mensajes del CRM:';
    foreach (array_slice($mensajes, -15) as $mensaje) {
        if (!is_array($mensaje)) {
            continue;
        }
        $lineas[] = '- ' . (string) ($mensaje['fecha'] ?? '')
            . ' ' . (string) ($mensaje['autor'] ?? $mensaje['direccion'] ?? '')
            . ': ' . mcpRecortar((string) ($mensaje['texto'] ?? ''), 240);
    }
    return implode("\n", $lineas);
}
