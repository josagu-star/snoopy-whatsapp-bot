<?php
/**
 * Pruebas del servidor MCP: saludo JSON-RPC, tools/list y las herramientas
 * con la capa HTTP de Graph sustituida. No llama a Meta.
 *
 *   php mcp-server/probar.php
 */

declare(strict_types=1);

$fallos = 0;
$ok = 0;

function esperar(bool $condicion, string $titulo, $detalle = null): void
{
    global $fallos, $ok;
    if ($condicion) {
        $ok++;
        echo "  OK  {$titulo}\n";
        return;
    }
    $fallos++;
    echo "  FALLO  {$titulo}\n";
    if ($detalle !== null) {
        $texto = is_string($detalle) ? $detalle : json_encode($detalle, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        echo '        ' . $texto . "\n";
    }
}

$dirDatos = sys_get_temp_dir() . '/snoopy-mcp-pruebas-' . getmypid();
@mkdir($dirDatos, 0700, true);

$tokenPrueba = 'token-de-prueba-unico';
$phonePrueba = '100000000000001';
$wabaPrueba = '200000000000002';

putenv('WHATSAPP_TOKEN=' . $tokenPrueba);
putenv('PHONE_NUMBER_ID=' . $phonePrueba);
putenv('WA_WABA_ID=' . $wabaPrueba);
putenv('GRAPH_API_VERSION=v27.0');
putenv('MCP_SIN_RED=1');
putenv('CRM_HABILITADO=0');
putenv('DATA_DIR=' . $dirDatos);
putenv('ASESOR_HORAS_RETORNO=24');
$_ENV['WHATSAPP_TOKEN'] = $tokenPrueba;
$_ENV['PHONE_NUMBER_ID'] = $phonePrueba;
$_ENV['WA_WABA_ID'] = $wabaPrueba;
$_ENV['DATA_DIR'] = $dirDatos;
$_ENV['MCP_SIN_RED'] = '1';
$_ENV['CRM_HABILITADO'] = '0';

require_once __DIR__ . '/protocolo.php';

$ahora = date('Y-m-d H:i:s');
$secretoOtp = 'OTP_SECRETO_PRUEBA_9f3a';
$secretoCedula = 'CEDULA_SECRETA_445566';
$secretoCorreo = 'correo-secreto-prueba@example.com';

file_put_contents($dirDatos . '/conversaciones.json', json_encode([
    '573009990001' => [
        'telefono'                  => '573009990001',
        'identificador'             => '573009990001',
        'nombre'                    => 'Ana Prueba',
        'modo'                      => 'humano',
        'desde'                     => $ahora,
        'ultima_actividad'          => $ahora,
        'estado'                    => 'activa',
        'ultimo_turno'              => 'cliente',
        'ultima_mensaje_cliente'    => $ahora,
        'otp_hash'                  => $secretoOtp,
        'perfil_cedula'             => $secretoCedula,
        'perfil_correo_registrado'  => $secretoCorreo,
        'crm_historial'             => [
            ['d' => 'entrante', 'a' => 'cliente', 't' => 'Quiero un asesor', 'f' => $ahora],
        ],
    ],
    '573009990002' => [
        'telefono'               => '573009990002',
        'identificador'          => '573009990002',
        'nombre'                 => 'Luis Prueba',
        'modo'                   => 'bot',
        'estado'                 => 'activa',
        'ultimo_turno'           => 'bot',
        'ultima_mensaje_cliente' => $ahora,
        'otp_hash'               => $secretoOtp,
    ],
    '573009990003' => [
        'telefono'         => '573009990003',
        'identificador'    => '573009990003',
        'nombre'           => 'Nuria Vencida',
        'modo'             => 'humano',
        'desde'            => '2020-01-01 00:00:00',
        'ultima_actividad' => '2020-01-01 00:00:00',
        'estado'           => 'activa',
    ],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

/**
 * @param array<string, mixed> $params
 * @return array<string, mixed>|null
 */
function rpc(McpSesion $sesion, ?int $id, string $metodo, array $params = []): ?array
{
    $mensaje = ['jsonrpc' => '2.0', 'method' => $metodo];
    if ($id !== null) {
        $mensaje['id'] = $id;
    }
    if ($params !== []) {
        $mensaje['params'] = $params;
    }
    $linea = mcpProcesarLinea((string) json_encode($mensaje), $sesion);
    if ($linea === null) {
        return null;
    }
    esperar(strpos($linea, "\n") === false, "la respuesta de $metodo es una sola línea");
    $dec = json_decode($linea, true);
    return is_array($dec) ? $dec : ['_crudo' => $linea];
}

function textoResultado(array $respuesta): string
{
    $contenido = $respuesta['result']['content'] ?? null;
    if (!is_array($contenido) || !isset($contenido[0]['text'])) {
        return '';
    }
    return (string) $contenido[0]['text'];
}

echo "Protocolo en el mismo proceso\n";

$sesionFria = new McpSesion();
$antes = rpc($sesionFria, 7, 'tools/list');
esperar(is_array($antes) && ($antes['error']['code'] ?? null) === -32002, 'tools/list antes de initialize responde -32002', $antes);

$sesion = new McpSesion();
$init = rpc($sesion, 1, 'initialize', [
    'protocolVersion' => '2025-06-18',
    'capabilities'    => new stdClass(),
    'clientInfo'      => ['name' => 'prueba', 'version' => '0'],
]);
esperar(is_array($init) && ($init['result']['protocolVersion'] ?? '') === '2025-06-18', 'initialize devuelve la revisión pedida', $init);
esperar(($init['result']['serverInfo']['name'] ?? '') === 'snoopy-whatsapp', 'serverInfo.name es snoopy-whatsapp');
esperar(($init['result']['capabilities']['tools']['listChanged'] ?? null) === false, 'anuncia la capacidad tools');
esperar(strpos((string) ($init['result']['instructions'] ?? ''), '131047') !== false, 'las instrucciones mencionan el error 131047');
esperar($sesion->inicializada === true, 'la sesión queda inicializada');

$aviso = rpc($sesion, null, 'notifications/initialized');
esperar($aviso === null, 'notifications/initialized no tiene respuesta');

$desconocida = rpc($sesion, 8, 'no/existe');
esperar(($desconocida['error']['code'] ?? null) === -32601, 'un método desconocido responde -32601', $desconocida);

$ping = rpc($sesion, 9, 'ping');
esperar(is_array($ping) && array_key_exists('result', $ping) && $ping['result'] === [], 'ping responde un objeto vacío', $ping);
// json_decode de {} es []. Comprobamos que la línea codificada era {}.
$lineaPing = mcpProcesarLinea('{"jsonrpc":"2.0","id":9,"method":"ping"}', $sesion);
esperar(is_string($lineaPing) && strpos($lineaPing, '"result":{}') !== false, 'ping se codifica como result {}', $lineaPing);

$parse = mcpProcesarLinea('{esto no es json', $sesion);
$parseDec = json_decode((string) $parse, true);
esperar(is_array($parseDec) && ($parseDec['error']['code'] ?? null) === -32700 && array_key_exists('id', $parseDec) && $parseDec['id'] === null, 'JSON inválido responde -32700 con id null', $parse);

$versionRara = rpc(new McpSesion(), 1, 'initialize', ['protocolVersion' => '2099-01-01']);
esperar(($versionRara['result']['protocolVersion'] ?? '') === '2025-11-25', 'una revisión desconocida se contesta con 2025-11-25', $versionRara);

$lista = rpc($sesion, 2, 'tools/list');
$tools = $lista['result']['tools'] ?? null;
$nombres = [];
if (is_array($tools)) {
    foreach ($tools as $tool) {
        if (is_array($tool)) {
            $nombres[] = (string) ($tool['name'] ?? '');
        }
    }
}
$esperados = [
    'enviar_texto',
    'enviar_plantilla',
    'listar_plantillas',
    'listar_conversaciones',
    'listar_handoffs_pendientes',
    'ver_conversacion',
];
esperar($nombres === $esperados, 'tools/list devuelve las seis herramientas', $nombres);

$esquemasBien = is_array($tools);
$sinClavesInternas = true;
if (is_array($tools)) {
    foreach ($tools as $tool) {
        $esquema = is_array($tool) ? ($tool['inputSchema'] ?? null) : null;
        if (!is_array($esquema) || ($esquema['type'] ?? '') !== 'object' || !isset($esquema['properties']) || !is_string($tool['description'] ?? null) || $tool['description'] === '') {
            $esquemasBien = false;
        }
        $codificado = json_encode($tool);
        if (!is_string($codificado) || strpos($codificado, 'x-formato') !== false) {
            $sinClavesInternas = false;
        }
    }
}
esperar($esquemasBien, 'cada herramienta trae description e inputSchema de tipo object');
esperar($sinClavesInternas, 'el esquema publicado no incluye claves x-formato');
$descTexto = '';
if (is_array($tools)) {
    foreach ($tools as $tool) {
        if (is_array($tool) && ($tool['name'] ?? '') === 'enviar_texto') {
            $descTexto = (string) $tool['description'];
        }
    }
}
esperar(strpos($descTexto, '24 horas') !== false && strpos($descTexto, '131047') !== false, 'enviar_texto documenta la ventana de 24 horas');

$llamadasHttp = 0;
$GLOBALS['whatsapp_enviar_http'] = static function () use (&$llamadasHttp): array {
    $llamadasHttp++;
    return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.NO']]]];
};
$invalida = rpc($sesion, 3, 'tools/call', [
    'name'      => 'enviar_texto',
    'arguments' => ['to' => '573009990001'],
]);
esperar(($invalida['result']['isError'] ?? null) === true, 'faltar texto es un error de herramienta', $invalida);
esperar(strpos(textoResultado((array) $invalida), 'texto') !== false, 'el error de validación nombra el campo');
esperar($llamadasHttp === 0, 'la validación no llama a Graph');

$ajena = rpc($sesion, 4, 'tools/call', [
    'name'      => 'enviar_texto',
    'arguments' => ['to' => '573009990001', 'texto' => 'Hola', 'otro' => 1],
]);
esperar(($ajena['result']['isError'] ?? null) === true && strpos(textoResultado((array) $ajena), 'otro') !== false, 'un campo desconocido se rechaza', $ajena);
esperar($llamadasHttp === 0, 'el campo desconocido tampoco llama a Graph');

$desconocidaTool = rpc($sesion, 5, 'tools/call', ['name' => 'no_existe', 'arguments' => []]);
esperar(($desconocidaTool['error']['code'] ?? null) === -32602, 'una herramienta desconocida es -32602', $desconocidaTool);

$capturado = null;
$GLOBALS['whatsapp_enviar_http'] = static function (array $payload, string $phoneId) use (&$capturado): array {
    $capturado = ['payload' => $payload, 'phone' => $phoneId];
    return [
        'ok'   => true,
        'http' => 200,
        'body' => ['messages' => [['id' => 'wamid.PRUEBA123']]],
    ];
};
$envio = rpc($sesion, 6, 'tools/call', [
    'name'      => 'enviar_texto',
    'arguments' => ['to' => '+57 300 999 0001', 'texto' => 'Hola Ana', 'preview_url' => true],
]);
esperar(($envio['result']['isError'] ?? null) === false, 'enviar_texto con mock acepta el mensaje', $envio);
$textoEnvio = textoResultado((array) $envio);
esperar(strpos($textoEnvio, 'wamid.PRUEBA123') !== false, 'la respuesta incluye el wamid');
esperar(strpos($textoEnvio, '24 horas') !== false, 'el éxito recuerda la ventana de 24 horas');
esperar(strpos($textoEnvio, $tokenPrueba) === false, 'la respuesta no incluye el token');
esperar(is_array($capturado) && ($capturado['payload']['to'] ?? '') === '573009990001', 'normaliza el destinatario', $capturado);
esperar(is_array($capturado) && ($capturado['payload']['text']['body'] ?? '') === 'Hola Ana', 'envía el cuerpo');
esperar(is_array($capturado) && ($capturado['payload']['text']['preview_url'] ?? null) === true, 'respeta preview_url');
esperar(is_array($capturado) && $capturado['phone'] === $phonePrueba, 'usa el Phone number ID configurado');
$jsonPayload = json_encode($capturado);
esperar(is_string($jsonPayload) && strpos($jsonPayload, $tokenPrueba) === false, 'el payload no lleva el token');

$GLOBALS['whatsapp_enviar_http'] = static function (): array {
    return [
        'ok'   => false,
        'http' => 400,
        'body' => [
            'error' => [
                'message'        => 'Re-engagement message',
                'code'           => 131047,
                'error_user_msg' => 'More than 24 hours have passed since the customer last replied.',
            ],
        ],
    ];
};
$fuera = rpc($sesion, 10, 'tools/call', [
    'name'      => 'enviar_texto',
    'arguments' => ['to' => '573009990001', 'texto' => '¿Sigues ahí?'],
]);
$textoFuera = textoResultado((array) $fuera);
esperar(($fuera['result']['isError'] ?? null) === true, '131047 no tumba el proceso: isError true', $fuera);
esperar(strpos($textoFuera, '131047') !== false && strpos($textoFuera, '24 horas') !== false, '131047 explica la ventana de 24 horas', $textoFuera);
esperar(strpos($textoFuera, 'enviar_plantilla') !== false, '131047 sugiere enviar_plantilla');

$GLOBALS['whatsapp_enviar_http'] = static function (): array {
    return [
        'ok'   => false,
        'http' => 400,
        'body' => [
            'error' => [
                'message'        => 'Business eligibility payment issue',
                'code'           => 131042,
                'error_user_msg' => 'Message failed to send because there were one or more errors related to your payment method.',
            ],
        ],
    ];
};
$pago = rpc($sesion, 11, 'tools/call', [
    'name'      => 'enviar_texto',
    'arguments' => ['to' => '573009990001', 'texto' => 'Hola'],
]);
$textoPago = textoResultado((array) $pago);
esperar(($pago['result']['isError'] ?? null) === true && strpos($textoPago, '131042') !== false && (strpos($textoPago, 'pago') !== false || strpos($textoPago, 'Pago') !== false), '131042 explica el problema de pago', $textoPago);

$plantillaPayload = null;
$GLOBALS['whatsapp_enviar_http'] = static function (array $payload) use (&$plantillaPayload): array {
    $plantillaPayload = $payload;
    return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.PLANTILLA']]]];
};
$plantilla = rpc($sesion, 12, 'tools/call', [
    'name'      => 'enviar_plantilla',
    'arguments' => [
        'to'         => '573009990001',
        'nombre'     => 'aviso_asesor',
        'idioma'     => 'es-CO',
        'parametros' => ['Ana', '573009990001'],
    ],
]);
esperar(($plantilla['result']['isError'] ?? null) === false && strpos(textoResultado((array) $plantilla), 'wamid.PLANTILLA') !== false, 'enviar_plantilla acepta el mock', $plantilla);
esperar(is_array($plantillaPayload) && ($plantillaPayload['type'] ?? '') === 'template', 'el payload es una plantilla', $plantillaPayload);
esperar(is_array($plantillaPayload) && ($plantillaPayload['template']['name'] ?? '') === 'aviso_asesor', 'usa el nombre de la plantilla');
esperar(is_array($plantillaPayload) && ($plantillaPayload['template']['language']['code'] ?? '') === 'es_CO', 'normaliza es-CO a es_CO');
$paramsCuerpo = $plantillaPayload['template']['components'][0]['parameters'] ?? null;
esperar(is_array($paramsCuerpo) && ($paramsCuerpo[0]['text'] ?? '') === 'Ana' && ($paramsCuerpo[1]['text'] ?? '') === '573009990001', 'arma los parámetros del cuerpo en orden', $paramsCuerpo);

$llamadasPlantilla = 0;
$GLOBALS['whatsapp_enviar_http'] = static function () use (&$llamadasPlantilla): array {
    $llamadasPlantilla++;
    return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.NO']]]];
};
$nombreMalo = rpc($sesion, 13, 'tools/call', [
    'name'      => 'enviar_plantilla',
    'arguments' => ['to' => '573009990001', 'nombre' => 'Aviso Asesor'],
]);
esperar(($nombreMalo['result']['isError'] ?? null) === true && $llamadasPlantilla === 0, 'un nombre de plantilla inválido no llama a Graph', $nombreMalo);

$mezcla = rpc($sesion, 14, 'tools/call', [
    'name'      => 'enviar_plantilla',
    'arguments' => [
        'to'                   => '573009990001',
        'nombre'               => 'aviso_asesor',
        'parametros'           => ['Ana'],
        'parametros_nombrados' => ['nombre' => 'Ana'],
    ],
]);
esperar(($mezcla['result']['isError'] ?? null) === true && $llamadasPlantilla === 0, 'no se mezclan parámetros posicionales y con nombre', $mezcla);

$GLOBALS['whatsapp_enviar_http'] = static function (array $payload) use (&$plantillaPayload): array {
    $plantillaPayload = $payload;
    return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.NOMBRADA']]]];
};
$nombrada = rpc($sesion, 15, 'tools/call', [
    'name'      => 'enviar_plantilla',
    'arguments' => [
        'to'                   => '573009990001',
        'nombre'               => 'seguimiento',
        'parametros_nombrados' => ['nombre' => 'Ana'],
    ],
]);
$paramNombrado = $plantillaPayload['template']['components'][0]['parameters'][0] ?? null;
esperar(($nombrada['result']['isError'] ?? null) === false && is_array($paramNombrado) && ($paramNombrado['parameter_name'] ?? '') === 'nombre' && ($paramNombrado['text'] ?? '') === 'Ana', 'parametros_nombrados envía parameter_name', $paramNombrado);

$GLOBALS['whatsapp_enviar_http'] = static function (): array {
    return [
        'ok'   => false,
        'http' => 404,
        'body' => ['error' => ['message' => 'Template name does not exist in the translation', 'code' => 132001]],
    ];
};
$noExiste = rpc($sesion, 16, 'tools/call', [
    'name'      => 'enviar_plantilla',
    'arguments' => ['to' => '573009990001', 'nombre' => 'aviso_asesor'],
]);
$textoNoExiste = textoResultado((array) $noExiste);
esperar(($noExiste['result']['isError'] ?? null) === true && strpos($textoNoExiste, '132001') !== false, '132001 se explica sin tumbar el proceso', $textoNoExiste);

$graphLlamadas = [];
$GLOBALS['whatsapp_graph_get_http'] = static function (string $ruta, array $query) use (&$graphLlamadas, $wabaPrueba): array {
    $graphLlamadas[] = ['ruta' => $ruta, 'query' => $query];
    if (count($graphLlamadas) === 1) {
        return [
            'ok'   => true,
            'http' => 200,
            'body' => [
                'data'   => [[
                    'name'       => 'aviso_asesor',
                    'language'   => 'es',
                    'status'     => 'APPROVED',
                    'category'   => 'UTILITY',
                    'components' => [
                        ['type' => 'BODY', 'text' => 'Hola {{1}}, tu número es {{2}}.'],
                    ],
                ]],
                'paging' => ['cursors' => ['after' => 'CURSOR1'], 'next' => 'https://example.test/next'],
            ],
        ];
    }
    return [
        'ok'   => true,
        'http' => 200,
        'body' => [
            'data' => [[
                'name'       => 'promo_pendiente',
                'language'   => 'es',
                'status'     => 'PENDING',
                'category'   => 'MARKETING',
                'components' => [
                    ['type' => 'BODY', 'text' => 'Oferta {{1}}'],
                ],
            ]],
        ],
    ];
};
$listado = rpc($sesion, 17, 'tools/call', ['name' => 'listar_plantillas', 'arguments' => []]);
$textoLista = textoResultado((array) $listado);
esperar(($listado['result']['isError'] ?? null) === false, 'listar_plantillas no falla con el mock', $listado);
esperar(strpos($textoLista, 'aviso_asesor') !== false && strpos($textoLista, 'APPROVED') !== false, 'muestra la plantilla aprobada', $textoLista);
esperar(strpos($textoLista, 'promo_pendiente') !== false && strpos($textoLista, 'PENDING') !== false, 'muestra la plantilla pendiente', $textoLista);
esperar(count($graphLlamadas) === 2 && strpos($graphLlamadas[0]['ruta'], $wabaPrueba . '/message_templates') !== false, 'pagina message_templates de la WABA', $graphLlamadas);
esperar(($graphLlamadas[1]['query']['after'] ?? '') === 'CURSOR1', 'sigue el cursor de la página siguiente', $graphLlamadas);
esperar(!isset($graphLlamadas[0]['query']['status']), 'sin filtro no manda status a Graph');

$graphLlamadas = [];
$filtrada = rpc($sesion, 18, 'tools/call', [
    'name'      => 'listar_plantillas',
    'arguments' => ['estado' => 'approved', 'limite' => 10],
]);
esperar(($filtrada['result']['isError'] ?? null) === false && ($graphLlamadas[0]['query']['status'] ?? '') === 'APPROVED', 'el filtro de estado se envía en mayúsculas', $graphLlamadas);

$conversaciones = rpc($sesion, 19, 'tools/call', ['name' => 'listar_conversaciones', 'arguments' => ['limite' => 10]]);
$textoConv = textoResultado((array) $conversaciones);
esperar(($conversaciones['result']['isError'] ?? null) === false, 'listar_conversaciones lee el JSON local', $conversaciones);
esperar(strpos($textoConv, 'Ana Prueba') !== false && strpos($textoConv, 'Quiero un asesor') !== false, 'muestra nombre y último texto', $textoConv);
esperar(strpos($textoConv, 'Luis Prueba') !== false, 'incluye la conversación en modo bot');
esperar(strpos($textoConv, $secretoOtp) === false && strpos($textoConv, $secretoCedula) === false && strpos($textoConv, $secretoCorreo) === false, 'no vuelca OTP, cédula ni correo', $textoConv);

$handoffs = rpc($sesion, 20, 'tools/call', ['name' => 'listar_handoffs_pendientes', 'arguments' => []]);
$textoHandoff = textoResultado((array) $handoffs);
esperar(($handoffs['result']['isError'] ?? null) === false && strpos($textoHandoff, 'Ana Prueba') !== false, 'el handoff activo sale en la lista', $textoHandoff);
esperar(strpos($textoHandoff, 'Nuria Vencida') === false, 'un modo humano vencido no cuenta como pendiente');
esperar(strpos($textoHandoff, 'Luis Prueba') === false, 'el modo bot no es un handoff');
esperar(strpos($textoHandoff, 'CRM: apagado') !== false, 'avisa que el CRM está apagado');
esperar(strpos($textoHandoff, $secretoOtp) === false, 'el handoff tampoco vuelca el OTP');

$ver = rpc($sesion, 21, 'tools/call', ['name' => 'ver_conversacion', 'arguments' => ['to' => '573009990001']]);
$textoVer = textoResultado((array) $ver);
esperar(($ver['result']['isError'] ?? null) === false && strpos($textoVer, 'Quiero un asesor') !== false, 'ver_conversacion muestra el historial corto', $textoVer);
esperar(strpos($textoVer, $secretoOtp) === false && strpos($textoVer, $secretoCedula) === false && strpos($textoVer, $secretoCorreo) === false, 'ver_conversacion omite los datos de verificación', $textoVer);

$noEsta = rpc($sesion, 22, 'tools/call', ['name' => 'ver_conversacion', 'arguments' => ['to' => '573009990099']]);
esperar(($noEsta['result']['isError'] ?? null) === true, 'ver una conversación inexistente es un error de herramienta', $noEsta);

require_once dirname(__DIR__) . '/crm/bd_archivo.php';
$repo = new RepositorioCrmMemoria();
$repo->crearConversacion('573009990004', 'Cliente Pendiente', gmdate('Y-m-d H:i:s'));
crmRepositorio($repo);
establecerEnvParaPruebas(array_merge(leerEnv(), ['CRM_HABILITADO' => '1']));
$handoffCrm = rpc($sesion, 23, 'tools/call', ['name' => 'listar_handoffs_pendientes', 'arguments' => []]);
$textoCrm = textoResultado((array) $handoffCrm);
esperar(($handoffCrm['result']['isError'] ?? null) === false && strpos($textoCrm, 'Cliente Pendiente') !== false && strpos($textoCrm, 'pendiente') !== false, 'con el CRM activo lista las conversaciones pendientes', $textoCrm);

$roto = new RepositorioCrmMemoria();
$roto->fallar = true;
crmRepositorio($roto);
$handoffRoto = rpc($sesion, 24, 'tools/call', ['name' => 'listar_handoffs_pendientes', 'arguments' => []]);
$textoRoto = textoResultado((array) $handoffRoto);
esperar(($handoffRoto['result']['isError'] ?? null) === false && strpos($textoRoto, 'Ana Prueba') !== false, 'si el CRM falla se conserva el listado local', $textoRoto);
esperar(strpos($textoRoto, 'no se pudo consultar') !== false && strpos($textoRoto, 'BD simulada caída') === false, 'el fallo del CRM no filtra el mensaje interno', $textoRoto);
establecerEnvParaPruebas(array_merge(leerEnv(), ['CRM_HABILITADO' => '0']));

$llamadasNotificacion = 0;
$GLOBALS['whatsapp_enviar_http'] = static function () use (&$llamadasNotificacion): array {
    $llamadasNotificacion++;
    return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.NO_DEBE']]]];
};
$notificacionPeligrosa = mcpProcesarLinea('{"jsonrpc":"2.0","method":"tools/call","params":{"name":"enviar_texto","arguments":{"to":"573009990001","texto":"no enviar"}}}', $sesion);
esperar($notificacionPeligrosa === null && $llamadasNotificacion === 0, 'un tools/call sin id no se ejecuta ni llama a Graph');

echo "\nProtocolo por stdin/stdout\n";

$envHijo = [
    'PATH'               => getenv('PATH') ?: '/usr/bin:/bin',
    'HOME'               => sys_get_temp_dir(),
    'LANG'               => 'C.UTF-8',
    'WHATSAPP_TOKEN'     => $tokenPrueba,
    'PHONE_NUMBER_ID'    => $phonePrueba,
    'WA_WABA_ID'         => $wabaPrueba,
    'GRAPH_API_VERSION'  => 'v27.0',
    'MCP_SIN_RED'        => '1',
    'CRM_HABILITADO'     => '0',
    'DATA_DIR'           => $dirDatos,
];
$proc = proc_open(
    [PHP_BINARY, __DIR__ . '/server.php'],
    [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ],
    $pipes,
    __DIR__,
    $envHijo
);
esperar(is_resource($proc), 'arranca el proceso del servidor');

$leerRespuesta = static function ($pipe): ?string {
    stream_set_timeout($pipe, 5);
    $linea = fgets($pipe);
    $meta = stream_get_meta_data($pipe);
    if ($linea === false || !empty($meta['timed_out'])) {
        return null;
    }
    return $linea;
};

if (is_resource($proc)) {
    $pedido = [
        'jsonrpc' => '2.0',
        'id'      => 1,
        'method'  => 'initialize',
        'params'  => [
            'protocolVersion' => '2024-11-05',
            'capabilities'    => new stdClass(),
            'clientInfo'      => ['name' => 'stdio-prueba', 'version' => '0'],
        ],
    ];
    fwrite($pipes[0], json_encode($pedido) . "\n");
    fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) . "\n");
    fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']) . "\n");
    fwrite($pipes[0], "{no es json\n");
    fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'inventado']) . "\n");
    fwrite($pipes[0], json_encode([
        'jsonrpc' => '2.0',
        'id'      => 4,
        'method'  => 'tools/call',
        'params'  => ['name' => 'enviar_texto', 'arguments' => ['to' => '573009990001', 'texto' => 'hola']],
    ]) . "\n");
    fflush($pipes[0]);

    $lineaInit = $leerRespuesta($pipes[1]);
    $decInit = json_decode((string) $lineaInit, true);
    esperar(is_array($decInit) && ($decInit['id'] ?? null) === 1 && ($decInit['result']['protocolVersion'] ?? '') === '2024-11-05', 'stdio: initialize', $lineaInit);
    esperar(is_string($lineaInit) && strpos($lineaInit, 'escuchando por stdin') === false, 'stdio: el log de arranque no sale por stdout', $lineaInit);

    $lineaTools = $leerRespuesta($pipes[1]);
    $decTools = json_decode((string) $lineaTools, true);
    $nombresStdio = [];
    if (is_array($decTools['result']['tools'] ?? null)) {
        foreach ($decTools['result']['tools'] as $tool) {
            $nombresStdio[] = (string) ($tool['name'] ?? '');
        }
    }
    esperar(is_array($decTools) && ($decTools['id'] ?? null) === 2 && $nombresStdio === $esperados, 'stdio: la notificación no consume la respuesta y tools/list llega', $lineaTools);

    $lineaParse = $leerRespuesta($pipes[1]);
    $decParse = json_decode((string) $lineaParse, true);
    esperar(is_array($decParse) && ($decParse['error']['code'] ?? null) === -32700, 'stdio: parse error', $lineaParse);

    $lineaMetodo = $leerRespuesta($pipes[1]);
    $decMetodo = json_decode((string) $lineaMetodo, true);
    esperar(is_array($decMetodo) && ($decMetodo['error']['code'] ?? null) === -32601, 'stdio: método desconocido', $lineaMetodo);

    $lineaCall = $leerRespuesta($pipes[1]);
    $decCall = json_decode((string) $lineaCall, true);
    esperar(is_array($decCall) && ($decCall['id'] ?? null) === 4 && ($decCall['result']['isError'] ?? null) === true, 'stdio: tools/call con la red bloqueada devuelve isError', $lineaCall);
    $textoCall = (string) ($decCall['result']['content'][0]['text'] ?? '');
    esperar(strpos($textoCall, $tokenPrueba) === false, 'stdio: el error no incluye el token', $textoCall);

    fclose($pipes[0]);
    $resto = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $codigo = proc_close($proc);

    esperar($resto === '' || $resto === false, 'stdio: no queda basura en stdout', $resto);
    esperar($codigo === 0, 'stdio: el proceso termina con código 0', (string) $codigo);
    esperar(is_string($stderr) && strpos($stderr, 'Servidor MCP de Snoopy') !== false, 'stdio: el arranque se registra en stderr', $stderr);
    esperar(is_string($stderr) && strpos($stderr, $tokenPrueba) === false, 'stdio: stderr no contiene el token', $stderr);
    $stdoutCompleto = (string) $lineaInit . (string) $lineaTools . (string) $lineaParse . (string) $lineaMetodo . (string) $lineaCall . (string) $resto;
    esperar(strpos($stdoutCompleto, $tokenPrueba) === false, 'stdio: stdout no contiene el token');
}

echo "\nArchivos\n";
$ejemplo = (string) file_get_contents(__DIR__ . '/.env.example');
esperar(strpos($ejemplo, 'REEMPLAZA_CON_TU_TOKEN') !== false, '.env.example deja el token como placeholder');
esperar(preg_match('/EAA[A-Za-z0-9]{20,}/', $ejemplo) !== 1, '.env.example no contiene un token de Meta');
$server = (string) file_get_contents(__DIR__ . '/server.php');
esperar(strpos($server, "PHP_SAPI !== 'cli'") !== false && strpos($server, 'mcpBucleStdio') !== false, 'server.php no atiende HTTP');
esperar(is_file(__DIR__ . '/.htaccess'), 'mcp-server/.htaccess bloquea el acceso web');
$readme = (string) file_get_contents(__DIR__ . '/README.md');
esperar(strpos($readme, 'Claude') !== false && strpos($readme, 'Cursor') !== false && strpos($readme, 'enviar_texto') !== false, 'el README documenta el registro y las herramientas');
$readmeRaiz = (string) file_get_contents(dirname(__DIR__) . '/README.md');
esperar(strpos($readmeRaiz, 'mcp-server/README.md') !== false, 'el README del bot enlaza el servidor MCP');

$archivos = glob($dirDatos . '/*') ?: [];
foreach ($archivos as $archivo) {
    if (is_file($archivo)) {
        @unlink($archivo);
    }
}
@rmdir($dirDatos);

echo "\nResultado: {$ok} ok, {$fallos} fallos\n";
exit($fallos === 0 ? 0 : 1);
