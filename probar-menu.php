<?php
/**
 * Prueba local de la lógica del menú, sin llamar a Graph API ni a Snoopy.
 *
 * Uso: php probar-menu.php
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/respuestas.php';
require_once __DIR__ . '/conversaciones.php';
require_once __DIR__ . '/webhook.php';
require_once __DIR__ . '/asesor.php';
require_once __DIR__ . '/inactividad.php';
require_once __DIR__ . '/perfil.php';

$fallos = 0;
$ok = 0;

function esperar($condicion, string $titulo, $detalle = null): void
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
        $texto = is_string($detalle) ? $detalle : json_encode($detalle, JSON_UNESCAPED_UNICODE);
        echo "        {$texto}\n";
    }
}

$dirPruebas = sys_get_temp_dir() . '/whatsapp-bot-pruebas-' . getmypid();
@mkdir($dirPruebas, 0700, true);

function envBase(array $extra = []): array
{
    global $dirPruebas;
    return array_merge([
        'WHATSAPP_TOKEN'              => 'token-de-prueba-no-real',
        'PHONE_NUMBER_ID'             => '100000000000001',
        'VERIFY_TOKEN'                => 'verify-de-prueba',
        'APP_SECRET'                  => '',
        'GRAPH_API_VERSION'           => 'v27.0',
        'SNOOPY_REENVIAR_TEXTO_LIBRE' => '0',
        'SNOOPY_WEBHOOK_URL'          => 'https://ejemplo.invalid/snoopy-webhook',
        'SNOOPY_WEBHOOK_SECRET'       => 'secreto-de-prueba',
        'WHATSAPP_SIMULAR'            => '1',
        'SALTAR_DEDUPLICADO'          => '1',
        'DATA_DIR'                    => $dirPruebas,
        'ASESOR_TELEFONO'             => '573000000001',
        'ASESOR_HORAS_RETORNO'        => '2',
        'ADMIN_CLAVE'                 => 'clave-admin-prueba',
    ], $extra);
}

function prepararEntorno(array $extra = []): void
{
    global $dirPruebas;
    unset($GLOBALS['tiempo_actual_prueba']);
    establecerEnvParaPruebas(envBase($extra));
    foreach (glob($dirPruebas . '/*') ?: [] as $f) {
        if (is_file($f) && basename($f) !== '.htaccess') {
            @unlink($f);
        }
    }
    reiniciarAlmacenConversaciones();
}

/**
 * @param string      $texto
 * @param string      $wamid
 * @param string      $tipo
 * @param array|null  $mensajeExtra
 * @param string      $from
 * @param string      $nombre
 */
function payloadMeta(
    string $texto,
    string $wamid,
    string $tipo = 'text',
    ?array $mensajeExtra = null,
    string $from = '573000000001',
    string $nombre = 'Prueba'
): array {
    $mensaje = [
        'from'      => $from,
        'id'        => $wamid,
        'timestamp' => '1733240000',
        'type'      => $tipo,
    ];
    if ($tipo === 'text') {
        $mensaje['text'] = ['body' => $texto];
    }
    if (is_array($mensajeExtra)) {
        $mensaje = array_merge($mensaje, $mensajeExtra);
    }

    $contacto = ['profile' => ['name' => $nombre], 'wa_id' => $from];

    return [
        'object' => 'whatsapp_business_account',
        'entry'  => [[
            'id'      => 'WABA_PRUEBA',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata'          => [
                        'display_phone_number' => '573052706489',
                        'phone_number_id'      => '100000000000001',
                    ],
                    'contacts'  => [$contacto],
                    'messages'  => [$mensaje],
                ],
            ]],
        ]],
    ];
}

function payloadSoloStatuses(): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry'  => [[
            'id'      => 'WABA_PRUEBA',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata'          => [
                        'display_phone_number' => '573052706489',
                        'phone_number_id'      => '100000000000001',
                    ],
                    'statuses' => [[
                        'id'     => 'wamid.STATUS',
                        'status' => 'delivered',
                        'timestamp' => '1733240000',
                        'recipient_id' => '573000000001',
                    ]],
                ],
            ]],
        ]],
    ];
}

$menuEsperado = "Hola, ¿qué tal? Soy tu agente Snoopy y estoy para ayudarte. Dime en qué puedo ayudarte:\n"
    . "1) Conocer los servicios\n"
    . "2) Consultar mi perfil\n"
    . "3) Hablar con un asesor";
$serviciosEsperado = 'Ya te muestro los servicios';
$perfilEsperado = 'Estoy consultando tu perfil. Esta opción estará disponible muy pronto.';
$asesorEsperado = 'Te comunico con un asesor, en un momento te escribe.';

prepararEntorno();

echo "Clasificación directa\n";
esperar(clasificarIntencion('Hola') === INTENCION_MENU, "Hola → menú");
esperar(clasificarIntencion('BUENOS DÍAS') === INTENCION_MENU, "BUENOS DÍAS (tildes) → menú");
esperar(clasificarIntencion('menú') === INTENCION_MENU, "menú → menú");
esperar(clasificarIntencion('empezar') === INTENCION_MENU, "empezar → menú");
esperar(clasificarIntencion('1') === INTENCION_SERVICIOS, "1 → servicios");
esperar(clasificarIntencion('Quiero ver los servicios') === INTENCION_SERVICIOS, "contiene servicios → servicios");
esperar(clasificarIntencion('2') === INTENCION_PERFIL, "2 → perfil");
esperar(clasificarIntencion('consulta mi perfil') === INTENCION_PERFIL, "contiene perfil → perfil");
esperar(clasificarIntencion('3') === INTENCION_ASESOR, "3 → asesor");
esperar(clasificarIntencion('quiero un asesor') === INTENCION_ASESOR, "contiene asesor → asesor");
esperar(clasificarIntencion('hablar con un humano') === INTENCION_ASESOR, "contiene humano → asesor");
esperar(clasificarIntencion('pasar a una persona') === INTENCION_ASESOR, "contiene persona → asesor");
esperar(clasificarIntencion('agente humano por favor') === INTENCION_ASESOR, "agente humano → asesor");
esperar(clasificarIntencion('¿cuánto cuesta?') === INTENCION_LIBRE, "¿cuánto cuesta? → texto libre");
esperar(clasificarIntencion('', 'image') === INTENCION_MENU, "imagen sin texto → menú");
esperar(textoRespuestaFija(INTENCION_SERVICIOS) === $serviciosEsperado, "texto de servicios exacto");
esperar(textoRespuestaFija(INTENCION_PERFIL) === $perfilEsperado, "texto de perfil exacto");
esperar(textoRespuestaFija(INTENCION_ASESOR) === $asesorEsperado, "texto de asesor exacto");
esperar(textoMenu() === $menuEsperado, "texto del menú exacto");
esperar(pideVolverAlBot('Menú') === true, "Menú pide volver al bot");
esperar(pideVolverAlBot('bot') === true, "bot pide volver al bot");
esperar(pideVolverAlBot('hola') === false, "hola no pide volver al bot");

/**
 * Ejecuta un payload como lo haría el webhook, capturando envíos y reenvíos.
 *
 * @param callable|null $filtroEnvio function(array $payload, string $phoneId): array
 * @return array<string, mixed>
 */
function simularEvento(array $payload, ?callable $filtroEnvio = null): array
{
    $enviados = [];
    $reenviados = [];

    $GLOBALS['whatsapp_enviar_http'] = function (array $payloadEnvio, string $phoneNumberId) use (&$enviados, $filtroEnvio) {
        if ($filtroEnvio !== null) {
            $ret = $filtroEnvio($payloadEnvio, $phoneNumberId);
        } else {
            $ret = ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.sim']]]];
        }
        $enviados[] = [
            'payload'         => $payloadEnvio,
            'phone_number_id' => $phoneNumberId,
            'resultado'       => $ret,
        ];
        return $ret;
    };
    $GLOBALS['snoopy_reenviar_http'] = function (string $cuerpo) use (&$reenviados) {
        $reenviados[] = $cuerpo;
    };

    $entrantes = extraerMensajesEntrantes($payload);
    $cuerpo = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($entrantes === []) {
        $resultado = ['respondidos' => 0, 'reenviado' => false, 'silenciados' => 0, 'avisos' => 0];
    } else {
        $resultado = procesarYResponder($entrantes, $cuerpo !== false ? $cuerpo : '{}');
    }

    $textos = [];
    $phones = [];
    $contexts = [];
    $destinos = [];
    $camposDestino = [];
    $payloadsTexto = [];
    $plantillas = [];
    $leidos = 0;
    foreach ($enviados as $envio) {
        $p = $envio['payload'];
        if (($p['status'] ?? '') === 'read') {
            $leidos++;
            continue;
        }
        if (($p['type'] ?? '') === 'text') {
            $textos[] = $p['text']['body'] ?? '';
            $phones[] = $envio['phone_number_id'];
            $contexts[] = $p['context']['message_id'] ?? '';
            $destinos[] = $p['to'] ?? $p['recipient'] ?? '';
            $camposDestino[] = isset($p['recipient']) && !isset($p['to']) ? 'recipient' : 'to';
            $payloadsTexto[] = $p;
        }
        if (($p['type'] ?? '') === 'template') {
            $plantillas[] = [
                'to'              => $p['to'] ?? $p['recipient'] ?? '',
                'name'            => $p['template']['name'] ?? '',
                'phone_number_id' => $envio['phone_number_id'],
                'parametros'      => $p['template']['components'][0]['parameters'] ?? [],
            ];
        }
    }

    unset($GLOBALS['whatsapp_enviar_http'], $GLOBALS['snoopy_reenviar_http']);

    return [
        'textos'       => $textos,
        'phone_ids'    => $phones,
        'contexts'     => $contexts,
        'destinos'         => $destinos,
        'campos_destino'   => $camposDestino,
        'payloads_texto'   => $payloadsTexto,
        'plantillas'       => $plantillas,
        'reenviados'   => count($reenviados),
        'leidos'       => $leidos,
        'respondidos'  => $resultado['respondidos'],
        'reenviado'    => $resultado['reenviado'],
        'silenciados'  => $resultado['silenciados'] ?? 0,
        'avisos'       => $resultado['avisos'] ?? 0,
        'entrantes'    => count($entrantes),
    ];
}

echo "\nEventos de ejemplo de Meta (sin Graph)\n";

$casos = [
    ['Hola',            'wamid.HOLA',       $menuEsperado,       false],
    ['1',               'wamid.UNO',        $serviciosEsperado,  false],
    ['servicios',       'wamid.SERV',       $serviciosEsperado,  false],
    ['2',               'wamid.DOS',        $perfilEsperado,     false],
    ['perfil',          'wamid.PERFIL',     $perfilEsperado,     false],
    ['¿cuánto cuesta?', 'wamid.COSTO',      $menuEsperado,       false],
];

foreach ($casos as $caso) {
    list($texto, $wamid, $esperado, $debeReenviar) = $caso;
    $r = simularEvento(payloadMeta($texto, $wamid));
    $titulo = "evento «{$texto}»";
    if ($debeReenviar) {
        esperar(
            $r['reenviados'] === 1 && $r['textos'] === [] && $r['reenviado'] === true,
            "{$titulo} → se reenvía a Snoopy, PHP no contesta",
            $r
        );
    } else {
        $cuerpoOk = isset($r['textos'][0]) && $r['textos'][0] === $esperado;
        $phoneOk = isset($r['phone_ids'][0]) && $r['phone_ids'][0] === '100000000000001';
        $ctxOk = isset($r['contexts'][0]) && $r['contexts'][0] === $wamid;
        $noReenvio = $r['reenviados'] === 0 && $r['reenviado'] === false;
        esperar($cuerpoOk && $phoneOk && $ctxOk && $noReenvio, "{$titulo} → respuesta fija, sin reenvío", [
            'texto'    => $r['textos'][0] ?? '(ninguno)',
            'phone_id' => $r['phone_ids'][0] ?? '(ninguno)',
            'context'  => $r['contexts'][0] ?? '(ninguno)',
            'reenvio'  => $r['reenviados'],
        ]);
    }
}

$img = simularEvento(payloadMeta('', 'wamid.IMG', 'image', ['image' => ['id' => 'MEDIA1']]));
esperar(
    isset($img['textos'][0]) && $img['textos'][0] === $menuEsperado && $img['reenviados'] === 0,
    "evento imagen → menú, sin reenvío",
    $img
);

$st = simularEvento(payloadSoloStatuses());
esperar(
    $st['entrantes'] === 0 && $st['textos'] === [] && $st['reenviados'] === 0,
    "evento solo statuses → no se contesta ni se reenvía",
    $st
);

echo "\nTexto libre sin reenvío configurado → menú\n";
prepararEntorno([
    'SNOOPY_REENVIAR_TEXTO_LIBRE' => '0',
]);
$sin = simularEvento(payloadMeta('¿cuánto cuesta?', 'wamid.COSTO2'));
esperar(
    isset($sin['textos'][0]) && $sin['textos'][0] === $menuEsperado && $sin['reenviados'] === 0,
    "¿cuánto cuesta? con SNOOPY_REENVIAR_TEXTO_LIBRE=0 → menú, sin reenvío",
    $sin
);

prepararEntorno([
    'SNOOPY_REENVIAR_TEXTO_LIBRE' => '1',
    'SNOOPY_WEBHOOK_URL'          => '',
]);
$sinUrl = simularEvento(payloadMeta('¿cuánto cuesta?', 'wamid.COSTO3'));
esperar(
    isset($sinUrl['textos'][0]) && $sinUrl['textos'][0] === $menuEsperado && $sinUrl['reenviados'] === 0,
    "¿cuánto cuesta? sin SNOOPY_WEBHOOK_URL → menú, sin reenvío",
    $sinUrl
);

prepararEntorno([
    'SNOOPY_REENVIAR_TEXTO_LIBRE' => '1',
]);
$conIa = simularEvento(payloadMeta('¿cuánto cuesta?', 'wamid.COSTO_IA'));
esperar(
    $conIa['reenviados'] === 1 && $conIa['textos'] === [] && $conIa['reenviado'] === true,
    "¿cuánto cuesta? con SNOOPY_REENVIAR_TEXTO_LIBRE=1 → se reenvía a Snoopy",
    $conIa
);
prepararEntorno();

echo "\nFirma X-Hub-Signature-256\n";
$cuerpoFirma = '{"ok":true}';
$secretFirma = 'app-secret-de-prueba';
$hex = hash_hmac('sha256', $cuerpoFirma, $secretFirma);
esperar(validarFirmaHub($cuerpoFirma, 'sha256=' . $hex, $secretFirma) === true, "firma válida");
esperar(validarFirmaHub($cuerpoFirma, 'sha256=00' . substr($hex, 2), $secretFirma) === false, "firma inválida se rechaza");

echo "\nOpción 3: hablar con un asesor\n";
$cliente = '573009998877';
$asesor = '573000000001';
prepararEntorno();

$r3 = simularEvento(payloadMeta('3', 'wamid.TRES', 'text', null, $cliente, 'Ana'));
$avisoEsperado = '🔔 Cliente Ana (+573009998877) pidió hablar con un asesor. Último mensaje: 3';
esperar(
    isset($r3['textos'][0], $r3['textos'][1])
    && $r3['textos'][0] === $asesorEsperado
    && $r3['destinos'][0] === $cliente
    && $r3['textos'][1] === $avisoEsperado
    && $r3['destinos'][1] === $asesor
    && $r3['phone_ids'][1] === '100000000000001'
    && $r3['reenviados'] === 0
    && conversacionEnModoHumano($cliente),
    "evento «3» → aviso al cliente, aviso al asesor, modo humano, sin Snoopy",
    $r3
);

$silencio = simularEvento(payloadMeta('¿cuánto cuesta?', 'wamid.SILENCIO', 'text', null, $cliente, 'Ana'));
esperar(
    $silencio['textos'] === []
    && $silencio['reenviados'] === 0
    && $silencio['silenciados'] === 1
    && conversacionEnModoHumano($cliente),
    "en modo humano un texto libre no se contesta ni se reenvía",
    $silencio
);

$holaSilencio = simularEvento(payloadMeta('Hola', 'wamid.HOLA_HUMANO', 'text', null, $cliente, 'Ana'));
esperar(
    $holaSilencio['textos'] === [] && $holaSilencio['silenciados'] === 1,
    "en modo humano un saludo tampoco se contesta",
    $holaSilencio
);

$vuelve = simularEvento(payloadMeta('menú', 'wamid.MENU_VUELVE', 'text', null, $cliente, 'Ana'));
esperar(
    isset($vuelve['textos'][0])
    && $vuelve['textos'][0] === $menuEsperado
    && $vuelve['reenviados'] === 0
    && !conversacionEnModoHumano($cliente),
    "el cliente escribe «menú» y vuelve el bot con el menú",
    $vuelve
);

$clienteBot = '573008887766';
prepararEntorno();
simularEvento(payloadMeta('quiero un asesor', 'wamid.ASES2', 'text', null, $clienteBot, 'Luis'));
$vuelveBot = simularEvento(payloadMeta('bot', 'wamid.BOT_VUELVE', 'text', null, $clienteBot, 'Luis'));
esperar(
    isset($vuelveBot['textos'][0])
    && $vuelveBot['textos'][0] === $menuEsperado
    && !conversacionEnModoHumano($clienteBot),
    "el cliente escribe «bot» y vuelve el menú",
    $vuelveBot
);

echo "\nRetorno automático por inactividad\n";
$clienteTiempo = '573007776655';
prepararEntorno();
$GLOBALS['tiempo_actual_prueba'] = 1_700_000_000;
simularEvento(payloadMeta('3', 'wamid.TIEMPO1', 'text', null, $clienteTiempo, 'Marta'));
esperar(conversacionEnModoHumano($clienteTiempo) === true, "modo humano activo justo después de pedir asesor");

$GLOBALS['tiempo_actual_prueba'] = 1_700_000_000 + (2 * 3600) + 1;
$trasTiempo = simularEvento(payloadMeta('1', 'wamid.TIEMPO2', 'text', null, $clienteTiempo, 'Marta'));
esperar(
    isset($trasTiempo['textos'][0])
    && $trasTiempo['textos'][0] === $serviciosEsperado
    && $trasTiempo['silenciados'] === 0
    && !conversacionEnModoHumano($clienteTiempo),
    "tras 2 horas sin actividad el bot vuelve y responde «1»",
    $trasTiempo
);
unset($GLOBALS['tiempo_actual_prueba']);

echo "\nVarios asesores y fallos parciales\n";
prepararEntorno([
    'ASESOR_TELEFONO' => '573000000001, 573001112233',
]);
esperar(
    telefonosAsesor() === ['573000000001', '573001112233'],
    "ASESOR_TELEFONO acepta varios números separados por coma",
    telefonosAsesor()
);

$clienteMulti = '573006665544';
$rMulti = simularEvento(payloadMeta('3', 'wamid.MULTI', 'text', null, $clienteMulti, 'Carla'));
esperar(
    $rMulti['destinos'] === ['573006665544', '573000000001', '573001112233']
    && $rMulti['textos'][0] === $asesorEsperado
    && substr_count(implode("\n", $rMulti['textos']), '🔔') === 2
    && $rMulti['reenviados'] === 0,
    "el aviso se envía a cada asesor por separado",
    $rMulti
);

$clienteFallo = '573005554433';
$rFallo = simularEvento(
    payloadMeta('3', 'wamid.FALLO', 'text', null, $clienteFallo, 'Diego'),
    function (array $payload, string $phoneId): array {
        if (($payload['type'] ?? '') === 'text' && ($payload['to'] ?? '') === '573001112233') {
            return [
                'ok'   => false,
                'http' => 400,
                'body' => ['error' => ['code' => 131047, 'message' => 'fuera de ventana']],
            ];
        }
        return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.sim']]]];
    }
);
esperar(
    in_array('573000000001', $rFallo['destinos'], true)
    && $rFallo['textos'][0] === $asesorEsperado
    && conversacionEnModoHumano($clienteFallo),
    "si un asesor falla (131047) se registra y se sigue con los demás",
    $rFallo
);

echo "\nReintento con plantilla si el texto libre falla\n";
prepararEntorno([
    'ASESOR_TELEFONO'  => '573000000001',
    'ASESOR_PLANTILLA' => 'aviso_asesor',
]);
$clienteTpl = '573004443322';
$rTpl = simularEvento(
    payloadMeta('3', 'wamid.TPL', 'text', null, $clienteTpl, 'Elena'),
    function (array $payload, string $phoneId): array {
        if (($payload['type'] ?? '') === 'text' && ($payload['to'] ?? '') === '573000000001') {
            return [
                'ok'   => false,
                'http' => 400,
                'body' => ['error' => ['code' => 131047, 'message' => 'fuera de ventana']],
            ];
        }
        return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.sim']]]];
    }
);
esperar(
    isset($rTpl['plantillas'][0])
    && $rTpl['plantillas'][0]['name'] === 'aviso_asesor'
    && $rTpl['plantillas'][0]['to'] === '573000000001'
    && $rTpl['plantillas'][0]['phone_number_id'] === '100000000000001'
    && ($rTpl['plantillas'][0]['parametros'][0]['text'] ?? '') === 'Elena'
    && ($rTpl['plantillas'][0]['parametros'][1]['text'] ?? '') === '573004443322',
    "si Graph falla, se reintenta con ASESOR_PLANTILLA (nombre y teléfono)",
    $rTpl
);

echo "\nEndpoint asesor.php\n";
prepararEntorno();
activarModoHumano('573003332211', 'Nora');
$noAuth = procesarAccionAsesor('cerrar', '573003332211', 'clave-incorrecta');
esperar(
    $noAuth['http'] === 403 && conversacionEnModoHumano('573003332211'),
    "asesor.php rechaza una clave incorrecta con hash_equals",
    $noAuth
);
$cierra = procesarAccionAsesor('cerrar', '573003332211', 'clave-admin-prueba');
esperar(
    $cierra['ok'] === true && $cierra['http'] === 200 && !conversacionEnModoHumano('573003332211'),
    "asesor.php?accion=cerrar cierra el modo humano con la clave correcta",
    $cierra
);


/**
 * Evento de Meta sin teléfono: solo from_user_id / contacts.user_id (BSUID).
 */
function payloadMetaBsuid(
    string $texto,
    string $wamid,
    string $userId = 'CO.1874439170360699',
    string $nombre = 'Prueba'
): array {
    $payload = payloadMeta($texto, $wamid, 'text', null, $userId, $nombre);
    $mensaje = &$payload['entry'][0]['changes'][0]['value']['messages'][0];
    unset($mensaje['from']);
    $mensaje['from_user_id'] = $userId;
    $contacto = &$payload['entry'][0]['changes'][0]['value']['contacts'][0];
    unset($contacto['wa_id']);
    $contacto['user_id'] = $userId;
    unset($mensaje, $contacto);
    return $payload;
}

/**
 * Ejecuta el cron de inactividad capturando los envíos.
 *
 * @return array<string, mixed>
 */
function simularInactividad(): array
{
    $enviados = [];
    $GLOBALS['whatsapp_enviar_http'] = function (array $payloadEnvio, string $phoneNumberId) use (&$enviados) {
        $ret = ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.sim']]]];
        $enviados[] = [
            'payload'         => $payloadEnvio,
            'phone_number_id' => $phoneNumberId,
            'resultado'       => $ret,
        ];
        return $ret;
    };

    $resultado = procesarConversacionesInactivas();
    unset($GLOBALS['whatsapp_enviar_http']);

    $textos = [];
    $destinos = [];
    $phones = [];
    $campos = [];
    foreach ($enviados as $envio) {
        $p = $envio['payload'];
        if (($p['type'] ?? '') !== 'text') {
            continue;
        }
        $textos[] = $p['text']['body'] ?? '';
        $destinos[] = $p['to'] ?? $p['recipient'] ?? '';
        $phones[] = $envio['phone_number_id'];
        $campos[] = isset($p['recipient']) && !isset($p['to']) ? 'recipient' : 'to';
    }

    return array_merge($resultado, [
        'textos'         => $textos,
        'destinos'       => $destinos,
        'phone_ids'      => $phones,
        'campos_destino' => $campos,
    ]);
}


echo "\nIdentificadores BSUID\n";
esperar(esIdentificadorBsuid('CO.1874439170360699') === true, "CO.1874439170360699 es un BSUID");
esperar(esIdentificadorBsuid('573000000001') === false, "un teléfono no es un BSUID");
esperar(normalizarIdentificador('co.1874439170360699') === 'CO.1874439170360699', "BSUID normaliza el país a mayúsculas");
esperar(normalizarIdentificador('+57 300 000 0001') === '573000000001', "teléfono con signos se normaliza a dígitos");

$extraBsuid = extraerMensajesEntrantes(payloadMetaBsuid('Hola', 'wamid.BSUID_EXT', 'CO.1874439170360699', 'Camila'));
esperar(
    isset($extraBsuid[0])
    && $extraBsuid[0]['from'] === 'CO.1874439170360699'
    && $extraBsuid[0]['nombre'] === 'Camila'
    && $extraBsuid[0]['texto'] === 'Hola',
    "el webhook lee from_user_id y contacts.user_id cuando no hay from/wa_id",
    $extraBsuid
);

prepararEntorno();
$rBsuid = simularEvento(payloadMetaBsuid('Hola', 'wamid.BSUID_HOLA', 'CO.1874439170360699', 'Camila'));
esperar(
    isset($rBsuid['textos'][0], $rBsuid['destinos'][0], $rBsuid['campos_destino'][0])
    && $rBsuid['textos'][0] === $menuEsperado
    && $rBsuid['destinos'][0] === 'CO.1874439170360699'
    && $rBsuid['campos_destino'][0] === 'recipient'
    && !isset($rBsuid['payloads_texto'][0]['to'])
    && $rBsuid['phone_ids'][0] === '100000000000001'
    && $rBsuid['reenviados'] === 0,
    "respuesta a un BSUID usa recipient (sin to) y el menú",
    $rBsuid
);

echo "\nInactividad: aviso, cierre, reinicio, modo asesor y ventana de 24 h\n";
$clienteInac = '573001010101';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$GLOBALS['tiempo_actual_prueba'] = 1_800_000_000;
simularEvento(payloadMeta('Hola', 'wamid.INAC_HOLA', 'text', null, $clienteInac, 'Inés'));
esperar(estadoConversacion($clienteInac) === ESTADO_CONV_ACTIVA, "tras un saludo la conversación queda activa");

$GLOBALS['tiempo_actual_prueba'] = 1_800_000_000 + (9 * 60);
$antes = simularInactividad();
esperar(
    $antes['avisos'] === 0 && $antes['cierres'] === 0 && $antes['textos'] === [],
    "antes de 10 minutos no se envía el aviso de inactividad",
    $antes
);

$GLOBALS['tiempo_actual_prueba'] = 1_800_000_000 + (10 * 60) + 1;
$aviso = simularInactividad();
esperar(
    $aviso['avisos'] === 1
    && $aviso['cierres'] === 0
    && isset($aviso['textos'][0])
    && $aviso['textos'][0] === textoAvisoInactividad()
    && $aviso['destinos'][0] === $clienteInac
    && $aviso['phone_ids'][0] === '100000000000001'
    && estadoConversacion($clienteInac) === ESTADO_CONV_ESPERANDO,
    "a los 10 minutos se pregunta «¿Sigues ahí?» una vez",
    $aviso
);

$aviso2 = simularInactividad();
esperar(
    $aviso2['avisos'] === 0 && $aviso2['cierres'] === 0 && $aviso2['textos'] === []
    && estadoConversacion($clienteInac) === ESTADO_CONV_ESPERANDO,
    "el aviso de inactividad no se vuelve a enviar",
    $aviso2
);

$GLOBALS['tiempo_actual_prueba'] = 1_800_000_000 + (10 * 60) + 1 + (10 * 60) + 1;
$cierre = simularInactividad();
esperar(
    $cierre['cierres'] === 1
    && $cierre['avisos'] === 0
    && isset($cierre['textos'][0])
    && $cierre['textos'][0] === textoCierreInactividad()
    && $cierre['destinos'][0] === $clienteInac
    && $cierre['phone_ids'][0] === '100000000000001'
    && estadoConversacion($clienteInac) === ESTADO_CONV_CERRADA,
    "pasados 10 minutos más se cierra la conversación por inactividad",
    $cierre
);

$trasCierre = simularEvento(payloadMeta('Hola', 'wamid.INAC_REABRE', 'text', null, $clienteInac, 'Inés'));
esperar(
    isset($trasCierre['textos'][0])
    && $trasCierre['textos'][0] === $menuEsperado
    && estadoConversacion($clienteInac) === ESTADO_CONV_ACTIVA,
    "tras el cierre, un mensaje nuevo empieza de cero con el menú",
    $trasCierre
);

# Reinicio: el cliente responde después del aviso y no se cierra
$clienteReset = '573002020202';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$GLOBALS['tiempo_actual_prueba'] = 1_810_000_000;
simularEvento(payloadMeta('Hola', 'wamid.RESET_HOLA', 'text', null, $clienteReset, 'Rita'));
$GLOBALS['tiempo_actual_prueba'] = 1_810_000_000 + (10 * 60) + 1;
$avisoReset = simularInactividad();
esperar(
    $avisoReset['avisos'] === 1 && estadoConversacion($clienteReset) === ESTADO_CONV_ESPERANDO,
    "aviso previo al reinicio por un mensaje del cliente",
    $avisoReset
);
$GLOBALS['tiempo_actual_prueba'] = 1_810_000_000 + (10 * 60) + 30;
$responde = simularEvento(payloadMeta('sigo aquí', 'wamid.RESET_CLIE', 'text', null, $clienteReset, 'Rita'));
esperar(
    isset($responde['textos'][0])
    && $responde['textos'][0] === $menuEsperado
    && estadoConversacion($clienteReset) === ESTADO_CONV_ACTIVA,
    "un mensaje del cliente tras el aviso reinicia el estado (menú, ya no espera cierre)",
    $responde
);
$GLOBALS['tiempo_actual_prueba'] = 1_810_000_000 + (10 * 60) + 30 + (10 * 60) + 1;
# Han pasado 10 min desde la respuesta del bot (menú), no desde el aviso viejo:
# no debe cerrar (estado activa, el bot habló último hace 10 min → nuevo aviso, no cierre).
$despuesReset = simularInactividad();
esperar(
    $despuesReset['cierres'] === 0
    && $despuesReset['avisos'] === 1
    && isset($despuesReset['textos'][0])
    && $despuesReset['textos'][0] === textoAvisoInactividad()
    && estadoConversacion($clienteReset) === ESTADO_CONV_ESPERANDO,
    "tras el reinicio no se aplica el cierre del ciclo anterior; arranca un aviso nuevo",
    $despuesReset
);

# Modo asesor: no se avisa ni se cierra
$clienteAsesor = '573003030303';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$GLOBALS['tiempo_actual_prueba'] = 1_820_000_000;
simularEvento(payloadMeta('3', 'wamid.ASES_INAC', 'text', null, $clienteAsesor, 'Sara'));
esperar(conversacionEnModoHumano($clienteAsesor) === true, "modo humano activo para omitir inactividad");
$GLOBALS['tiempo_actual_prueba'] = 1_820_000_000 + (30 * 60);
$saltaAsesor = simularInactividad();
esperar(
    $saltaAsesor['avisos'] === 0
    && $saltaAsesor['cierres'] === 0
    && $saltaAsesor['textos'] === []
    && conversacionEnModoHumano($clienteAsesor),
    "en modo asesor no se envía aviso ni cierre por inactividad",
    $saltaAsesor
);

# Ventana de 24 h: último mensaje del cliente hace más de 23,5 h
$cliente24 = '573004040404';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$GLOBALS['tiempo_actual_prueba'] = 1_830_000_000;
simularEvento(payloadMeta('Hola', 'wamid.VENTANA', 'text', null, $cliente24, 'Tania'));
$GLOBALS['tiempo_actual_prueba'] = 1_830_000_000 + (int) (23.5 * 3600) + 1;
$salta24 = simularInactividad();
esperar(
    $salta24['avisos'] === 0 && $salta24['cierres'] === 0 && $salta24['textos'] === []
    && estadoConversacion($cliente24) === ESTADO_CONV_ACTIVA,
    "no se envía nada si el último mensaje del cliente tiene más de 23,5 horas",
    $salta24
);

# Varias corridas seguidas del cron (cada 2 minutos, como en producción)
$clienteCron = '573006060606';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$tCron = 1_840_000_000;
$GLOBALS['tiempo_actual_prueba'] = $tCron;
simularEvento(payloadMeta('Hola', 'wamid.CRON_HOLA', 'text', null, $clienteCron, 'Lara'));
$cuentaAvisos = 0;
$cuentaCierres = 0;
$textosCron = [];
foreach ([10 * 60 + 1, 2 * 60, 2 * 60, 2 * 60, 10 * 60 + 1, 2 * 60, 2 * 60] as $delta) {
    $tCron += $delta;
    $GLOBALS['tiempo_actual_prueba'] = $tCron;
    $rCron = simularInactividad();
    $cuentaAvisos += (int) $rCron['avisos'];
    $cuentaCierres += (int) $rCron['cierres'];
    foreach ($rCron['textos'] as $tx) {
        $textosCron[] = $tx;
    }
}
esperar(
    $cuentaAvisos === 1
    && $cuentaCierres === 1
    && $textosCron === [textoAvisoInactividad(), textoCierreInactividad()]
    && estadoConversacion($clienteCron) === ESTADO_CONV_CERRADA,
    "varias corridas del cron (cada 2 min): un solo aviso, un solo cierre y luego nada",
    ['avisos' => $cuentaAvisos, 'cierres' => $cuentaCierres, 'textos' => $textosCron]
);

# Clave sin normalizar (como un registro viejo): no debe reenviar el aviso
$clienteClave = '573007070707';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$tClave = 1_850_000_000;
$GLOBALS['tiempo_actual_prueba'] = $tClave;
simularEvento(payloadMeta('Hola', 'wamid.CLAVE_HOLA', 'text', null, $clienteClave, 'Nora'));
$datosClave = almacenConversaciones()->obtener($clienteClave);
$todosClave = almacenConversaciones()->listar();
unset($todosClave[$clienteClave]);
$todosClave['+57 300 707 0707'] = $datosClave;
$rutaClave = rutaCarpetaDatos() . '/conversaciones.json';
file_put_contents($rutaClave, json_encode($todosClave, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$GLOBALS['tiempo_actual_prueba'] = $tClave + 10 * 60 + 1;
$avisoClave = simularInactividad();
esperar(
    $avisoClave['avisos'] === 1
    && $avisoClave['cierres'] === 0
    && estadoConversacion($clienteClave) === ESTADO_CONV_ESPERANDO,
    "aviso con la conversación guardada bajo una clave no normalizada",
    $avisoClave
);
$GLOBALS['tiempo_actual_prueba'] = $tClave + 12 * 60;
$avisoClave2 = simularInactividad();
esperar(
    $avisoClave2['avisos'] === 0 && $avisoClave2['cierres'] === 0 && $avisoClave2['textos'] === [],
    "2 minutos después no se reenvía el aviso aunque la clave original no estuviera normalizada",
    $avisoClave2
);
$GLOBALS['tiempo_actual_prueba'] = $tClave + 20 * 60 + 3;
$cierreClave = simularInactividad();
esperar(
    $cierreClave['cierres'] === 1 && $cierreClave['avisos'] === 0
    && estadoConversacion($clienteClave) === ESTADO_CONV_CERRADA,
    "el cierre también ocurre una sola vez tras una clave no normalizada",
    $cierreClave
);
$GLOBALS['tiempo_actual_prueba'] = $tClave + 22 * 60;
$nadaClave = simularInactividad();
esperar(
    $nadaClave['avisos'] === 0 && $nadaClave['cierres'] === 0 && $nadaClave['textos'] === [],
    "después del cierre no se envía nada más (clave migrada)",
    $nadaClave
);

# Si no se puede persistir el marcador, no se envía el aviso (evita el spam)
class AlmacenConversacionesFallaEscritura implements AlmacenConversaciones
{
    /** @var AlmacenConversaciones */
    private $interno;
    /** @var bool */
    public $fallar = true;

    public function __construct(AlmacenConversaciones $interno)
    {
        $this->interno = $interno;
    }

    public function obtener(string $telefono): ?array
    {
        return $this->interno->obtener($telefono);
    }

    public function guardar(string $telefono, array $datos): void
    {
        if ($this->fallar) {
            return;
        }
        $this->interno->guardar($telefono, $datos);
    }

    public function eliminar(string $telefono): void
    {
        $this->interno->eliminar($telefono);
    }

    public function listar(): array
    {
        return $this->interno->listar();
    }

    public function mutar(string $telefono, callable $mutador): bool
    {
        if ($this->fallar) {
            return false;
        }
        if (method_exists($this->interno, 'mutar')) {
            return (bool) $this->interno->mutar($telefono, $mutador);
        }
        return false;
    }
}

$clienteFallo = '573008080808';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$tFallo = 1_860_000_000;
$GLOBALS['tiempo_actual_prueba'] = $tFallo;
simularEvento(payloadMeta('Hola', 'wamid.FALLO_HOLA', 'text', null, $clienteFallo, 'Olga'));
$realStore = almacenConversaciones();
$almacenFallo = new AlmacenConversacionesFallaEscritura($realStore);
almacenConversaciones($almacenFallo);
$GLOBALS['tiempo_actual_prueba'] = $tFallo + 10 * 60 + 1;
$falloEscritura = simularInactividad();
esperar(
    $falloEscritura['avisos'] === 0
    && $falloEscritura['cierres'] === 0
    && $falloEscritura['errores'] >= 1
    && $falloEscritura['textos'] === []
    && estadoConversacion($clienteFallo) === ESTADO_CONV_ACTIVA,
    "si no se puede guardar el marcador, no se envía el aviso",
    $falloEscritura
);
$almacenFallo->fallar = false;
$trasFallo = simularInactividad();
esperar(
    $trasFallo['avisos'] === 1
    && $trasFallo['cierres'] === 0
    && isset($trasFallo['textos'][0])
    && $trasFallo['textos'][0] === textoAvisoInactividad(),
    "cuando la escritura vuelve a funcionar se envía el aviso una sola vez",
    $trasFallo
);
almacenConversaciones($realStore);

echo "\nAutorización del cron de inactividad\n";
prepararEntorno();
esperar(autorizarEjecucionInactividad('', true) === true, "en CLI el cron corre sin clave");
esperar(autorizarEjecucionInactividad('clave-admin-prueba', false) === true, "por HTTP acepta ADMIN_CLAVE con hash_equals");
esperar(autorizarEjecucionInactividad('clave-incorrecta', false) === false, "por HTTP rechaza una clave incorrecta");
esperar(autorizarEjecucionInactividad('', false) === false, "por HTTP sin clave se rechaza");

# Inactividad también con BSUID, enviando a recipient
$bsuidInac = 'CO.1874439170360699';
prepararEntorno([
    'INACTIVIDAD_MINUTOS_AVISO'  => '10',
    'INACTIVIDAD_MINUTOS_CIERRE' => '10',
]);
$GLOBALS['tiempo_actual_prueba'] = 1_840_000_000;
simularEvento(payloadMetaBsuid('Hola', 'wamid.BSUID_INAC', $bsuidInac, 'Camila'));
$GLOBALS['tiempo_actual_prueba'] = 1_840_000_000 + (10 * 60) + 1;
$avisoBsuid = simularInactividad();
esperar(
    $avisoBsuid['avisos'] === 1
    && isset($avisoBsuid['textos'][0])
    && $avisoBsuid['textos'][0] === textoAvisoInactividad()
    && $avisoBsuid['destinos'][0] === $bsuidInac
    && $avisoBsuid['campos_destino'][0] === 'recipient'
    && $avisoBsuid['phone_ids'][0] === '100000000000001',
    "el aviso de inactividad a un BSUID usa recipient y el phone_number_id guardado",
    $avisoBsuid
);

unset($GLOBALS['tiempo_actual_prueba']);

echo "\nOpción 2 con verificación de identidad (cédula + código)\n";

function envPerfil(array $extra = []): array
{
    return array_merge([
        'PERFIL_API_URL_BUSCAR'   => 'https://api.ejemplo.invalid/buscar/{cedula}',
        'PERFIL_API_URL_PERFIL'   => 'https://api.ejemplo.invalid/perfil/{cedula}',
        'PERFIL_API_METODO'       => 'GET',
        'PERFIL_API_AUTH_TIPO'    => 'bearer',
        'PERFIL_API_TOKEN'        => 'token-api-prueba',
        'PERFIL_CAMPOS_MOSTRAR'   => 'nombre:Nombre,plan:Plan,correo:Correo',
        'SMS_PROVEEDOR'           => 'log',
        'OTP_SECRETO'             => 'secreto-otp-prueba',
    ], $extra);
}

/**
 * API falsa del usuario. $registro: cedula => [telefono, nombre, plan, correo]
 */
function instalarApiFalsa(array $registro, bool $fallar = false): void
{
    $GLOBALS['api_llamadas_prueba'] = [];
    $GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) use ($registro, $fallar) {
        $GLOBALS['api_llamadas_prueba'][] = ['metodo' => $metodo, 'url' => $url, 'headers' => $headers, 'cuerpo' => $cuerpo];
        if ($fallar) {
            return ['http' => 500, 'body' => 'error'];
        }
        $cedula = '';
        if (preg_match('#/(buscar|perfil)/(\d+)#', $url, $m)) {
            $cedula = $m[2];
        } elseif (preg_match('/cedula=(\d+)/', $url, $m)) {
            $cedula = $m[1];
        } elseif (is_string($cuerpo) && preg_match('/"cedula"\s*:\s*"(\d+)"/', $cuerpo, $m)) {
            $cedula = $m[1];
        }
        if (!isset($registro[$cedula])) {
            return ['http' => 200, 'body' => json_encode(['encontrado' => false])];
        }
        $r = $registro[$cedula];
        if (strpos($url, '/perfil/') !== false) {
            return ['http' => 200, 'body' => json_encode(['encontrado' => true, 'perfil' => $r])];
        }
        $buscar = [
            'encontrado' => true,
            'telefono'   => $r['telefono'],
            'nombre'     => $r['nombre'],
        ];
        if (isset($r['correo']) && $r['correo'] !== '') {
            $buscar['correo'] = $r['correo'];
        }
        return ['http' => 200, 'body' => json_encode($buscar)];
    };
}

function limpiarFakesPerfil(): void
{
    unset(
        $GLOBALS['http_externo_prueba'],
        $GLOBALS['sms_enviados_prueba'],
        $GLOBALS['otp_codigo_prueba'],
        $GLOBALS['sms_forzar_fallo_prueba'],
        $GLOBALS['api_llamadas_prueba'],
        $GLOBALS['correo_enviados_prueba'],
        $GLOBALS['correo_forzar_fallo_prueba'],
        $GLOBALS['correo_enviar_prueba']
    );
}

function correoEnviados(): array
{
    return $GLOBALS['correo_enviados_prueba'] ?? [];
}

function codigoDelUltimoCorreo(): string
{
    $s = correoEnviados();
    if ($s === []) {
        return '';
    }
    $ultimo = (string) ($s[count($s) - 1]['texto'] ?? '');
    return preg_match('/(\d{6})/', $ultimo, $m) ? $m[1] : '';
}

function fragmentoNuevoDelLog(int $desde): string
{
    $ruta = config()['log_file'];
    if (!is_readable($ruta)) {
        return '';
    }
    $todo = (string) file_get_contents($ruta);
    return strlen($todo) > $desde ? substr($todo, $desde) : '';
}

function tamanoLogActual(): int
{
    $ruta = config()['log_file'];
    return is_file($ruta) ? (int) filesize($ruta) : 0;
}

function smsEnviados(): array
{
    return $GLOBALS['sms_enviados_prueba'] ?? [];
}

function codigoDelUltimoSms(): string
{
    $s = smsEnviados();
    if ($s === []) {
        return '';
    }
    $ultimo = $s[count($s) - 1]['mensaje'];
    return preg_match('/(\d{6})/', $ultimo, $m) ? $m[1] : '';
}

function contenidoArchivoDatos(string $nombre): string
{
    global $dirPruebas;
    $r = $dirPruebas . '/' . $nombre;
    return is_readable($r) ? (string) file_get_contents($r) : '';
}

$registroApi = [
    '1020304050' => ['telefono' => '573001231450', 'nombre' => 'Ana Pérez', 'plan' => 'Oro', 'correo' => 'ana@ejemplo.invalid'],
];
$clienteP = '573005556677';
$logAntes = is_readable(__DIR__ . '/logs/whatsapp.log') ? filesize(__DIR__ . '/logs/whatsapp.log') : 0;

// Sin API configurada: comportamiento anterior
prepararEntorno();
$sinApi = simularEvento(payloadMeta('2', 'wamid.P_SINAPI', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($sinApi['textos'][0]) && $sinApi['textos'][0] === $perfilEsperado,
    "sin PERFIL_API_URL_BUSCAR la opción 2 sigue con el mensaje de «muy pronto»",
    $sinApi
);

// 1. Pide cédula
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '482913';
$pide = simularEvento(payloadMeta('2', 'wamid.P_DOS', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($pide['textos'][0]) && $pide['textos'][0] === 'Escribe tu número de cédula.'
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA,
    "opción 2 → pide la cédula y queda en esperando_cedula",
    $pide
);

// 2. Formato inválido
$inv1 = simularEvento(payloadMeta('abc123', 'wamid.P_INV1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($inv1['textos'][0]) && strpos($inv1['textos'][0], 'solo números') !== false
    && strpos($inv1['textos'][0], 'Te quedan 2 intentos.') !== false
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA,
    "cédula con letras → pide de nuevo (quedan 2 intentos)",
    $inv1
);
$inv2 = simularEvento(payloadMeta('123', 'wamid.P_INV2', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($inv2['textos'][0]) && strpos($inv2['textos'][0], 'Te queda 1 intento.') !== false,
    "cédula de 3 dígitos → inválida (queda 1 intento)",
    $inv2
);
$inv3 = simularEvento(payloadMeta('12', 'wamid.P_INV3', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($inv3['textos'][0]) && strpos($inv3['textos'][0], 'No pudimos validar la cédula') !== false
    && strpos($inv3['textos'][0], '1) Conocer los servicios') !== false
    && pasoPerfil($clienteP) === '',
    "tercer intento inválido → vuelve al menú",
    $inv3
);

// 3. Cédula no encontrada
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
simularEvento(payloadMeta('perfil', 'wamid.P_NF0', 'text', null, $clienteP, 'Ana'));
$nf = simularEvento(payloadMeta('9999999999', 'wamid.P_NF1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($nf['textos'][0])
    && $nf['textos'][0] === 'No encontramos un registro con esa cédula. Verifica el número o escribe 3 para hablar con un asesor.'
    && smsEnviados() === []
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA,
    "cédula no encontrada → mensaje genérico, sin SMS",
    $nf
);

// 4. Cédula encontrada → SMS
$GLOBALS['otp_codigo_prueba'] = '482913';
$enc = simularEvento(payloadMeta('1.020.304.050', 'wamid.P_OK1', 'text', null, $clienteP, 'Ana'));
$sms = smsEnviados();
esperar(
    isset($enc['textos'][0])
    && $enc['textos'][0] === 'Te enviamos un código por SMS al número terminado en 1450. Escríbelo aquí.'
    && count($sms) === 1
    && $sms[0]['telefono'] === '573001231450'
    && $sms[0]['mensaje'] === 'Tu código de verificación es 482913. Vence en 5 minutos. No lo compartas.'
    && strpos(implode("\n", $enc['textos']), '1231450') === false
    && pasoPerfil($clienteP) === PERFIL_PASO_CODIGO,
    "cédula encontrada (con puntos) → SMS al registrado y aviso con ***1450",
    ['r' => $enc, 'sms' => $sms]
);

$jsonConv = contenidoArchivoDatos('conversaciones.json');
esperar(
    strpos($jsonConv, '482913') === false && strpos($jsonConv, 'otp_hash') !== false,
    "el código no se guarda en claro; se guarda su hash",
    null
);
$jsonLim = contenidoArchivoDatos('otp_limites.json');
esperar(
    $jsonLim !== '' && strpos($jsonLim, '1020304050') === false,
    "los límites por cédula no guardan la cédula en claro",
    null
);
$llamadas = $GLOBALS['api_llamadas_prueba'] ?? [];
$authOk = false;
foreach ($llamadas as $l) {
    if (in_array('Authorization: Bearer token-api-prueba', $l['headers'], true)) {
        $authOk = true;
    }
}
esperar($authOk && count($llamadas) >= 2, "la API se llama con Authorization: Bearer", $llamadas);

// 5. Código incorrecto
$mal1 = simularEvento(payloadMeta('000000', 'wamid.P_MAL1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($mal1['textos'][0]) && strpos($mal1['textos'][0], 'El código no es correcto.') === 0
    && strpos($mal1['textos'][0], 'Te quedan 2 intentos.') !== false,
    "código incorrecto → quedan 2 intentos",
    $mal1
);

// 6. Código correcto → perfil
$bien = simularEvento(payloadMeta('482913', 'wamid.P_BIEN', 'text', null, $clienteP, 'Ana'));
$esperadoPerfil = "Estos son los datos de tu perfil:\n\nNombre: Ana Pérez\nPlan: Oro\nCorreo: ana@ejemplo.invalid"
    . "\n\n" . textoOtraCedula();
esperar(
    isset($bien['textos'][0]) && $bien['textos'][0] === $esperadoPerfil
    && pasoPerfil($clienteP) === PERFIL_PASO_MOSTRADO,
    "código correcto → muestra el perfil y ofrece consultar otra cédula",
    $bien
);

// 7. Verificación vigente: repetir 2 no pide código
$smsAntes = count(smsEnviados());
$otra = simularEvento(payloadMeta('2', 'wamid.P_OTRA', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($otra['textos'][0]) && $otra['textos'][0] === $esperadoPerfil
    && count(smsEnviados()) === $smsAntes
    && pasoPerfil($clienteP) === PERFIL_PASO_MOSTRADO,
    "repetir 2 dentro de VERIFICACION_MINUTOS → perfil directo (con oferta de otra), sin código",
    $otra
);
$GLOBALS['tiempo_actual_prueba'] = time() + 31 * 60;
$vencida = simularEvento(payloadMeta('2', 'wamid.P_VENCIDA', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($vencida['textos'][0]) && $vencida['textos'][0] === textoPedirCedula(),
    "pasados 30 minutos vuelve a pedir la cédula",
    $vencida
);
unset($GLOBALS['tiempo_actual_prueba']);

// 8. Cancelar con menu en cualquier paso
$canc = simularEvento(payloadMeta('menú', 'wamid.P_CANC', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($canc['textos'][0]) && strpos($canc['textos'][0], 'cancelé la consulta de perfil') !== false
    && strpos($canc['textos'][0], '3) Hablar con un asesor') !== false
    && pasoPerfil($clienteP) === '',
    "«menú» cancela el flujo y muestra el menú",
    $canc
);

// 9. Tres códigos incorrectos → bloqueo 15 min
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '111222';
simularEvento(payloadMeta('2', 'wamid.B0', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.B1', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1', 'wamid.B2', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('2', 'wamid.B3', 'text', null, $clienteP, 'Ana'));
$bloq = simularEvento(payloadMeta('3', 'wamid.B4', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($bloq['textos'][0]) && strpos($bloq['textos'][0], 'Superaste el número de intentos') === 0
    && strpos($bloq['textos'][0], '15 minutos') !== false
    && pasoPerfil($clienteP) === '',
    "tres códigos incorrectos → bloqueo de 15 minutos y menú",
    $bloq
);
$duranteBloqueo = simularEvento(payloadMeta('2', 'wamid.B5', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($duranteBloqueo['textos'][0]) && strpos($duranteBloqueo['textos'][0], 'Por seguridad') === 0,
    "durante el bloqueo, la opción 2 no inicia el flujo",
    $duranteBloqueo
);
$GLOBALS['tiempo_actual_prueba'] = time() + 16 * 60;
$trasBloqueo = simularEvento(payloadMeta('2', 'wamid.B6', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($trasBloqueo['textos'][0]) && $trasBloqueo['textos'][0] === textoPedirCedula(),
    "pasados 15 minutos la opción 2 vuelve a pedir la cédula",
    $trasBloqueo
);
unset($GLOBALS['tiempo_actual_prueba']);

// 10. Código vencido → reenviar
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '333444';
$t0 = time();
$GLOBALS['tiempo_actual_prueba'] = $t0;
simularEvento(payloadMeta('2', 'wamid.V0', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.V1', 'text', null, $clienteP, 'Ana'));
$GLOBALS['tiempo_actual_prueba'] = $t0 + 6 * 60;
$venc = simularEvento(payloadMeta('333444', 'wamid.V2', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($venc['textos'][0]) && $venc['textos'][0] === textoCodigoVencido(),
    "código vencido (más de 5 minutos) → ofrece escribir reenviar",
    $venc
);
$GLOBALS['otp_codigo_prueba'] = '555666';
$reenv = simularEvento(payloadMeta('reenviar', 'wamid.V3', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($reenv['textos'][0]) && strpos($reenv['textos'][0], 'terminado en 1450') !== false
    && count(smsEnviados()) === 2 && codigoDelUltimoSms() === '555666',
    "«reenviar» envía un código nuevo por SMS",
    $reenv
);
$okNuevo = simularEvento(payloadMeta('555666', 'wamid.V4', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($okNuevo['textos'][0]) && strpos($okNuevo['textos'][0], 'Plan: Oro') !== false,
    "el código reenviado funciona",
    $okNuevo
);
unset($GLOBALS['tiempo_actual_prueba']);

// 11. Límite de 3 envíos por hora (por cédula, aunque cambie el remitente)
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '777888';
$remitentes = ['573000000001', '573000000002', '573000000003', '573000000004'];
$ultimoLimite = null;
foreach ($remitentes as $i => $rem) {
    simularEvento(payloadMeta('2', 'wamid.L' . $i . 'a', 'text', null, $rem, 'X'));
    $ultimoLimite = simularEvento(payloadMeta('1020304050', 'wamid.L' . $i . 'b', 'text', null, $rem, 'X'));
}
esperar(
    count(smsEnviados()) === 3
    && isset($ultimoLimite['textos'][0]) && $ultimoLimite['textos'][0] === textoLimiteEnvios(),
    "máximo 3 códigos por hora por cédula (aunque escriban desde otro número)",
    ['sms' => count(smsEnviados()), 'ultimo' => $ultimoLimite]
);

// Límite por remitente con cédulas distintas
prepararEntorno(envPerfil());
limpiarFakesPerfil();
$regVarias = [];
foreach (['1000000001', '1000000002', '1000000003', '1000000004'] as $c) {
    $regVarias[$c] = ['telefono' => '573001231450', 'nombre' => 'N', 'plan' => 'P', 'correo' => 'c'];
}
instalarApiFalsa($regVarias);
$ult = null;
foreach (array_keys($regVarias) as $i => $c) {
    if (pasoPerfil($clienteP) !== '') {
        simularEvento(payloadMeta('menu', 'wamid.R' . $i . 'c', 'text', null, $clienteP, 'X'));
    }
    simularEvento(payloadMeta('2', 'wamid.R' . $i . 'a', 'text', null, $clienteP, 'X'));
    $ult = simularEvento(payloadMeta($c, 'wamid.R' . $i . 'b', 'text', null, $clienteP, 'X'));
}
esperar(
    count(smsEnviados()) === 3 && isset($ult['textos'][0]) && $ult['textos'][0] === textoLimiteEnvios(),
    "máximo 3 códigos por hora por remitente (aunque cambie la cédula)",
    ['sms' => count(smsEnviados()), 'ultimo' => $ult]
);

// 12. Error de la API
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi, true);
simularEvento(payloadMeta('2', 'wamid.E0', 'text', null, $clienteP, 'Ana'));
$err = simularEvento(payloadMeta('1020304050', 'wamid.E1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($err['textos'][0]) && $err['textos'][0] === textoErrorApiPerfil() && smsEnviados() === [],
    "si la API falla → mensaje de error temporal, sin SMS",
    $err
);

// 13. Fallo del SMS
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['sms_forzar_fallo_prueba'] = true;
simularEvento(payloadMeta('2', 'wamid.S0', 'text', null, $clienteP, 'Ana'));
$smsFail = simularEvento(payloadMeta('1020304050', 'wamid.S1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($smsFail['textos'][0]) && $smsFail['textos'][0] === textoErrorEnvioCodigo()
    && pasoPerfil($clienteP) === PERFIL_PASO_CODIGO,
    "si el SMS falla → avisa y permite escribir reenviar",
    $smsFail
);
unset($GLOBALS['sms_forzar_fallo_prueba']);

// 14. OTP por WhatsApp
prepararEntorno(envPerfil(['OTP_CANAL' => 'whatsapp']));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '246810';
simularEvento(payloadMeta('2', 'wamid.W0', 'text', null, $clienteP, 'Ana'));
$wa = simularEvento(payloadMeta('1020304050', 'wamid.W1', 'text', null, $clienteP, 'Ana'));
esperar(
    smsEnviados() === []
    && count($wa['textos']) === 2
    && $wa['textos'][0] === 'Tu código de verificación es 246810. Vence en 5 minutos. No lo compartas.'
    && $wa['destinos'][0] === $clienteP
    && $wa['textos'][1] === 'Te enviamos un código de verificación por este chat de WhatsApp. Escríbelo aquí.',
    "OTP_CANAL=whatsapp → el código llega por WhatsApp al remitente, sin SMS",
    $wa
);

// 15. Exigir mismo teléfono
prepararEntorno(envPerfil(['PERFIL_EXIGIR_MISMO_TELEFONO' => '1']));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
simularEvento(payloadMeta('2', 'wamid.M0', 'text', null, $clienteP, 'Ana'));
$distinto = simularEvento(payloadMeta('1020304050', 'wamid.M1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($distinto['textos'][0]) && $distinto['textos'][0] === textoTelefonoDistinto() && smsEnviados() === [],
    "PERFIL_EXIGIR_MISMO_TELEFONO=1 y remitente distinto → no se envía código",
    $distinto
);
$mismoRem = '573001231450';
simularEvento(payloadMeta('2', 'wamid.M2', 'text', null, $mismoRem, 'Ana'));
$igual = simularEvento(payloadMeta('1020304050', 'wamid.M3', 'text', null, $mismoRem, 'Ana'));
esperar(
    count(smsEnviados()) === 1 && isset($igual['textos'][0]) && strpos($igual['textos'][0], 'terminado en 1450') !== false,
    "PERFIL_EXIGIR_MISMO_TELEFONO=1 y mismo teléfono → sí se envía",
    $igual
);

// 16. API por POST con cuerpo JSON y campos anidados
prepararEntorno(envPerfil([
    'PERFIL_API_METODO'        => 'POST',
    'PERFIL_API_URL_BUSCAR'    => 'https://api.ejemplo.invalid/buscar',
    'PERFIL_API_CUERPO_BUSCAR' => '{"cedula":"{cedula}"}',
    'PERFIL_API_AUTH_TIPO'     => 'header',
    'PERFIL_API_HEADER'        => 'X-Api-Key',
    'PERFIL_CAMPO_TELEFONO'    => 'data.celular',
    'PERFIL_CAMPO_ENCONTRADO'  => 'data.existe',
]));
limpiarFakesPerfil();
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) {
    $GLOBALS['api_llamadas_prueba'][] = ['metodo' => $metodo, 'url' => $url, 'headers' => $headers, 'cuerpo' => $cuerpo];
    return ['http' => 200, 'body' => json_encode(['data' => ['existe' => true, 'celular' => '3001231450']])];
};
simularEvento(payloadMeta('2', 'wamid.POST0', 'text', null, $clienteP, 'Ana'));
$post = simularEvento(payloadMeta('1020304050', 'wamid.POST1', 'text', null, $clienteP, 'Ana'));
$ll = $GLOBALS['api_llamadas_prueba'][0] ?? [];
esperar(
    ($ll['metodo'] ?? '') === 'POST'
    && ($ll['cuerpo'] ?? '') === '{"cedula":"1020304050"}'
    && in_array('X-Api-Key: token-api-prueba', $ll['headers'] ?? [], true)
    && count(smsEnviados()) === 1
    && smsEnviados()[0]['telefono'] === '573001231450'
    && isset($post['textos'][0]) && strpos($post['textos'][0], 'terminado en 1450') !== false,
    "API por POST JSON, auth por cabecera y campos anidados (data.celular); celular de 10 dígitos recibe el 57",
    ['llamada' => $ll, 'sms' => smsEnviados()]
);

// 17. Proveedor SMS HTTP genérico
prepararEntorno([
    'SMS_PROVEEDOR'        => 'http',
    'SMS_HTTP_URL'         => 'https://sms.ejemplo.invalid/send',
    'SMS_HTTP_METODO'      => 'POST',
    'SMS_HTTP_TIPO_CUERPO' => 'json',
    'SMS_HTTP_CUERPO'      => '{"toNumber":"{telefono}","sms":"{mensaje}"}',
    'SMS_HTTP_AUTH_TIPO'   => 'header',
    'SMS_HTTP_AUTH_HEADER' => 'account',
    'SMS_HTTP_TOKEN'       => 'cuenta-prueba',
]);
$capt = [];
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) use (&$capt) {
    $capt[] = compact('metodo', 'url', 'headers', 'cuerpo');
    return ['http' => 200, 'body' => '{"ok":true}'];
};
$rHttp = crearProveedorSms()->enviar('573001231450', 'Tu código de verificación es 123456. Vence en 5 minutos. No lo compartas.');
esperar(
    $rHttp['ok'] === true
    && ($capt[0]['cuerpo'] ?? '') === '{"toNumber":"573001231450","sms":"Tu código de verificación es 123456. Vence en 5 minutos. No lo compartas."}'
    && in_array('account: cuenta-prueba', $capt[0]['headers'] ?? [], true),
    "proveedor SMS HTTP genérico: plantilla JSON y cabecera de autenticación",
    $capt
);

// Twilio
prepararEntorno([
    'SMS_PROVEEDOR'           => 'twilio',
    'SMS_TWILIO_ACCOUNT_SID'  => 'ACxxxxxxxx',
    'SMS_TWILIO_AUTH_TOKEN'   => 'tok-prueba',
    'SMS_TWILIO_FROM'         => '+15005550006',
]);
$capt = [];
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) use (&$capt) {
    $capt[] = compact('metodo', 'url', 'headers', 'cuerpo');
    return ['http' => 201, 'body' => '{}'];
};
$rTw = crearProveedorSms()->enviar('573001231450', 'hola');
parse_str((string) ($capt[0]['cuerpo'] ?? ''), $camposTw);
esperar(
    $rTw['ok'] === true
    && strpos($capt[0]['url'] ?? '', '/Accounts/ACxxxxxxxx/Messages.json') !== false
    && ($camposTw['To'] ?? '') === '+573001231450'
    && ($camposTw['From'] ?? '') === '+15005550006',
    "proveedor SMS Twilio: POST form con To en formato +57",
    $capt
);
unset($GLOBALS['http_externo_prueba']);

// 18. Inactividad durante el flujo de perfil
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '909090';
$t0 = time();
$GLOBALS['tiempo_actual_prueba'] = $t0;
simularEvento(payloadMeta('2', 'wamid.I0', 'text', null, $clienteP, 'Ana'));
$GLOBALS['tiempo_actual_prueba'] = $t0 + 10 * 60 + 1;
$avisoInac = simularInactividad();
esperar(
    $avisoInac['avisos'] === 1 && ($avisoInac['textos'][0] ?? '') === textoAvisoInactividad()
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA,
    "inactividad en esperando_cedula → «¿Sigues ahí?» y el flujo sigue esperando",
    $avisoInac
);
$GLOBALS['tiempo_actual_prueba'] = $t0 + 20 * 60 + 3;
$cierreInac = simularInactividad();
esperar(
    $cierreInac['cierres'] === 1 && ($cierreInac['textos'][0] ?? '') === textoCierreInactividad()
    && pasoPerfil($clienteP) === '',
    "cierre por inactividad → se borra el flujo de perfil",
    $cierreInac
);
$GLOBALS['tiempo_actual_prueba'] = $t0 + 21 * 60;
$despues = simularEvento(payloadMeta('1020304050', 'wamid.I3', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($despues['textos'][0]) && $despues['textos'][0] === $menuEsperado && smsEnviados() === [],
    "tras el cierre, una cédula escrita recibe el menú (no se procesa como cédula)",
    $despues
);
unset($GLOBALS['tiempo_actual_prueba']);

// 18b. Inactividad tras mostrar el perfil (perfil_mostrado): varias corridas del cron
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '808080';
$clienteMostrado = '573001234987';
$tMo = 1_870_000_000;
$GLOBALS['tiempo_actual_prueba'] = $tMo;
simularEvento(payloadMeta('2', 'wamid.PM0', 'text', null, $clienteMostrado, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.PM1', 'text', null, $clienteMostrado, 'Ana'));
$perfilMo = simularEvento(payloadMeta('808080', 'wamid.PM2', 'text', null, $clienteMostrado, 'Ana'));
esperar(
    pasoPerfil($clienteMostrado) === PERFIL_PASO_MOSTRADO
    && isset($perfilMo['textos'][0]),
    "precondición: el perfil quedó en perfil_mostrado antes del cron",
    $perfilMo
);
$avMo = 0;
$ciMo = 0;
$txMo = [];
foreach ([10 * 60 + 1, 2 * 60, 2 * 60, 10 * 60 + 1, 2 * 60, 2 * 60] as $delta) {
    $tMo += $delta;
    $GLOBALS['tiempo_actual_prueba'] = $tMo;
    $rMo = simularInactividad();
    $avMo += (int) $rMo['avisos'];
    $ciMo += (int) $rMo['cierres'];
    foreach ($rMo['textos'] as $tx) {
        $txMo[] = $tx;
    }
}
esperar(
    $avMo === 1
    && $ciMo === 1
    && $txMo === [textoAvisoInactividad(), textoCierreInactividad()]
    && estadoConversacion($clienteMostrado) === ESTADO_CONV_CERRADA
    && pasoPerfil($clienteMostrado) === '',
    "tras mostrar el perfil, varias corridas del cron: un aviso, un cierre y luego nada",
    ['avisos' => $avMo, 'cierres' => $ciMo, 'textos' => $txMo, 'paso' => pasoPerfil($clienteMostrado)]
);
unset($GLOBALS['tiempo_actual_prueba']);

// 19. Logs sin cédula completa ni código
$log = is_readable(__DIR__ . '/logs/whatsapp.log') ? (string) file_get_contents(__DIR__ . '/logs/whatsapp.log') : '';
$logNuevo = substr($log, (int) $logAntes);
$codigos = ['482913', '111222', '333444', '555666', '777888', '246810', '909090'];
$fuga = strpos($logNuevo, '1020304050') !== false;
foreach ($codigos as $c) {
    if (strpos($logNuevo, $c) !== false) {
        $fuga = true;
    }
}
esperar(!$fuga && strpos($logNuevo, '*******050') !== false, "el log no tiene la cédula completa ni códigos; la cédula va enmascarada", null);

limpiarFakesPerfil();

echo "\nConsultar otra cédula y VERIFICACION_MINUTOS=0\n";

esperar(pideOtraCedula('otra') && pideOtraCedula('OTRA') && pideOtraCedula('otra cédula') && pideOtraCedula('Nueva') && pideOtraCedula('nueva cedula'), "otra / otra cédula / nueva / nueva cédula (con tildes y mayúsculas) se reconocen", null);
esperar(!pideOtraCedula('otra cosa') && !pideOtraCedula('hola') && !pideOtraCedula('2') && !pideOtraCedula('menu'), "«otra cosa», hola, 2 y menu no piden otra cédula", null);
esperar(minutosVerificacion() === 30, "VERIFICACION_MINUTOS por defecto (o el de envPerfil) es 30 si no se pone 0", null);

// 20. Tras ver el perfil, «otra» borra la verificación y pide la cédula; el código nuevo respeta el límite
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '121212';
simularEvento(payloadMeta('2', 'wamid.O0', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.O1', 'text', null, $clienteP, 'Ana'));
$trasOk = simularEvento(payloadMeta('121212', 'wamid.O2', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($trasOk['textos'][0]) && $trasOk['textos'][0] === $esperadoPerfil
    && pasoPerfil($clienteP) === PERFIL_PASO_MOSTRADO
    && perfilVerificadoVigente(leerConversacionPerfil($clienteP)),
    "el perfil verificado queda en perfil_mostrado y la verificación sigue vigente",
    $trasOk
);
$smsAntesOtra = count(smsEnviados());
$otraCed = simularEvento(payloadMeta('otra', 'wamid.O3', 'text', null, $clienteP, 'Ana'));
$datosOtra = leerConversacionPerfil($clienteP);
esperar(
    isset($otraCed['textos'][0]) && $otraCed['textos'][0] === textoPedirCedula()
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA
    && !perfilVerificadoVigente($datosOtra)
    && ($datosOtra['perfil_verificado_cedula'] ?? '') === ''
    && count(smsEnviados()) === $smsAntesOtra,
    "«otra» borra la verificación y pide la cédula de nuevo, sin enviar código todavía",
    $otraCed
);
$GLOBALS['otp_codigo_prueba'] = '343434';
$nuevaCed = simularEvento(payloadMeta('1020304050', 'wamid.O4', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($nuevaCed['textos'][0]) && strpos($nuevaCed['textos'][0], 'terminado en 1450') !== false
    && count(smsEnviados()) === $smsAntesOtra + 1
    && codigoDelUltimoSms() === '343434'
    && pasoPerfil($clienteP) === PERFIL_PASO_CODIGO,
    "tras «otra», la cédula envía un código nuevo (cuenta para OTP_MAX_ENVIOS_HORA)",
    $nuevaCed
);
$okOtra = simularEvento(payloadMeta('343434', 'wamid.O5', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($okOtra['textos'][0]) && $okOtra['textos'][0] === $esperadoPerfil
    && pasoPerfil($clienteP) === PERFIL_PASO_MOSTRADO,
    "el código nuevo entrega el perfil otra vez, con la oferta de otra cédula",
    $okOtra
);

// 21. Sinónimos y menú / 1 / 2 / 3 / texto libre en perfil_mostrado
$sinonimos = ['otra cédula', 'nueva', 'Nueva cédula'];
foreach ($sinonimos as $i => $frase) {
    prepararEntorno(envPerfil());
    limpiarFakesPerfil();
    instalarApiFalsa($registroApi);
    $GLOBALS['otp_codigo_prueba'] = '565656';
    simularEvento(payloadMeta('2', 'wamid.SYN' . $i . 'a', 'text', null, $clienteP, 'Ana'));
    simularEvento(payloadMeta('1020304050', 'wamid.SYN' . $i . 'b', 'text', null, $clienteP, 'Ana'));
    simularEvento(payloadMeta('565656', 'wamid.SYN' . $i . 'c', 'text', null, $clienteP, 'Ana'));
    $rSin = simularEvento(payloadMeta($frase, 'wamid.SYN' . $i . 'd', 'text', null, $clienteP, 'Ana'));
    esperar(
        isset($rSin['textos'][0]) && $rSin['textos'][0] === textoPedirCedula()
        && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA
        && !perfilVerificadoVigente(leerConversacionPerfil($clienteP)),
        "«{$frase}» también arranca el flujo desde la cédula",
        $rSin
    );
}

prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '787878';
$clienteM = '573005551111';
simularEvento(payloadMeta('2', 'wamid.M0', 'text', null, $clienteM, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.M1', 'text', null, $clienteM, 'Ana'));
simularEvento(payloadMeta('787878', 'wamid.M2', 'text', null, $clienteM, 'Ana'));
$smsMostrado = count(smsEnviados());

$r1 = simularEvento(payloadMeta('1', 'wamid.M3', 'text', null, $clienteM, 'Ana'));
esperar(
    isset($r1['textos'][0]) && $r1['textos'][0] === $serviciosEsperado
    && !conversacionEnModoHumano($clienteM),
    "en perfil_mostrado, 1 sigue mostrando los servicios",
    $r1
);

$r2 = simularEvento(payloadMeta('2', 'wamid.M4', 'text', null, $clienteM, 'Ana'));
esperar(
    isset($r2['textos'][0]) && $r2['textos'][0] === $esperadoPerfil
    && count(smsEnviados()) === $smsMostrado
    && pasoPerfil($clienteM) === PERFIL_PASO_MOSTRADO,
    "en perfil_mostrado, 2 vuelve a mostrar el perfil verificado, sin código nuevo",
    $r2
);

$rLibre = simularEvento(payloadMeta('¿cuánto cuesta?', 'wamid.M5', 'text', null, $clienteM, 'Ana'));
esperar(
    isset($rLibre['textos'][0]) && $rLibre['textos'][0] === $menuEsperado
    && strpos($rLibre['textos'][0], 'cancelé la consulta') === false,
    "en perfil_mostrado, un texto que no es opción recibe el menú (sin «cancelé»)",
    $rLibre
);

$rMenu = simularEvento(payloadMeta('menu', 'wamid.M6', 'text', null, $clienteM, 'Ana'));
esperar(
    isset($rMenu['textos'][0]) && $rMenu['textos'][0] === $menuEsperado
    && strpos($rMenu['textos'][0], 'cancelé la consulta') === false,
    "en perfil_mostrado, «menu» vuelve al menú sin cancelar con el texto de flujo a medias",
    $rMenu
);

$otraCosa = simularEvento(payloadMeta('otra cosa', 'wamid.M7', 'text', null, $clienteM, 'Ana'));
esperar(
    isset($otraCosa['textos'][0]) && $otraCosa['textos'][0] === $menuEsperado
    && pasoPerfil($clienteM) === PERFIL_PASO_MOSTRADO,
    "«otra cosa» no arranca otra cédula; recibe el menú",
    $otraCosa
);

$r3 = simularEvento(payloadMeta('3', 'wamid.M8', 'text', null, $clienteM, 'Ana'));
esperar(
    isset($r3['textos'][0]) && $r3['textos'][0] === $asesorEsperado
    && conversacionEnModoHumano($clienteM),
    "en perfil_mostrado, 3 sigue pasando con un asesor",
    $r3
);

// 22. VERIFICACION_MINUTOS=0 no reutiliza; «otra» sí funciona tras ver el perfil
prepararEntorno(envPerfil(['VERIFICACION_MINUTOS' => '0']));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '909191';
simularEvento(payloadMeta('2', 'wamid.Z0', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.Z1', 'text', null, $clienteP, 'Ana'));
$ceroOk = simularEvento(payloadMeta('909191', 'wamid.Z2', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($ceroOk['textos'][0]) && $ceroOk['textos'][0] === $esperadoPerfil
    && pasoPerfil($clienteP) === PERFIL_PASO_MOSTRADO
    && minutosVerificacion() === 0
    && !perfilVerificadoVigente(leerConversacionPerfil($clienteP)),
    "VERIFICACION_MINUTOS=0: se muestra el perfil, pero no queda verificación reutilizable",
    $ceroOk
);
$smsCero = count(smsEnviados());
$ceroDos = simularEvento(payloadMeta('2', 'wamid.Z3', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($ceroDos['textos'][0]) && $ceroDos['textos'][0] === textoPedirCedula()
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA
    && count(smsEnviados()) === $smsCero,
    "VERIFICACION_MINUTOS=0: repetir 2 pide la cédula y el código otra vez",
    $ceroDos
);

prepararEntorno(envPerfil(['VERIFICACION_MINUTOS' => '0']));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '919191';
simularEvento(payloadMeta('2', 'wamid.Z4', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.Z5', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('919191', 'wamid.Z6', 'text', null, $clienteP, 'Ana'));
$ceroOtra = simularEvento(payloadMeta('otra', 'wamid.Z7', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($ceroOtra['textos'][0]) && $ceroOtra['textos'][0] === textoPedirCedula()
    && pasoPerfil($clienteP) === PERFIL_PASO_CEDULA,
    "VERIFICACION_MINUTOS=0: «otra» tras el perfil también pide la cédula",
    $ceroOtra
);

// 23. Ventana de perfil_mostrado vencida: «otra» ya no aplica (recibe el menú)
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '101010';
$tMostrado = 2_000_000_000;
$GLOBALS['tiempo_actual_prueba'] = $tMostrado;
simularEvento(payloadMeta('2', 'wamid.T0', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('1020304050', 'wamid.T1', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('101010', 'wamid.T2', 'text', null, $clienteP, 'Ana'));
$GLOBALS['tiempo_actual_prueba'] = $tMostrado + 31 * 60;
$otraVenc = simularEvento(payloadMeta('otra', 'wamid.T3', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($otraVenc['textos'][0]) && $otraVenc['textos'][0] === $menuEsperado
    && pasoPerfil($clienteP) === '',
    "pasados 30 minutos, «otra» ya no arranca el flujo: recibe el menú",
    $otraVenc
);
unset($GLOBALS['tiempo_actual_prueba']);

// 24. El límite de envíos por hora también aplica después de «otra»
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '202020';
// Tres envíos previos con la misma cédula desde otros remitentes
foreach (['573000000011', '573000000012', '573000000013'] as $i => $rem) {
    simularEvento(payloadMeta('2', 'wamid.LIM' . $i . 'a', 'text', null, $rem, 'X'));
    simularEvento(payloadMeta('1020304050', 'wamid.LIM' . $i . 'b', 'text', null, $rem, 'X'));
}
simularEvento(payloadMeta('2', 'wamid.LIM9a', 'text', null, $clienteP, 'Ana'));
// Este cuarto intento (sin «otra») ya pegaría el límite; para «otra» verificamos
// con un flujo ya mostrado: forzamos estado mostrado y pedimos otra + cédula.
# En su lugar: un cliente verifica con una cédula distinta y luego «otra» usa la cédula limitada.
$regLim = $registroApi + [
    '2030405060' => ['telefono' => '573001239999', 'nombre' => 'Ana Pérez', 'plan' => 'Oro', 'correo' => 'ana@ejemplo.invalid'],
];
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($regLim);
$GLOBALS['otp_codigo_prueba'] = '202020';
foreach (['573000000011', '573000000012', '573000000013'] as $i => $rem) {
    simularEvento(payloadMeta('2', 'wamid.L2' . $i . 'a', 'text', null, $rem, 'X'));
    simularEvento(payloadMeta('1020304050', 'wamid.L2' . $i . 'b', 'text', null, $rem, 'X'));
}
$smsLim = count(smsEnviados());
simularEvento(payloadMeta('2', 'wamid.L2za', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('2030405060', 'wamid.L2zb', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('202020', 'wamid.L2zc', 'text', null, $clienteP, 'Ana'));
simularEvento(payloadMeta('otra', 'wamid.L2zd', 'text', null, $clienteP, 'Ana'));
$limOtra = simularEvento(payloadMeta('1020304050', 'wamid.L2ze', 'text', null, $clienteP, 'Ana'));
esperar(
    count(smsEnviados()) === $smsLim + 1
    && isset($limOtra['textos'][0]) && $limOtra['textos'][0] === textoLimiteEnvios(),
    "tras «otra», si la cédula ya alcanzó OTP_MAX_ENVIOS_HORA no se envía otro código",
    ['sms' => count(smsEnviados()), 'esperado_sms' => $smsLim + 1, 'ultimo' => $limOtra]
);

limpiarFakesPerfil();
unset($GLOBALS['otp_codigo_prueba']);



echo "\nAPI real (forma exacta de /consulta/)\n";

function envConsultaAssure(array $extra = []): array
{
    return array_merge(envPerfil([
        'PERFIL_API_URL_BUSCAR'    => 'https://api.ejemplo.com/consulta/',
        'PERFIL_API_URL_PERFIL'    => 'https://api.ejemplo.com/consulta/',
        'PERFIL_API_METODO'        => 'POST',
        'PERFIL_API_CUERPO_BUSCAR' => '{"NIT_CEDULACNS":"{cedula}"}',
        'PERFIL_API_CUERPO_PERFIL' => '{"NIT_CEDULACNS":"{cedula}"}',
        'PERFIL_API_AUTH_TIPO'     => 'bearer',
        'PERFIL_API_TOKEN'         => 'token-api-prueba',
        'PERFIL_CAMPO_TELEFONO'    => 'Data.0.CELULAR',
        'PERFIL_CAMPO_NOMBRE'      => 'Data.0.NOMBRE',
        'PERFIL_CAMPO_RAIZ_PERFIL' => 'Data.0',
        'PERFIL_CAMPOS_MOSTRAR'    => 'NOMBRE:Nombre,CEDULA:Cédula,EMAIL:Correo,CELULAR:Celular',
        'SMS_PROVEEDOR'            => 'log',
        'OTP_CANAL'                => 'sms',
        'OTP_SECRETO'              => 'secreto-otp-prueba',
    ]), $extra);
}

function respuestaAssure200(): string
{
    return json_encode([
        'status'  => 200,
        'message' => 'OK',
        'Data'    => [[
            'NOMBRE'  => 'Ana Pérez',
            'EMAIL'   => 'ana@ejemplo.invalid',
            'CELULAR' => '3001231450',
            'CEDULA'  => 123456,
        ]],
    ]);
}

$GLOBALS['api_llamadas_prueba'] = [];
prepararEntorno(envConsultaAssure());
limpiarFakesPerfil();
$GLOBALS['otp_codigo_prueba'] = '654321';
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) {
    $GLOBALS['api_llamadas_prueba'][] = compact('metodo', 'url', 'headers', 'cuerpo');
    $ced = '';
    if (is_string($cuerpo) && preg_match('/"NIT_CEDULACNS"\s*:\s*"(\d+)"/', $cuerpo, $m)) {
        $ced = $m[1];
    }
    if ($ced === '00000' || $ced === '12') {
        return ['http' => 404, 'body' => json_encode(['status' => '404', 'message' => 'Cédula no encontrada'])];
    }
    if ($ced === '99999') {
        return ['http' => 400, 'body' => json_encode(['status' => '400', 'message' => 'La cédula es inválida'])];
    }
    if ($ced === '123456') {
        return ['http' => 200, 'body' => respuestaAssure200()];
    }
    return ['http' => 404, 'body' => json_encode(['status' => '404', 'message' => 'Cédula no encontrada'])];
};

$clienteA = '573009998877';
simularEvento(payloadMeta('2', 'wamid.A0', 'text', null, $clienteA, 'Ana'));
$r400 = simularEvento(payloadMeta('99999', 'wamid.A400', 'text', null, $clienteA, 'Ana'));
esperar(
    isset($r400['textos'][0])
    && $r400['textos'][0] === textoCedulaNoEncontrada()
    && smsEnviados() === [],
    "HTTP 400 «cédula inválida» se trata como no encontrada, no como error de API",
    $r400
);

$r404 = simularEvento(payloadMeta('00000', 'wamid.A404', 'text', null, $clienteA, 'Ana'));
esperar(
    isset($r404['textos'][0]) && $r404['textos'][0] === textoCedulaNoEncontrada() && smsEnviados() === [],
    "HTTP 404 «Cédula no encontrada» se trata como no encontrada",
    $r404
);

$r200 = simularEvento(payloadMeta('123456', 'wamid.A200', 'text', null, $clienteA, 'Ana'));
$llA = $GLOBALS['api_llamadas_prueba'][2] ?? [];
esperar(
    isset($r200['textos'][0])
    && $r200['textos'][0] === 'Te enviamos un código por SMS al número terminado en 1450. Escríbelo aquí.'
    && count(smsEnviados()) === 1
    && smsEnviados()[0]['telefono'] === '573001231450'
    && ($llA['metodo'] ?? '') === 'POST'
    && ($llA['url'] ?? '') === 'https://api.ejemplo.com/consulta/'
    && ($llA['cuerpo'] ?? '') === '{"NIT_CEDULACNS":"123456"}'
    && in_array('Authorization: Bearer token-api-prueba', $llA['headers'] ?? [], true),
    "HTTP 200 con Data[0].CELULAR (10 dígitos) y CEDULA int: pide el código y el POST usa NIT_CEDULACNS",
    ['texto' => $r200['textos'][0] ?? '', 'sms_tel' => smsEnviados()[0]['telefono'] ?? '', 'cuerpo' => $llA['cuerpo'] ?? '']
);

$okA = simularEvento(payloadMeta('654321', 'wamid.AOK', 'text', null, $clienteA, 'Ana'));
$perfilEsp = "Estos son los datos de tu perfil:\n\nNombre: Ana Pérez\nCédula: 123456\nCorreo: ana@ejemplo.invalid\nCelular: 3001231450"
    . "\n\n" . textoOtraCedula();
esperar(
    isset($okA['textos'][0]) && $okA['textos'][0] === $perfilEsp,
    "tras el código, el perfil se arma con NOMBRE, CEDULA (int), EMAIL y CELULAR, y ofrece otra cédula",
    $okA['textos'][0] ?? ''
);

$rutaTel = valorPorRuta(json_decode(respuestaAssure200(), true), 'Data.0.CELULAR');
$rutaCed = valorPorRuta(json_decode(respuestaAssure200(), true), 'Data.0.CEDULA');
esperar(
    $rutaTel === '3001231450' && $rutaCed === 123456,
    "valorPorRuta lee Data.0.CELULAR y Data.0.CEDULA (entero)",
    null
);

limpiarFakesPerfil();

echo "\nPrueba de punta a punta contra la API real (SMS simulado, sin WhatsApp real)\n";
$tokenReal = getenv('PERFIL_API_TOKEN');
if (!is_string($tokenReal) || $tokenReal === '') {
    echo "  (omitida: no hay PERFIL_API_TOKEN en el entorno)\n";
} else {
    prepararEntorno(envConsultaAssure([
        'PERFIL_API_TOKEN' => $tokenReal,
    ]));
    limpiarFakesPerfil();
    unset($GLOBALS['http_externo_prueba']);
    $GLOBALS['otp_codigo_prueba'] = '112233';
    $clienteE = '573001110000';

    simularEvento(payloadMeta('2', 'wamid.E2E0', 'text', null, $clienteE, 'Prueba'));
    $noExiste = simularEvento(payloadMeta('00000', 'wamid.E2E000', 'text', null, $clienteE, 'Prueba'));
    esperar(
        isset($noExiste['textos'][0]) && $noExiste['textos'][0] === textoCedulaNoEncontrada() && smsEnviados() === [],
        "e2e: cédula 00000 → no encontrada, sin SMS",
        $noExiste['textos'][0] ?? ''
    );

    $busca = simularEvento(payloadMeta('123456', 'wamid.E2E1', 'text', null, $clienteE, 'Prueba'));
    $smsE = smsEnviados();
    $telSms = $smsE[0]['telefono'] ?? '';
    $ult4 = ultimosDigitosTelefono($telSms);
    esperar(
        isset($busca['textos'][0])
        && strpos($busca['textos'][0], 'Te enviamos un código por SMS al número terminado en ') === 0
        && strpos($busca['textos'][0], $ult4) !== false
        && strlen($ult4) === 4
        && strlen(preg_replace('/\D/', '', $telSms)) >= 10
        && count($smsE) === 1
        && strpos($smsE[0]['mensaje'], '112233') !== false
        && $smsE[0]['proveedor'] === 'log',
        "e2e: cédula 123456 → encuentra el celular (***{$ult4}) y deja el código en el canal simulado",
        ['aviso' => $busca['textos'][0] ?? '', 'tel' => '***' . $ult4]
    );

    $codigoE = codigoDelUltimoSms();
    $entrega = simularEvento(payloadMeta($codigoE, 'wamid.E2E2', 'text', null, $clienteE, 'Prueba'));
    $msg = $entrega['textos'][0] ?? '';
    $tieneNombre = (bool) preg_match('/^Nombre: .+$/m', $msg);
    $tieneCed = strpos($msg, "Cédula: 123456") !== false;
    $tieneCorreo = (bool) preg_match('/^Correo: \\S+@\\S+$/m', $msg);
    $tieneCel = (bool) preg_match('/^Celular: \\d{10,12}$/m', $msg);
    $prefijo = empiezaCon($msg, "Estos son los datos de tu perfil:\n\n");
    // Resumen enmascarado para el reporte, sin datos completos.
    $maskNombre = '***';
    $maskCorreo = '***';
    $maskCel = '***';
    if (preg_match('/^Nombre: (.+)$/m', $msg, $mn)) {
        $ps = preg_split('/\\s+/', trim($mn[1]));
        $maskNombre = implode(' ', array_map(function ($p) {
            return $p === '' ? '' : (function_exists('mb_substr') ? mb_substr($p, 0, 1, 'UTF-8') : substr($p, 0, 1)) . '***';
        }, $ps));
    }
    if (preg_match('/^Correo: (.+)$/m', $msg, $mc)) {
        $em = trim($mc[1]);
        $at = strpos($em, '@');
        $maskCorreo = $at === false ? '***' : substr($em, 0, 1) . '***' . substr($em, $at);
    }
    if (preg_match('/^Celular: (\\d+)$/m', $msg, $mcel)) {
        $maskCel = '***' . substr($mcel[1], -4);
    }
    $GLOBALS['perfil_e2e_enmascarado'] = "Estos son los datos de tu perfil:\n\nNombre: {$maskNombre}\nCédula: 123456\nCorreo: {$maskCorreo}\nCelular: {$maskCel}";
    esperar(
        $prefijo && $tieneNombre && $tieneCed && $tieneCorreo && $tieneCel,
        "e2e: el código simulado entrega el perfil con los 4 campos (valores enmascarados en el reporte)",
        $GLOBALS['perfil_e2e_enmascarado']
    );
    echo "  Perfil (enmascarado):\n";
    foreach (explode("\n", $GLOBALS['perfil_e2e_enmascarado']) as $ln) {
        echo "    {$ln}\n";
    }

    limpiarFakesPerfil();
    unset($GLOBALS['otp_codigo_prueba']);
}



echo "\nCódigo de verificación por correo (turboSMTP API + SMTP nativo)\n";

require_once __DIR__ . '/probar-correo.php';

esperar(enmascararCorreo('jose@gmail.com') === 'jo***@gmail.com', "enmascararCorreo: jose@gmail.com → jo***@gmail.com");
esperar(enmascararCorreo('ana@ejemplo.invalid') === 'an***@ejemplo.invalid', "enmascararCorreo: ana@ejemplo.invalid → an***@ejemplo.invalid");
esperar(enmascararCorreo('a@x.co') === 'a***@x.co', "enmascararCorreo: un solo carácter local");
esperar(!correoEsValido('no-es-correo') && !correoEsValido("ana@ejemplo.com\nCc:otro@x.com") && correoEsValido('ana@ejemplo.invalid'), "correoEsValido acepta un email y rechaza inyección CRLF");

establecerEnvParaPruebas(envBase(envPerfil(['OTP_CANAL' => 'sms'])));
esperar(canalesOtp() === ['sms'] && canalOtp() === 'sms', "OTP_CANAL por defecto (sms) no cambia");
establecerEnvParaPruebas(envBase(envPerfil(['OTP_CANAL' => 'correo,sms'])));
esperar(canalesOtp() === ['correo', 'sms'], "OTP_CANAL=correo,sms respeta la prioridad");
establecerEnvParaPruebas(envBase(envPerfil(['OTP_CANAL' => 'email'])));
esperar(canalesOtp() === ['correo'], "OTP_CANAL=email se normaliza a correo");

$jsonAssure = json_decode(respuestaAssure200(), true);
establecerEnvParaPruebas(envBase(envConsultaAssure(['PERFIL_CAMPO_CORREO' => 'Data.0.EMAIL'])));
esperar(correoDesdeRespuestaApi($jsonAssure) === 'ana@ejemplo.invalid', "PERFIL_CAMPO_CORREO=Data.0.EMAIL lee el correo de la API de Assure");
establecerEnvParaPruebas(envBase(envConsultaAssure(['PERFIL_CAMPO_CORREO' => ''])));
esperar(correoDesdeRespuestaApi($jsonAssure) === 'ana@ejemplo.invalid', "sin PERFIL_CAMPO_CORREO, el fallback encuentra Data.0.EMAIL");
establecerEnvParaPruebas(envBase(envPerfil(['PERFIL_CAMPO_CORREO' => 'campo.inexistente'])));
esperar(correoDesdeRespuestaApi($jsonAssure) === '', "si PERFIL_CAMPO_CORREO apunta a un campo ausente, no se inventa otro");

// Flujo opción 2 con correo simulado (CORREO_METODO=log)
prepararEntorno(envPerfil([
    'OTP_CANAL'              => 'correo',
    'CORREO_METODO'          => 'log',
    'CORREO_REMITENTE'       => 'noreply@ejemplo.invalid',
    'CORREO_NOMBRE_REMITENTE'=> 'Snoopy',
]));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '482913';
simularEvento(payloadMeta('2', 'wamid.C0', 'text', null, $clienteP, 'Ana'));
$porCorreo = simularEvento(payloadMeta('1020304050', 'wamid.C1', 'text', null, $clienteP, 'Ana'));
$cEnv = correoEnviados();
esperar(
    isset($porCorreo['textos'][0])
    && $porCorreo['textos'][0] === 'Te enviamos un código de verificación al correo an***@ejemplo.invalid. Escríbelo aquí.'
    && count($cEnv) === 1
    && $cEnv[0]['para'] === 'ana@ejemplo.invalid'
    && $cEnv[0]['asunto'] === 'Tu código de verificación'
    && strpos($cEnv[0]['texto'], '482913') !== false
    && strpos($cEnv[0]['html'], '482913') !== false
    && smsEnviados() === []
    && pasoPerfil($clienteP) === PERFIL_PASO_CODIGO,
    "OTP_CANAL=correo → envía el código por correo, avisa con el email enmascarado y no manda SMS",
    ['texto' => $porCorreo['textos'][0] ?? '', 'correos' => count($cEnv), 'sms' => count(smsEnviados())]
);

$okCorreo = simularEvento(payloadMeta('482913', 'wamid.C2', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($okCorreo['textos'][0]) && strpos($okCorreo['textos'][0], 'Estos son los datos de tu perfil:') === 0,
    "el código recibido por correo también entrega el perfil",
    $okCorreo['textos'][0] ?? ''
);

// Sin correo registrado
$regSinCorreo = [
    '1020304050' => ['telefono' => '573001231450', 'nombre' => 'Ana Pérez', 'plan' => 'Oro'],
];
prepararEntorno(envPerfil(['OTP_CANAL' => 'correo', 'CORREO_METODO' => 'log']));
limpiarFakesPerfil();
instalarApiFalsa($regSinCorreo);
simularEvento(payloadMeta('2', 'wamid.SC0', 'text', null, $clienteP, 'Ana'));
$sinMail = simularEvento(payloadMeta('1020304050', 'wamid.SC1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($sinMail['textos'][0]) && $sinMail['textos'][0] === textoSinCorreoRegistrado()
    && correoEnviados() === [] && smsEnviados() === [],
    "OTP_CANAL=correo sin email en la API → mensaje claro, sin envío",
    $sinMail
);

// Fallback correo,sms cuando no hay email
prepararEntorno(envPerfil(['OTP_CANAL' => 'correo,sms', 'CORREO_METODO' => 'log', 'SMS_PROVEEDOR' => 'log']));
limpiarFakesPerfil();
instalarApiFalsa($regSinCorreo);
$GLOBALS['otp_codigo_prueba'] = '111222';
simularEvento(payloadMeta('2', 'wamid.FB0', 'text', null, $clienteP, 'Ana'));
$fb = simularEvento(payloadMeta('1020304050', 'wamid.FB1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($fb['textos'][0])
    && strpos($fb['textos'][0], 'terminado en 1450') !== false
    && correoEnviados() === []
    && count(smsEnviados()) === 1
    && codigoDelUltimoSms() === '111222',
    "OTP_CANAL=correo,sms sin email → cae a SMS y el menú no se rompe",
    $fb
);

// Fallback cuando el correo falla
prepararEntorno(envPerfil(['OTP_CANAL' => 'correo,sms', 'CORREO_METODO' => 'log', 'SMS_PROVEEDOR' => 'log']));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '333444';
$GLOBALS['correo_forzar_fallo_prueba'] = true;
simularEvento(payloadMeta('2', 'wamid.FF0', 'text', null, $clienteP, 'Ana'));
$fbFail = simularEvento(payloadMeta('1020304050', 'wamid.FF1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($fbFail['textos'][0])
    && strpos($fbFail['textos'][0], 'terminado en 1450') !== false
    && count(correoEnviados()) === 1
    && !empty(correoEnviados()[0]['fallido'])
    && count(smsEnviados()) === 1
    && codigoDelUltimoSms() === '333444',
    "si el correo falla y hay respaldo SMS, se envía por SMS",
    $fbFail
);
unset($GLOBALS['correo_forzar_fallo_prueba']);

// Correo falla y no hay respaldo
prepararEntorno(envPerfil(['OTP_CANAL' => 'correo', 'CORREO_METODO' => 'log']));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['correo_forzar_fallo_prueba'] = true;
simularEvento(payloadMeta('2', 'wamid.CF0', 'text', null, $clienteP, 'Ana'));
$soloFail = simularEvento(payloadMeta('1020304050', 'wamid.CF1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($soloFail['textos'][0]) && $soloFail['textos'][0] === textoErrorEnvioCodigo()
    && pasoPerfil($clienteP) === PERFIL_PASO_CODIGO,
    "si el correo falla y no hay otro canal → avisa y permite reenviar",
    $soloFail
);
unset($GLOBALS['correo_forzar_fallo_prueba']);

// El comportamiento por defecto (SMS) sigue igual
prepararEntorno(envPerfil());
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '555111';
simularEvento(payloadMeta('2', 'wamid.DEF0', 'text', null, $clienteP, 'Ana'));
$defSms = simularEvento(payloadMeta('1020304050', 'wamid.DEF1', 'text', null, $clienteP, 'Ana'));
esperar(
    isset($defSms['textos'][0])
    && $defSms['textos'][0] === 'Te enviamos un código por SMS al número terminado en 1450. Escríbelo aquí.'
    && count(smsEnviados()) === 1
    && correoEnviados() === [],
    "sin cambiar OTP_CANAL, el código sigue yendo por SMS (comportamiento por defecto)",
    $defSms
);

// API HTTP de turboSMTP (mock de solicitudHttpExterna)
echo "  -- API HTTP turboSMTP --\n";
function envCorreoApi(array $extra = []): array
{
    return envBase(envPerfil(array_merge([
        'OTP_CANAL'               => 'correo',
        'CORREO_METODO'           => 'api',
        'CORREO_REMITENTE'        => 'noreply@ejemplo.invalid',
        'CORREO_NOMBRE_REMITENTE' => 'Snoopy Pruebas',
        'TURBOSMTP_CONSUMER_KEY'  => 'ck-de-prueba',
        'TURBOSMTP_CONSUMER_SECRET'=> 'cs-secreto-de-prueba-no-real',
        'TURBOSMTP_API_URL'       => 'https://api.turbo-smtp.com/api/v2/mail/send',
    ], $extra)));
}

$desdeLog = tamanoLogActual();
establecerEnvParaPruebas(envCorreoApi(['TURBOSMTP_CONSUMER_KEY' => '', 'TURBOSMTP_CONSUMER_SECRET' => '']));
$sinKey = enviarCorreo('ana@ejemplo.invalid', 'Asunto', 'Hola', '<p>Hola</p>');
$logSinKey = fragmentoNuevoDelLog($desdeLog);
esperar(
    empty($sinKey['ok']) && ($sinKey['proveedor'] ?? '') === 'turbosmtp'
    && strpos($logSinKey, 'cs-secreto') === false,
    "API sin claves → no envía y no escribe secretos en el log",
    $sinKey
);

$capturaApi = [];
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) use (&$capturaApi) {
    $capturaApi[] = compact('metodo', 'url', 'headers', 'cuerpo');
    return ['http' => 200, 'body' => json_encode(['message' => 'OK', 'mid' => 1475205839938715648])];
};
establecerEnvParaPruebas(envCorreoApi());
$desdeLog = tamanoLogActual();
$apiOk = enviarCodigoPorCorreo('ana@ejemplo.invalid', '482913');
$logApi = fragmentoNuevoDelLog($desdeLog);
$pet = $capturaApi[0] ?? [];
$cuerpoApi = json_decode((string) ($pet['cuerpo'] ?? ''), true);
esperar(
    !empty($apiOk['ok']) && ($apiOk['proveedor'] ?? '') === 'turbosmtp'
    && ($pet['metodo'] ?? '') === 'POST'
    && ($pet['url'] ?? '') === 'https://api.turbo-smtp.com/api/v2/mail/send'
    && in_array('consumerKey: ck-de-prueba', $pet['headers'] ?? [], true)
    && in_array('consumerSecret: cs-secreto-de-prueba-no-real', $pet['headers'] ?? [], true)
    && in_array('Content-Type: application/json', $pet['headers'] ?? [], true)
    && is_array($cuerpoApi)
    && ($cuerpoApi['from'] ?? '') === 'Snoopy Pruebas <noreply@ejemplo.invalid>'
    && ($cuerpoApi['to'] ?? '') === 'ana@ejemplo.invalid'
    && ($cuerpoApi['subject'] ?? '') === 'Tu código de verificación'
    && strpos((string) ($cuerpoApi['content'] ?? ''), '482913') !== false
    && strpos((string) ($cuerpoApi['html_content'] ?? ''), '482913') !== false
    && strpos($logApi, 'cs-secreto-de-prueba-no-real') === false
    && strpos($logApi, '482913') === false
    && strpos($logApi, 'an***@ejemplo.invalid') !== false,
    "API turboSMTP: POST /mail/send con consumerKey/Secret, from con nombre, texto+HTML, y el log no guarda el secreto ni el código",
    ['ok' => $apiOk, 'url' => $pet['url'] ?? '', 'from' => $cuerpoApi['from'] ?? '']
);

$capturaApi = [];
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) use (&$capturaApi) {
    $capturaApi[] = compact('metodo', 'url', 'headers', 'cuerpo');
    return ['http' => 401, 'body' => json_encode(['errorCode' => 3, 'message' => 'Invalid authorization token'])];
};
establecerEnvParaPruebas(envCorreoApi());
$api401 = enviarCorreo('ana@ejemplo.invalid', 'Hola', 'Hola', '');
esperar(empty($api401['ok']) && (int) ($api401['http'] ?? 0) === 401, "API turboSMTP: HTTP 401 se trata como fallo", $api401);

$capturaApi = [];
$GLOBALS['http_externo_prueba'] = function (string $metodo, string $url, array $headers, ?string $cuerpo) use (&$capturaApi) {
    $capturaApi[] = compact('metodo', 'url', 'headers', 'cuerpo');
    return ['http' => 200, 'body' => json_encode(['message' => 'error', 'errors' => ['nocredit']])];
};
$apiErr = enviarCorreo('ana@ejemplo.invalid', 'Hola', 'Hola', '');
esperar(empty($apiErr['ok']), "API turboSMTP: HTTP 200 con message=error se trata como fallo", $apiErr);
unset($GLOBALS['http_externo_prueba']);

// probar-correo.php protegido con token
$denegado = procesarPruebaCorreo(['clave' => 'mala'], [], 'GET');
esperar($denegado['http'] === 403 && empty($denegado['ok']), "probar-correo.php sin clave correcta → 403");
establecerEnvParaPruebas(envBase(envPerfil([
    'CORREO_METODO'        => 'log',
    'CORREO_PRUEBA_CLAVE'  => 'clave-prueba-correo',
    'CORREO_REMITENTE'     => 'noreply@ejemplo.invalid',
])));
$getOk = procesarPruebaCorreo(['clave' => 'clave-prueba-correo'], [], 'GET');
esperar($getOk['http'] === 200 && strpos($getOk['cuerpo'], 'Enviar prueba') !== false, "probar-correo.php con clave muestra el formulario");
limpiarFakesPerfil();
$postOk = procesarPruebaCorreo(
    ['clave' => 'clave-prueba-correo'],
    ['destino' => 'ana@ejemplo.invalid'],
    'POST'
);
esperar(
    !empty($postOk['ok']) && $postOk['http'] === 200
    && count(correoEnviados()) === 1
    && correoEnviados()[0]['para'] === 'ana@ejemplo.invalid'
    && strpos($postOk['cuerpo'], 'Borra este archivo') !== false,
    "probar-correo.php envía un mensaje de prueba (CORREO_METODO=log) y recuerda borrar el archivo",
    $postOk['http']
);

// Servidor SMTP falso real por socket
echo "  -- SMTP nativo contra servidor falso --\n";

function arrancarSmtpFalso(array $opts = []): array
{
    $captura = $opts['captura'] ?? (sys_get_temp_dir() . '/smtp-captura-' . getmypid() . '-' . mt_rand(1000, 9999) . '.json');
    @unlink($captura);
    $cmd = [
        PHP_BINARY,
        __DIR__ . '/smtp-falso.php',
        '--puerto=' . (string) ($opts['puerto'] ?? '0'),
        '--usuario=' . (string) ($opts['usuario'] ?? 'key-prueba'),
        '--clave=' . (string) ($opts['clave'] ?? 'secret-prueba'),
        '--auth=' . (string) ($opts['auth'] ?? 'ambos'),
        '--captura=' . $captura,
        '--timeout=' . (string) ($opts['timeout'] ?? '20'),
        '--fallar=' . (string) ($opts['fallar'] ?? '0'),
    ];
    $pipes = [];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'proc_open falló', 'captura' => $captura];
    }
    stream_set_timeout($pipes[1], 5);
    $linea = fgets($pipes[1]);
    if (!is_string($linea) || !preg_match('/^READY\\s+(\\S+)\\s+(\\d+)/', trim($linea), $m)) {
        $err = stream_get_contents($pipes[2]);
        foreach ($pipes as $pp) {
            if (is_resource($pp)) {
                fclose($pp);
            }
        }
        proc_terminate($proc);
        proc_close($proc);
        return ['ok' => false, 'error' => 'sin READY: ' . trim((string) $linea . ' ' . $err), 'captura' => $captura];
    }
    return [
        'ok'      => true,
        'proc'    => $proc,
        'pipes'   => $pipes,
        'host'    => $m[1],
        'puerto'  => (int) $m[2],
        'captura' => $captura,
    ];
}

function detenerSmtpFalso(array $h): void
{
    if (isset($h['pipes']) && is_array($h['pipes'])) {
        foreach ($h['pipes'] as $pp) {
            if (is_resource($pp)) {
                fclose($pp);
            }
        }
    }
    if (isset($h['proc']) && is_resource($h['proc'])) {
        $st = proc_get_status($h['proc']);
        if (is_array($st) && !empty($st['running']) && !empty($st['pid'])) {
            if (function_exists('posix_kill')) {
                @posix_kill((int) $st['pid'], defined('SIGTERM') ? SIGTERM : 15);
            }
        }
        @proc_terminate($h['proc']);
        @proc_close($h['proc']);
    }
}

function leerCapturaSmtp(string $ruta): array
{
    if (!is_readable($ruta)) {
        return [];
    }
    $j = json_decode((string) file_get_contents($ruta), true);
    return is_array($j) ? $j : [];
}

$smtpSrv = arrancarSmtpFalso(['auth' => 'login', 'usuario' => 'ck-smtp', 'clave' => 'cs-smtp-secreto']);
esperar(!empty($smtpSrv['ok']), "el servidor SMTP falso arranca y publica un puerto", $smtpSrv['error'] ?? $smtpSrv);
if (!empty($smtpSrv['ok'])) {
    establecerEnvParaPruebas(envBase([
        'CORREO_METODO'           => 'smtp',
        'CORREO_REMITENTE'        => 'noreply@ejemplo.invalid',
        'CORREO_NOMBRE_REMITENTE' => 'Snoopy Ñandú',
        'SMTP_HOST'               => $smtpSrv['host'],
        'SMTP_PUERTO'             => (string) $smtpSrv['puerto'],
        'SMTP_SEGURIDAD'          => 'none',
        'SMTP_USUARIO'            => 'ck-smtp',
        'SMTP_CLAVE'              => 'cs-smtp-secreto',
        'SMTP_TIMEOUT'            => '8',
        'SMTP_SSL_VERIFICAR'      => '0',
    ]));
    $desdeLog = tamanoLogActual();
    $plano = "Hola.\n.linea que empieza por punto\nFin.";
    $smtpOk = enviarCorreo('ana@ejemplo.invalid', 'Código ñ 123', $plano, '<p>Hola</p>');
    $logSmtp = fragmentoNuevoDelLog($desdeLog);
    // Dar un respiro para que el hijo escriba la captura
    $capt = [];
    for ($i = 0; $i < 20; $i++) {
        usleep(50000);
        $capt = leerCapturaSmtp($smtpSrv['captura']);
        if ($capt !== []) {
            break;
        }
    }
    $data = (string) ($capt[0]['data'] ?? '');
    esperar(
        !empty($smtpOk['ok'])
        && ($smtpOk['proveedor'] ?? '') === 'smtp'
        && ($capt[0]['from'] ?? '') === 'noreply@ejemplo.invalid'
        && in_array('ana@ejemplo.invalid', $capt[0]['to'] ?? [], true)
        && strpos($data, 'Subject: =?UTF-8?B?') !== false
        && strpos($data, 'From: =?UTF-8?B?') !== false
        && strpos($data, 'MIME-Version: 1.0') !== false
        && strpos($data, 'Content-Type: multipart/alternative') !== false
        && strpos($data, 'Date: ') !== false
        && strpos($data, 'Message-ID: ') !== false
        && strpos($data, '.linea que empieza por punto') !== false
        && strpos($logSmtp, 'cs-smtp-secreto') === false,
        "SMTP AUTH LOGIN: entrega MIME UTF-8 (Subject/From B64, Date, Message-ID, multipart) con dot-stuffing, sin filtrar la clave al log",
        ['ok' => $smtpOk, 'from' => $capt[0]['from'] ?? '', 'data_len' => strlen($data)]
    );
    detenerSmtpFalso($smtpSrv);
    @unlink($smtpSrv['captura']);
} else {
    esperar(false, "no se pudo probar SMTP AUTH LOGIN (el servidor falso no arrancó)", $smtpSrv);
}

$smtpPlain = arrancarSmtpFalso(['auth' => 'plain', 'usuario' => 'ck-smtp', 'clave' => 'cs-smtp-secreto']);
if (!empty($smtpPlain['ok'])) {
    establecerEnvParaPruebas(envBase([
        'CORREO_METODO'    => 'smtp',
        'CORREO_REMITENTE' => 'noreply@ejemplo.invalid',
        'SMTP_HOST'        => $smtpPlain['host'],
        'SMTP_PUERTO'      => (string) $smtpPlain['puerto'],
        'SMTP_SEGURIDAD'   => 'none',
        'SMTP_USUARIO'     => 'ck-smtp',
        'SMTP_CLAVE'       => 'cs-smtp-secreto',
        'SMTP_TIMEOUT'     => '8',
    ]));
    $plainOk = enviarCorreo('ana@ejemplo.invalid', 'Hola', 'Cuerpo de prueba SMTP PLAIN', '');
    $captP = [];
    for ($i = 0; $i < 20; $i++) {
        usleep(50000);
        $captP = leerCapturaSmtp($smtpPlain['captura']);
        if ($captP !== []) {
            break;
        }
    }
    esperar(!empty($plainOk['ok']) && isset($captP[0]['data']), "SMTP AUTH PLAIN envía el mensaje al servidor falso", $plainOk);
    detenerSmtpFalso($smtpPlain);
    @unlink($smtpPlain['captura']);
} else {
    esperar(false, "no se pudo probar SMTP AUTH PLAIN", $smtpPlain);
    detenerSmtpFalso($smtpPlain);
}

$smtpBad = arrancarSmtpFalso(['auth' => 'login', 'usuario' => 'ck-smtp', 'clave' => 'la-buena']);
if (!empty($smtpBad['ok'])) {
    establecerEnvParaPruebas(envBase([
        'CORREO_METODO'    => 'smtp',
        'CORREO_REMITENTE' => 'noreply@ejemplo.invalid',
        'SMTP_HOST'        => $smtpBad['host'],
        'SMTP_PUERTO'      => (string) $smtpBad['puerto'],
        'SMTP_SEGURIDAD'   => 'none',
        'SMTP_USUARIO'     => 'ck-smtp',
        'SMTP_CLAVE'       => 'clave-incorrecta',
        'SMTP_TIMEOUT'     => '8',
    ]));
    $bad = enviarCorreo('ana@ejemplo.invalid', 'Hola', 'No debería enviarse', '');
    esperar(empty($bad['ok']), "SMTP rechaza una contraseña incorrecta", $bad);
    detenerSmtpFalso($smtpBad);
    @unlink($smtpBad['captura']);
} else {
    esperar(false, "no se pudo probar el rechazo de AUTH", $smtpBad);
    detenerSmtpFalso($smtpBad);
}

// smtpPrepararDatos: dot-stuffing unitario
$stuff = smtpPrepararDatos("uno\n.punto\n..doble\nfin");
esperar(
    $stuff === "uno\r\n..punto\r\n...doble\r\nfin",
    "smtpPrepararDatos aplica CRLF y dot-stuffing"
);

limpiarFakesPerfil();
unset($GLOBALS['otp_codigo_prueba']);
prepararEntorno();


// ---------------------------------------------------------------------------
// Chat del CRM (módulo opcional): ganchos del bot, estados de entrega,
// endpoints y adaptadores. BD simulada en memoria; no hace falta sqlsrv.
// ---------------------------------------------------------------------------
echo "\nChat del CRM\n";

require_once __DIR__ . '/crm/bd_archivo.php';
require_once __DIR__ . '/crm/api.php';

$GLOBALS['crm_seq_wamid'] = 0;

/** Simula un evento con wamids de salida únicos, como hace Meta. */
function crmSimular(array $payload): array
{
    return simularEvento($payload, function (array $p, string $phoneId) {
        $GLOBALS['crm_seq_wamid']++;
        return ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.bot.' . $GLOBALS['crm_seq_wamid']]]]];
    });
}

function crmEnv(array $extra = []): array
{
    return array_merge(['CRM_HABILITADO' => '1', 'CRM_API_TOKEN' => 'token-crm-prueba-123'], $extra);
}

function crmNuevoRepo(): RepositorioCrmMemoria
{
    $repo = new RepositorioCrmMemoria();
    crmRepositorio($repo);
    return $repo;
}

/** Texto de todos los mensajes de una conversación, en orden. */
function crmTextos(RepositorioCrm $repo, int $convId): array
{
    return array_map(function ($m) {
        return $m['autor'] . ':' . $m['texto'];
    }, $repo->listarMensajes($convId, 0, 500));
}

function crmCapturarEnvios(?array $respuesta = null): void
{
    $GLOBALS['crm_envios_prueba'] = [];
    $GLOBALS['whatsapp_enviar_http'] = function (array $payload, string $phoneId) use ($respuesta) {
        $GLOBALS['crm_envios_prueba'][] = ['payload' => $payload, 'phone_id' => $phoneId];
        $GLOBALS['crm_seq_wamid']++;
        return $respuesta ?? ['ok' => true, 'http' => 200, 'body' => ['messages' => [['id' => 'wamid.crm.' . $GLOBALS['crm_seq_wamid']]]]];
    };
}

function crmApi(string $accion, string $metodo, array $query = [], array $cuerpo = [], ?string $token = 'token-crm-prueba-123'): array
{
    return crmApiManejar($accion, $metodo, $query, $cuerpo, $token === null ? '' : 'Bearer ' . $token);
}

$clienteCrm = '573001112233';

// --- 1. Apagado por defecto: el bot no toca el CRM ---------------------------
$ejemploEnv = (string) file_get_contents(__DIR__ . '/.env.example');
esperar(preg_match('/^CRM_HABILITADO=0$/m', $ejemploEnv) === 1, "CRM_HABILITADO=0 en .env.example (apagado por defecto)");

prepararEntorno();
$repo = crmNuevoRepo();
$repo->fallar = true; // si algún gancho lo tocara, lanzaría error
crmSimular(payloadMeta('hola', 'wamid.C_OFF1', 'text', null, $clienteCrm, 'Ana'));
$off = crmSimular(payloadMeta('3', 'wamid.C_OFF2', 'text', null, $clienteCrm, 'Ana'));
$repo->fallar = false;
esperar(
    $repo->listarConversaciones(null, 10) === [] && conversacionEnModoHumano($clienteCrm) && $off['avisos'] === 1,
    "con CRM apagado: opción 3 funciona como siempre y no escribe en el CRM",
    $off
);
$sesionOff = almacenConversaciones()->obtener($clienteCrm);
esperar(!isset($sesionOff['crm_historial']), "con CRM apagado: no se guarda historial en la sesión");

// --- 2. Opción 3 crea la conversación pendiente con el historial -------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('hola', 'wamid.C_H1', 'text', null, $clienteCrm, 'Ana'));
$op3 = crmSimular(payloadMeta('3', 'wamid.C_H2', 'text', null, $clienteCrm, 'Ana'));
$conv = $repo->obtenerConversacionAbierta($clienteCrm);
esperar($conv !== null && $conv['estado'] === 'pendiente' && $conv['nombre'] === 'Ana', "opción 3 → conversación en estado pendiente con el nombre", $conv);
$textosH = $conv !== null ? crmTextos($repo, (int) $conv['id']) : [];
esperar(
    count($textosH) === 4
    && $textosH[0] === 'cliente:hola' && strpos($textosH[1], 'bot:Hola, ¿qué tal?') === 0
    && $textosH[2] === 'cliente:3' && $textosH[3] === 'bot:' . $asesorEsperado,
    "el historial reciente (hola, menú, 3, respuesta del bot) queda en wa_mensajes en orden",
    $textosH
);
$msgs = $conv !== null ? $repo->listarMensajes((int) $conv['id'], 0, 10) : [];
esperar(
    isset($msgs[1]['wamid']) && strpos((string) $msgs[1]['wamid'], 'wamid.bot.') === 0 && $msgs[1]['estado_entrega'] === null
    && $msgs[0]['direccion'] === 'entrante' && $msgs[1]['direccion'] === 'saliente',
    "las respuestas del bot guardan su wamid y la dirección correcta",
    $msgs
);
$sesionC = almacenConversaciones()->obtener($clienteCrm);
esperar(!isset($sesionC['crm_historial']) && ($sesionC['modo'] ?? '') === 'humano', "tras volcar el historial se limpia de la sesión y sigue en modo humano");
esperar($op3['avisos'] === 1, "por defecto el aviso por WhatsApp al asesor sale igual (avisos=1)");

// Pedir 3 otra vez no duplica la conversación abierta
crmSimular(payloadMeta('3', 'wamid.C_H3', 'text', null, $clienteCrm, 'Ana'));
esperar(count($repo->listarConversaciones('abiertas', 10)) === 1, "no se crea una segunda conversación abierta para el mismo cliente");

// CRM_AVISO_WHATSAPP_ASESOR=0 omite el aviso solo si el CRM funcionó
prepararEntorno(crmEnv(['CRM_AVISO_WHATSAPP_ASESOR' => '0']));
$repo = crmNuevoRepo();
$sinAviso = crmSimular(payloadMeta('3', 'wamid.C_A1', 'text', null, '573009998877', 'Luis'));
esperar($sinAviso['avisos'] === 0 && $repo->obtenerConversacionAbierta('573009998877') !== null, "CRM_AVISO_WHATSAPP_ASESOR=0 → sin aviso por WhatsApp si el CRM guardó la conversación", $sinAviso);
prepararEntorno(crmEnv(['CRM_AVISO_WHATSAPP_ASESOR' => '0']));
$repo = crmNuevoRepo();
$repo->fallar = true;
$conFallo = crmSimular(payloadMeta('3', 'wamid.C_A2', 'text', null, '573009998877', 'Luis'));
esperar($conFallo['avisos'] === 1, "si el CRM falla, el aviso por WhatsApp al asesor sale igual", $conFallo);

// --- 3. Modo humano: el cliente escribe, se guarda y Snoopy calla ------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('3', 'wamid.C_M1', 'text', null, $clienteCrm, 'Ana'));
$hum = crmSimular(payloadMeta('Necesito ayuda con mi póliza', 'wamid.C_M2', 'text', null, $clienteCrm, 'Ana'));
$conv = $repo->obtenerConversacionAbierta($clienteCrm);
$ult = $conv !== null ? array_slice(crmTextos($repo, (int) $conv['id']), -1)[0] : '';
esperar($hum['textos'] === [] && $hum['silenciados'] === 1, "en modo humano Snoopy no responde", $hum);
esperar($ult === 'cliente:Necesito ayuda con mi póliza', "en modo humano el mensaje del cliente se guarda en wa_mensajes", $ult);
esperar(
    $conv !== null && $conv['ultimo_mensaje'] === 'Necesito ayuda con mi póliza' && $conv['ultimo_entrante_fecha'] !== null,
    "la conversación actualiza ultimo_mensaje y ultimo_entrante_fecha"
);
crmSimular(payloadMeta('', 'wamid.C_M3', 'image', ['image' => ['id' => 'IMG1']], $clienteCrm, 'Ana'));
$imgMsgs = $conv !== null ? $repo->listarMensajes((int) $conv['id'], 0, 500) : [];
$imgUlt = end($imgMsgs);
esperar($imgUlt !== false && $imgUlt['texto'] === '[image]' && $imgUlt['tipo'] === 'image', "un mensaje sin texto (imagen) se guarda como [image] con su tipo");

// Reintento de Meta con el mismo wamid no duplica
$antes = count($imgMsgs);
$idRep = $repo->agregarMensaje((int) $conv['id'], ['direccion' => 'entrante', 'autor' => 'cliente', 'texto' => 'x', 'tipo' => 'text', 'wamid' => 'wamid.C_M3', 'fecha' => crmAhoraUtc()]);
esperar(count($repo->listarMensajes((int) $conv['id'], 0, 500)) === $antes && $idRep === (int) $imgUlt['id'], "el mismo wamid no se guarda dos veces");

// --- 4. Privacidad: la consulta de perfil no se copia al CRM -----------------
prepararEntorno(crmEnv(envPerfil()));
limpiarFakesPerfil();
instalarApiFalsa($registroApi);
$GLOBALS['otp_codigo_prueba'] = '482913';
$repo = crmNuevoRepo();
$clientePC = '573001231450';
crmSimular(payloadMeta('2', 'wamid.C_P1', 'text', null, $clientePC, 'Ana'));
crmSimular(payloadMeta('1020304050', 'wamid.C_P2', 'text', null, $clientePC, 'Ana'));
crmSimular(payloadMeta('482913', 'wamid.C_P3', 'text', null, $clientePC, 'Ana'));
$sesPCDatos = almacenConversaciones()->obtener($clientePC);
$sesPC = (string) json_encode($sesPCDatos['crm_historial'] ?? [], JSON_UNESCAPED_UNICODE);
esperar(strpos($sesPC, '1020304050') === false && strpos($sesPC, '482913') === false && strpos($sesPC, 'ana@ejemplo') === false,
    "el historial no guarda la cédula, el código ni los datos del perfil", $sesPC);
crmSimular(payloadMeta('3', 'wamid.C_P4', 'text', null, $clientePC, 'Ana'));
$convPC = $repo->obtenerConversacionAbierta($clientePC);
$txtPC = $convPC !== null ? implode('|', crmTextos($repo, (int) $convPC['id'])) : '';
esperar($convPC !== null && strpos($txtPC, '[dato de verificación omitido]') !== false && strpos($txtPC, '1020304050') === false && strpos($txtPC, '482913') === false,
    "en el CRM la consulta de perfil queda como texto omitido", $txtPC);
limpiarFakesPerfil();

// --- 5. Cierre: el cliente escribe menu, o vence el modo humano --------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('3', 'wamid.C_X1', 'text', null, $clienteCrm, 'Ana'));
$volver = crmSimular(payloadMeta('menu', 'wamid.C_X2', 'text', null, $clienteCrm, 'Ana'));
$cerr = $repo->listarConversaciones('cerrada', 10);
esperar(
    count($cerr) === 1 && $cerr[0]['cerrada_por'] === 'cliente' && $repo->obtenerConversacionAbierta($clienteCrm) === null
    && isset($volver['textos'][0]) && strpos($volver['textos'][0], 'Hola, ¿qué tal?') === 0,
    "el cliente escribe menu → conversación cerrada (cliente) y Snoopy vuelve con el menú",
    $cerr
);
$ultC = array_slice(crmTextos($repo, (int) $cerr[0]['id']), -1)[0];
esperar($ultC === 'cliente:menu', "el menu del cliente queda como último mensaje antes de cerrar", $ultC);

prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$GLOBALS['tiempo_actual_prueba'] = 1750000000;
crmSimular(payloadMeta('3', 'wamid.C_V1', 'text', null, $clienteCrm, 'Ana'));
$GLOBALS['tiempo_actual_prueba'] = 1750000000 + 3 * 3600;
$venc = crmSimular(payloadMeta('hola otra vez', 'wamid.C_V2', 'text', null, $clienteCrm, 'Ana'));
$cerrV = $repo->listarConversaciones('cerrada', 10);
esperar(count($cerrV) === 1 && $cerrV[0]['cerrada_por'] === 'timeout' && $venc['textos'] !== [], "modo humano vencido (2 h) → conversación cerrada por timeout y vuelve el bot", $cerrV);
unset($GLOBALS['tiempo_actual_prueba']);

// asesor.php cierra también la conversación del CRM
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('3', 'wamid.C_AD1', 'text', null, $clienteCrm, 'Ana'));
procesarAccionAsesor('cerrar', $clienteCrm, 'clave-admin-prueba');
$cerrAd = $repo->listarConversaciones('cerrada', 10);
esperar(count($cerrAd) === 1 && $cerrAd[0]['cerrada_por'] === 'admin', "asesor.php?accion=cerrar también cierra la conversación del CRM (admin)", $cerrAd);

// El cron de inactividad también cierra la conversación del CRM cuando vence el modo humano
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$GLOBALS['tiempo_actual_prueba'] = 1750000000;
crmSimular(payloadMeta('3', 'wamid.C_CRON1', 'text', null, '573001110009', 'Fer'));
$GLOBALS['tiempo_actual_prueba'] = 1750000000 + 3 * 3600;
simularInactividad();
$cerrCron = $repo->listarConversaciones('cerrada', 10);
esperar(count($cerrCron) === 1 && $cerrCron[0]['cerrada_por'] === 'timeout', "el cron de inactividad cierra por timeout la conversación del CRM cuando vence el modo humano", $cerrCron);
unset($GLOBALS['tiempo_actual_prueba']);

// --- 6. Si la BD se cae, el bot sigue funcionando ----------------------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$repo->fallar = true;
$caida = crmSimular(payloadMeta('3', 'wamid.C_F1', 'text', null, $clienteCrm, 'Ana'));
$caida2 = crmSimular(payloadMeta('otra cosa', 'wamid.C_F2', 'text', null, $clienteCrm, 'Ana'));
$repo->fallar = false;
esperar(
    $caida['respondidos'] === 1 && $caida['avisos'] === 1 && conversacionEnModoHumano($clienteCrm) && $caida2['textos'] === [],
    "con la BD caída el bot responde, avisa al asesor y entra en modo humano sin romperse",
    [$caida, $caida2]
);

// --- 7. Estados de entrega (statuses del webhook) ----------------------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$cid = $repo->crearConversacion($clienteCrm, 'Ana', crmAhoraUtc());
$repo->agregarMensaje($cid, ['direccion' => 'saliente', 'autor' => 'asesor', 'texto' => 'Hola', 'wamid' => 'wamid.S1', 'estado_entrega' => 'enviado', 'fecha' => crmAhoraUtc()]);
$repo->agregarMensaje($cid, ['direccion' => 'entrante', 'autor' => 'cliente', 'texto' => 'Gracias', 'wamid' => 'wamid.S2', 'fecha' => crmAhoraUtc()]);
$payloadSt = function (string $wamid, string $status, array $extra = []) {
    $p = payloadSoloStatuses();
    $p['entry'][0]['changes'][0]['value']['statuses'] = [array_merge(['id' => $wamid, 'status' => $status, 'timestamp' => '1733240000', 'recipient_id' => '573001112233'], $extra)];
    return $p;
};
$aplicar = function (array $payload) {
    return crmActualizarEstadosEntrega(extraerEstadosEntrega($payload));
};
$estadoDe = function (string $w) use ($repo) {
    $m = $repo->obtenerMensajePorWamid($w);
    return $m['estado_entrega'] ?? null;
};
esperar($aplicar($payloadSt('wamid.S1', 'delivered')) === 1 && $estadoDe('wamid.S1') === 'entregado', "status delivered → estado_entrega = entregado");
esperar($aplicar($payloadSt('wamid.S1', 'read')) === 1 && $estadoDe('wamid.S1') === 'leido', "status read → estado_entrega = leido");
esperar($aplicar($payloadSt('wamid.S1', 'delivered')) === 0 && $estadoDe('wamid.S1') === 'leido', "un delivered tardío no retrocede un mensaje ya leído");
esperar($aplicar($payloadSt('wamid.S1', 'failed')) === 0 && $estadoDe('wamid.S1') === 'leido', "un failed no pisa un mensaje ya entregado/leído");
esperar($aplicar($payloadSt('wamid.NOEXISTE', 'sent')) === 0, "status de un wamid desconocido se ignora sin error");
esperar($aplicar($payloadSt('wamid.S2', 'read')) === 0, "los mensajes entrantes no reciben estado de entrega");
$repo->agregarMensaje($cid, ['direccion' => 'saliente', 'autor' => 'asesor', 'texto' => 'Otro', 'wamid' => 'wamid.S3', 'estado_entrega' => 'enviado', 'fecha' => crmAhoraUtc()]);
$aplicar($payloadSt('wamid.S3', 'failed', ['errors' => [['code' => 131047, 'title' => 'Re-engagement message']]]));
$m3 = $repo->obtenerMensajePorWamid('wamid.S3');
esperar($m3['estado_entrega'] === 'fallido' && strpos((string) $m3['error_entrega'], '131047') !== false, "status failed guarda fallido y el código de error", $m3);
$parseados = extraerEstadosEntrega($payloadSt('wamid.S1', 'sent'));
esperar(count($parseados) === 1 && $parseados[0]['id'] === 'wamid.S1' && $parseados[0]['status'] === 'sent', "extraerEstadosEntrega lee id y status del webhook", $parseados);
prepararEntorno();
$repoOff = crmNuevoRepo();
esperar(crmActualizarEstadosEntrega(extraerEstadosEntrega($payloadSt('wamid.S1', 'delivered'))) === 0, "con CRM apagado los statuses no tocan la BD");
$tablaEstados = [
    [null, 'enviado', true], ['enviado', 'entregado', true], ['entregado', 'leido', true], ['leido', 'entregado', false],
    ['entregado', 'enviado', false], ['enviado', 'fallido', true], ['entregado', 'fallido', false], ['leido', 'leido', false],
];
$okTabla = true;
foreach ($tablaEstados as $f) {
    if (crmEstadoEntregaAplica($f[0], $f[1]) !== $f[2]) {
        $okTabla = false;
    }
}
esperar($okTabla && crmEstadoEntregaDesdeMeta('read') === 'leido' && crmEstadoEntregaDesdeMeta('raro') === null, "orden de estados de entrega y traducción desde Meta");

// --- 8. API: autenticación ---------------------------------------------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
esperar(crmApi('conversaciones', 'GET', [], [], null)['http'] === 401, "API sin token → 401");
esperar(crmApi('conversaciones', 'GET', [], [], 'token-equivocado')['http'] === 401, "API con token equivocado → 401");
esperar(crmApiManejar('conversaciones', 'GET', [], [], 'Basic abc')['http'] === 401, "API con esquema distinto de Bearer → 401");
esperar(crmApi('conversaciones', 'GET')['http'] === 200, "API con el token correcto → 200");
prepararEntorno(crmEnv(['CRM_API_TOKEN' => '']));
crmNuevoRepo();
esperar(crmApiManejar('conversaciones', 'GET', [], [], 'Bearer ')['http'] === 503 && crmApiManejar('conversaciones', 'GET', [], [], 'Bearer cualquiera')['http'] === 503, "sin CRM_API_TOKEN en .env la API responde 503 (nunca abierta)");
prepararEntorno(['CRM_API_TOKEN' => 'token-crm-prueba-123']);
crmNuevoRepo();
esperar(crmApi('conversaciones', 'GET')['http'] === 404, "con CRM_HABILITADO=0 la API responde 404");
prepararEntorno(crmEnv());
crmNuevoRepo();
esperar(crmApi('conversaciones', 'POST')['http'] === 405 && crmApi('tomar', 'GET')['http'] === 405, "método incorrecto → 405");
esperar(crmApi('borrar', 'POST')['http'] === 404, "ruta desconocida → 404");

// --- 9. API: listar, mensajes, tomar -----------------------------------------
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('3', 'wamid.C_L1', 'text', null, '573001110001', 'Ana'));
crmSimular(payloadMeta('3', 'wamid.C_L2', 'text', null, '573001110002', 'Beto'));
$lista = crmApi('conversaciones', 'GET', ['estado' => 'pendiente']);
esperar($lista['http'] === 200 && count($lista['body']['conversaciones']) === 2, "GET conversaciones?estado=pendiente lista las 2 pendientes", $lista);
$c1 = $lista['body']['conversaciones'][1];
esperar(
    isset($c1['creada']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $c1['creada']) === 1 && $c1['ventana_24h_abierta'] === true && array_key_exists('ultimo_mensaje', $c1),
    "las fechas salen en ISO 8601 UTC y trae ventana_24h_abierta",
    $c1
);
esperar(crmApi('conversaciones', 'GET', ['estado' => 'inventado'])['http'] === 400, "estado inválido → 400");
esperar(count(crmApi('conversaciones', 'GET', ['estado' => 'cerrada'])['body']['conversaciones']) === 0, "filtro cerrada sin resultados");

$idA = (int) $repo->obtenerConversacionAbierta('573001110001')['id'];
$msgsA = crmApi('mensajes', 'GET', ['conversacion_id' => $idA]);
esperar($msgsA['http'] === 200 && count($msgsA['body']['mensajes']) === 2 && $msgsA['body']['ultimo_id'] > 0, "GET mensajes devuelve el historial y ultimo_id", $msgsA);
$vacio = crmApi('mensajes', 'GET', ['conversacion_id' => $idA, 'desde_id' => $msgsA['body']['ultimo_id']]);
esperar($vacio['http'] === 200 && $vacio['body']['mensajes'] === [] && $vacio['body']['ultimo_id'] === $msgsA['body']['ultimo_id'], "polling con desde_id no devuelve nada si no hay mensajes nuevos");
crmSimular(payloadMeta('¿Siguen ahí?', 'wamid.C_L3', 'text', null, '573001110001', 'Ana'));
$nuevo = crmApi('mensajes', 'GET', ['conversacion_id' => $idA, 'desde_id' => $msgsA['body']['ultimo_id']]);
esperar(count($nuevo['body']['mensajes']) === 1 && $nuevo['body']['mensajes'][0]['texto'] === '¿Siguen ahí?', "polling con desde_id devuelve solo el mensaje nuevo", $nuevo);
esperar(crmApi('mensajes', 'GET', ['conversacion_id' => 9999])['http'] === 404 && crmApi('mensajes', 'GET')['http'] === 400, "mensajes: conversación inexistente 404, sin id 400");

$tom = crmApi('tomar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'asesor_nombre' => 'Laura']);
esperar($tom['http'] === 200 && $tom['body']['conversacion']['estado'] === 'en_atencion' && $tom['body']['conversacion']['asesor_id'] === '7', "POST tomar asigna el asesor y pasa a en_atencion", $tom);
esperar(crmApi('tomar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7'])['http'] === 200, "tomar de nuevo por el mismo asesor es idempotente");
$otro = crmApi('tomar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '9']);
esperar($otro['http'] === 409 && $otro['body']['error'] === 'tomada_por_otro' && $otro['body']['asesor_id'] === '7', "otro asesor no puede tomarla: 409 tomada_por_otro", $otro);
esperar(crmApi('tomar', 'POST', [], ['conversacion_id' => $idA])['http'] === 400, "tomar sin asesor_id → 400");
esperar(crmApi('tomar', 'POST', [], ['conversacion_id' => 9999, 'asesor_id' => '7'])['http'] === 404, "tomar conversación inexistente → 404");
esperar(count(crmApi('conversaciones', 'GET', ['estado' => 'en_atencion'])['body']['conversaciones']) === 1, "la lista en_atencion muestra la tomada");

// --- 10. API: enviar mensaje -------------------------------------------------
$idB = (int) $repo->obtenerConversacionAbierta('573001110002')['id'];
esperar(crmApi('enviar', 'POST', [], ['conversacion_id' => $idB, 'asesor_id' => '7', 'texto' => 'Hola'])['body']['error'] === 'no_tomada', "enviar sin tomar antes → 409 no_tomada");
esperar(crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '9', 'texto' => 'Hola'])['http'] === 403, "enviar desde otro asesor → 403");
esperar(crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => '   '])['http'] === 400, "enviar texto vacío → 400");
esperar(crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => str_repeat('a', 4097)])['http'] === 400, "enviar más de 4096 caracteres → 400");

crmCapturarEnvios();
$env = crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => 'Hola Ana, soy Laura. ¿En qué te ayudo?']);
$p0 = $GLOBALS['crm_envios_prueba'][0]['payload'] ?? [];
esperar(
    $env['http'] === 200 && $env['body']['ok'] === true && count($GLOBALS['crm_envios_prueba']) === 1
    && ($p0['to'] ?? '') === '573001110001' && ($p0['text']['body'] ?? '') === 'Hola Ana, soy Laura. ¿En qué te ayudo?'
    && ($GLOBALS['crm_envios_prueba'][0]['phone_id'] ?? '') === '100000000000001',
    "POST enviar manda el texto al cliente por WhatsApp (número y phone_number_id correctos)",
    [$env, $GLOBALS['crm_envios_prueba']]
);
$guardado = $repo->obtenerMensajePorWamid((string) ($env['body']['wamid'] ?? 'x'));
esperar(
    $guardado !== null && $guardado['autor'] === 'asesor' && $guardado['direccion'] === 'saliente'
    && $guardado['estado_entrega'] === 'enviado' && $guardado['asesor_id'] === '7',
    "el mensaje del asesor se guarda con su wamid, autor asesor y estado enviado",
    $guardado
);
$sesionAs = almacenConversaciones()->obtener('573001110001');
esperar(($sesionAs['modo'] ?? '') === 'humano', "tras enviar, la sesión sigue en modo humano (Snoopy callado)");
$st = $aplicar($payloadSt((string) $env['body']['wamid'], 'delivered'));
esperar($st === 1 && $repo->obtenerMensajePorWamid((string) $env['body']['wamid'])['estado_entrega'] === 'entregado', "el status delivered del mensaje del asesor actualiza su estado en la BD");
$respuestaMeta = json_encode($env, JSON_UNESCAPED_UNICODE);
esperar(strpos((string) $respuestaMeta, 'token-crm-prueba-123') === false && strpos((string) $respuestaMeta, 'token-de-prueba-no-real') === false, "la respuesta de la API no revela tokens");

// Ventana de 24 h cerrada
$GLOBALS['tiempo_actual_prueba'] = tiempoActual() + 25 * 3600;
crmCapturarEnvios();
$vent = crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => 'Seguimos?']);
esperar(
    $vent['http'] === 409 && $vent['body']['error'] === 'ventana_24h_cerrada' && $vent['body']['requiere_plantilla'] === true
    && strpos($vent['body']['mensaje'], 'plantilla') !== false && $GLOBALS['crm_envios_prueba'] === [],
    "ventana de 24 h cerrada → 409 ventana_24h_cerrada, pide plantilla y no envía nada",
    $vent
);
$listaV = crmApi('conversaciones', 'GET', ['estado' => 'en_atencion']);
esperar($listaV['body']['conversaciones'][0]['ventana_24h_abierta'] === false, "la lista marca ventana_24h_abierta=false");
unset($GLOBALS['tiempo_actual_prueba']);

// Meta rechaza con 131047 aunque nuestro reloj creyera que había ventana
crmCapturarEnvios(['ok' => false, 'http' => 400, 'body' => ['error' => ['code' => 131047, 'message' => 'Re-engagement message']]]);
$m131 = crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => 'Hola']);
esperar($m131['http'] === 409 && $m131['body']['error'] === 'ventana_24h_cerrada', "error 131047 de Meta se traduce al mismo error claro de plantilla", $m131);
crmCapturarEnvios(['ok' => false, 'http' => 500, 'body' => ['error' => ['code' => 1, 'message' => 'x']]]);
$m500 = crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => 'Hola']);
$antesFallo = count($repo->listarMensajes($idA, 0, 500));
esperar($m500['http'] === 502 && $m500['body']['error'] === 'whatsapp_rechazo' && count($repo->listarMensajes($idA, 0, 500)) === $antesFallo, "si WhatsApp rechaza (otro error) → 502 y no se guarda el mensaje", $m500);

// --- 11. API: cerrar ---------------------------------------------------------
crmCapturarEnvios();
$cierre = crmApi('cerrar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'despedida' => true]);
$pDesp = $GLOBALS['crm_envios_prueba'][0]['payload'] ?? [];
esperar(
    $cierre['http'] === 200 && $cierre['body']['despedida_enviada'] === true && strpos((string) ($pDesp['text']['body'] ?? ''), 'escribe *menu*') !== false,
    "POST cerrar con despedida=true envía el mensaje de despedida",
    $cierre
);
$convCerr = $repo->obtenerConversacion($idA);
esperar($convCerr['estado'] === 'cerrada' && $convCerr['cerrada_por'] === 'asesor' && $convCerr['cerrada_en'] !== null, "la conversación queda cerrada (por asesor)");
$sesCerr = almacenConversaciones()->obtener('573001110001');
esperar(($sesCerr['modo'] ?? '') === 'bot' && !conversacionEnModoHumano('573001110001'), "al cerrar sale del modo humano: Snoopy vuelve");
$despGuardada = array_slice(crmTextos($repo, $idA), -1)[0];
esperar(strpos($despGuardada, 'asesor:Gracias por escribirnos') === 0, "la despedida se guarda en el historial", $despGuardada);
crmCapturarEnvios();
$vuelta = crmSimular(payloadMeta('hola', 'wamid.C_BACK', 'text', null, '573001110001', 'Ana'));
esperar(isset($vuelta['textos'][0]) && strpos($vuelta['textos'][0], 'Hola, ¿qué tal?') === 0, "tras cerrar, el cliente escribe y Snoopy responde con el menú", $vuelta);
$otraVez = crmApi('cerrar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7']);
esperar($otraVez['http'] === 200 && $otraVez['body']['ya_cerrada'] === true, "cerrar una conversación ya cerrada es idempotente");
esperar(crmApi('enviar', 'POST', [], ['conversacion_id' => $idA, 'asesor_id' => '7', 'texto' => 'hola'])['body']['error'] === 'conversacion_cerrada', "enviar a una conversación cerrada → 409 conversacion_cerrada");
esperar(crmApi('cerrar', 'POST', [], ['conversacion_id' => $idB, 'asesor_id' => '9', 'despedida' => 'Chao'])['http'] === 200, "cerrar una pendiente (sin asesor asignado) funciona");

// despedida con texto propio y con ventana cerrada
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('3', 'wamid.C_D1', 'text', null, '573001110003', 'Caro'));
$idC = (int) $repo->obtenerConversacionAbierta('573001110003')['id'];
crmApi('tomar', 'POST', [], ['conversacion_id' => $idC, 'asesor_id' => '7']);
crmCapturarEnvios();
$propia = crmApi('cerrar', 'POST', [], ['conversacion_id' => $idC, 'asesor_id' => '7', 'despedida' => 'Listo, quedamos atentos.']);
esperar($propia['body']['despedida_enviada'] === true && ($GLOBALS['crm_envios_prueba'][0]['payload']['text']['body'] ?? '') === 'Listo, quedamos atentos.', "cerrar con despedida como texto envía ese texto");
crmSimular(payloadMeta('3', 'wamid.C_D2', 'text', null, '573001110004', 'Dani'));
$idD = (int) $repo->obtenerConversacionAbierta('573001110004')['id'];
crmApi('tomar', 'POST', [], ['conversacion_id' => $idD, 'asesor_id' => '7']);
$GLOBALS['tiempo_actual_prueba'] = tiempoActual() + 30 * 3600;
crmCapturarEnvios();
$sinVentana = crmApi('cerrar', 'POST', [], ['conversacion_id' => $idD, 'asesor_id' => '7', 'despedida' => true]);
esperar(
    $sinVentana['body']['despedida_enviada'] === false && $sinVentana['body']['despedida_motivo'] === 'ventana_24h_cerrada'
    && $GLOBALS['crm_envios_prueba'] === [] && $repo->obtenerConversacion($idD)['estado'] === 'cerrada',
    "cerrar con ventana cerrada: cierra igual pero no envía la despedida y lo avisa",
    $sinVentana
);
unset($GLOBALS['tiempo_actual_prueba']);
esperar(crmApi('cerrar', 'POST', [], ['conversacion_id' => 1, 'asesor_id' => '99'])['http'] === 200, "cerrar por un asesor en una conversación ya cerrada no falla");

// Un segundo clic en Cerrar no debe volver a mandar la despedida (causa de 3 despedidas en la conv. 5).
crmSimular(payloadMeta('3', 'wamid.C_DESP1', 'text', null, '573001110066', 'Fabi'));
$idDoble = (int) $repo->obtenerConversacionAbierta('573001110066')['id'];
crmApi('tomar', 'POST', [], ['conversacion_id' => $idDoble, 'asesor_id' => '7']);
crmCapturarEnvios();
$cierre1 = crmApi('cerrar', 'POST', [], ['conversacion_id' => $idDoble, 'asesor_id' => '7', 'despedida' => true]);
$cierre2 = crmApi('cerrar', 'POST', [], ['conversacion_id' => $idDoble, 'asesor_id' => '7', 'despedida' => true]);
$despFab = array_values(array_filter($repo->listarMensajes($idDoble, 0, 50), function ($m) {
    return $m['autor'] === 'asesor' && strpos((string) $m['texto'], 'Gracias por escribirnos') === 0;
}));
esperar(
    $cierre1['http'] === 200 && $cierre1['body']['despedida_enviada'] === true
    && $cierre2['http'] === 200 && !empty($cierre2['body']['ya_cerrada']) && ($cierre2['body']['despedida_enviada'] ?? true) === false
    && count($GLOBALS['crm_envios_prueba']) === 1 && count($despFab) === 1,
    "cerrar dos veces con despedida: un solo envío a WhatsApp y una sola fila guardada",
    ['c1' => $cierre1, 'c2' => $cierre2, 'envios' => count($GLOBALS['crm_envios_prueba']), 'filas' => count($despFab)]
);

crmSimular(payloadMeta('3', 'wamid.C_D3', 'text', null, '573001110005', 'Eli'));
$idE = (int) $repo->obtenerConversacionAbierta('573001110005')['id'];
crmApi('tomar', 'POST', [], ['conversacion_id' => $idE, 'asesor_id' => '7']);
esperar(crmApi('cerrar', 'POST', [], ['conversacion_id' => $idE, 'asesor_id' => '9'])['http'] === 403, "otro asesor no puede cerrar una conversación que atiende alguien más (403)");

// La API devuelve 500 genérico sin filtrar el error interno
$repo->fallar = true;
$e500 = crmApi('conversaciones', 'GET');
$repo->fallar = false;
esperar($e500['http'] === 500 && strpos((string) json_encode($e500['body']), 'simulada') === false, "error interno de BD → 500 genérico (sin detalle interno)", $e500);

// --- 12. Adaptador HTTP ------------------------------------------------------
prepararEntorno(['CRM_HABILITADO' => '1', 'CRM_BD_TIPO' => 'http', 'CRM_HTTP_URL' => 'https://crm.ejemplo.invalid/api/repo', 'CRM_HTTP_TOKEN' => 'token-http-prueba']);
crmRepositorio(null, true);
$llamadasHttp = [];
$GLOBALS['crm_http_falso'] = function (string $url, string $cuerpo, string $token) use (&$llamadasHttp) {
    $llamadasHttp[] = ['url' => $url, 'cuerpo' => json_decode($cuerpo, true), 'token' => $token];
    $op = json_decode($cuerpo, true)['op'];
    if ($op === 'crearConversacion') {
        return json_encode(['ok' => true, 'datos' => 41]);
    }
    if ($op === 'obtenerConversacionAbierta') {
        return json_encode(['ok' => true, 'datos' => null]);
    }
    return json_encode(['ok' => false, 'error' => 'no soportado']);
};
$repoHttp = crmRepositorio();
esperar($repoHttp instanceof RepositorioCrmHttp, "CRM_BD_TIPO=http usa el adaptador HTTP");
$idHttp = $repoHttp->crearConversacion('573001112233', 'Ana', '2026-12-04 21:00:00');
esperar(
    $idHttp === 41 && $llamadasHttp[0]['cuerpo'] === ['op' => 'crearConversacion', 'args' => ['573001112233', 'Ana', '2026-12-04 21:00:00']]
    && $llamadasHttp[0]['token'] === 'token-http-prueba' && $llamadasHttp[0]['url'] === 'https://crm.ejemplo.invalid/api/repo',
    "el adaptador HTTP envía {op, args} con el token del .env",
    $llamadasHttp
);
esperar($repoHttp->obtenerConversacionAbierta('1') === null, "el adaptador HTTP traduce datos=null a null");
$errHttp = false;
try {
    $repoHttp->obtenerConversacion(1);
} catch (RuntimeException $e) {
    $errHttp = strpos($e->getMessage(), 'no soportado') !== false;
}
esperar($errHttp, "el adaptador HTTP lanza error si el CRM responde ok=false");
// Y con el adaptador caído, el gancho del bot no rompe nada
$GLOBALS['crm_http_falso'] = function () { return 'esto no es json'; };
prepararEntorno(['CRM_HABILITADO' => '1', 'CRM_BD_TIPO' => 'http', 'CRM_HTTP_URL' => 'https://crm.ejemplo.invalid/api/repo']);
crmRepositorio(null, true);
$httpCaido = crmSimular(payloadMeta('3', 'wamid.C_HTTP', 'text', null, $clienteCrm, 'Ana'));
esperar($httpCaido['respondidos'] === 1 && $httpCaido['avisos'] === 1, "con el CRM HTTP caído el bot sigue respondiendo y avisando al asesor");
unset($GLOBALS['crm_http_falso']);

// --- 13. Adaptador PDO (con un PDO falso: valida SQL parametrizado) ----------
class CrmFakeStmt
{
    public $sql;
    public $params = [];
    public $filas = [];
    public $fetchColumn = 5;
    public $rowCount = 1;
    public function __construct($sql, array $filas, $col, $rc) { $this->sql = $sql; $this->filas = $filas; $this->fetchColumn = $col; $this->rowCount = $rc; }
    public function bindValue($i, $v, $t = null) { $this->params[$i] = $v; }
    public function execute() { $GLOBALS['crm_sql_log'][] = ['sql' => $this->sql, 'params' => $this->params]; return true; }
    public function fetch($modo = null) { return $this->filas === [] ? false : array_shift($this->filas); }
    public function fetchColumn() { return $this->fetchColumn; }
    public function rowCount() { return $this->rowCount; }
}
class CrmFakePdo
{
    public $filas = [];
    public $rowCount = 1;
    public $eventos = [];
    public $fetchColumn = 5;
    public function prepare($sql) { return new CrmFakeStmt($sql, $this->filas, $this->fetchColumn, $this->rowCount); }
    public function beginTransaction() { $this->eventos[] = 'begin'; return true; }
    public function commit() { $this->eventos[] = 'commit'; return true; }
    public function rollBack() { $this->eventos[] = 'rollback'; return true; }
    public function inTransaction() { return true; }
}
$GLOBALS['crm_sql_log'] = [];
$fakePdo = new CrmFakePdo();
$repoPdo = new RepositorioCrmPdo($fakePdo);
$ataque = "'; DROP TABLE dbo.wa_mensajes; --";
$idMsgPdo = $repoPdo->agregarMensaje(3, ['direccion' => 'entrante', 'autor' => 'cliente', 'texto' => $ataque, 'tipo' => 'text', 'wamid' => null, 'fecha' => '2026-12-04 21:00:00']);
$sqls = implode("\n", array_column($GLOBALS['crm_sql_log'], 'sql'));
$todosParams = json_encode(array_column($GLOBALS['crm_sql_log'], 'params'), JSON_UNESCAPED_UNICODE);
esperar(
    $idMsgPdo === 5 && strpos($sqls, 'DROP TABLE') === false && strpos((string) $todosParams, 'DROP TABLE') !== false
    && strpos($sqls, 'OUTPUT INSERTED.id') !== false && $fakePdo->eventos === ['begin', 'commit'],
    "PDO: el texto del cliente va como parámetro (nunca dentro del SQL), con transacción y OUTPUT INSERTED.id",
    $sqls
);
$GLOBALS['crm_sql_log'] = [];
$repoPdo->listarConversaciones('pendiente', 9999);
$repoPdo->listarMensajes(3, 10, 5);
$sqls2 = implode("\n", array_column($GLOBALS['crm_sql_log'], 'sql'));
esperar(strpos($sqls2, 'TOP (500)') !== false && strpos($sqls2, 'TOP (5)') !== false && strpos($sqls2, 'LIMIT') === false, "PDO: usa TOP (N) de SQL Server y limita a 500", $sqls2);
esperar(
    strpos($sqls, '[dbo].[wa_conversaciones]') !== false && strpos($sqls, '[dbo].[wa_mensajes]') !== false
    && strpos($sqls2, '[dbo].[wa_conversaciones]') !== false && strpos($sqls2, '[dbo].[wa_mensajes]') !== false,
    "PDO: por defecto las consultas usan [dbo].[wa_conversaciones] y [dbo].[wa_mensajes]",
    $sqls . "\n" . $sqls2
);
$resTomar = $repoPdo->tomarConversacion(3, '7', 'Laura', '2026-12-04 21:00:00');
esperar($resTomar === ['ok' => true], "PDO: tomar usa UPDATE condicionado y rowCount para ser atómico");
$fakePdo->rowCount = 0;
$fakePdo->filas = [];
$resNo = $repoPdo->tomarConversacion(3, '7', 'Laura', '2026-12-04 21:00:00');
esperar($resNo === ['ok' => false, 'motivo' => 'no_existe'], "PDO: tomar sin filas afectadas y sin conversación → no_existe", $resNo);
$GLOBALS['crm_sql_log'] = [];
$fakePdo->filas = [[0 => 3]];
$fakePdo->fetchColumn = 3;
$repoPdoClose = new RepositorioCrmPdo($fakePdo);
$cerrePdo = $repoPdoClose->cerrarConversacion(3, 'asesor', '2026-12-07 20:00:00');
$sqlCierre = implode("\n", array_column($GLOBALS['crm_sql_log'], 'sql'));
esperar(
    $cerrePdo === true && strpos($sqlCierre, 'OUTPUT INSERTED.id') !== false && strpos($sqlCierre, "estado <> 'cerrada'") !== false,
    "PDO: cerrar usa OUTPUT INSERTED.id (no rowCount) y solo afecta filas aún abiertas",
    $sqlCierre
);
$GLOBALS['crm_sql_log'] = [];
$fakePdo->filas = [];
$fakePdo->fetchColumn = false;
esperar(
    (new RepositorioCrmPdo($fakePdo))->cerrarConversacion(3, 'asesor', '2026-12-07 20:00:00') === false,
    "PDO: cerrar una ya cerrada (OUTPUT vacío) devuelve false y no reenvía despedida"
);


prepararEntorno([
    'CRM_BD_ESQUEMA' => 'dbo',
    'CRM_TABLA_CONVERSACIONES' => 'crm_conv_personalizada',
    'CRM_TABLA_MENSAJES' => 'crm_msj_personalizada',
]);
$GLOBALS['crm_sql_log'] = [];
$fakePdoNombres = new CrmFakePdo();
$repoNombres = new RepositorioCrmPdo($fakePdoNombres);
$repoNombres->obtenerConversacion(1);
$repoNombres->crearConversacion('573001112233', 'Ana', '2026-12-04 21:00:00');
$repoNombres->listarConversaciones('pendiente', 10);
$repoNombres->tomarConversacion(1, '7', 'Laura', '2026-12-04 21:00:00');
$repoNombres->cerrarConversacion(1, 'asesor', '2026-12-04 21:00:00');
$repoNombres->agregarMensaje(1, ['direccion' => 'entrante', 'autor' => 'cliente', 'texto' => 'Hola', 'tipo' => 'text', 'wamid' => null, 'fecha' => '2026-12-04 21:00:00']);
$repoNombres->listarMensajes(1, 0, 10);
$repoNombres->obtenerMensajePorWamid('wamid.X');
$sqlNombres = implode("\n", array_column($GLOBALS['crm_sql_log'], 'sql'));
esperar(
    strpos($sqlNombres, '[dbo].[crm_conv_personalizada]') !== false
    && strpos($sqlNombres, '[dbo].[crm_msj_personalizada]') !== false
    && strpos($sqlNombres, 'wa_conversaciones') === false
    && strpos($sqlNombres, 'wa_mensajes') === false,
    "PDO: los nombres personalizados del .env aparecen entre corchetes en las consultas",
    $sqlNombres
);

prepararEntorno([
    'CRM_TABLA_CONVERSACIONES' => "wa]; DROP TABLE [dbo].[wa_mensajes]; --",
]);
$GLOBALS['crm_sql_log'] = [];
$lanzoInvalido = false;
$mensajeInvalido = '';
try {
    (new RepositorioCrmPdo(new CrmFakePdo()))->obtenerConversacion(1);
} catch (RuntimeException $e) {
    $lanzoInvalido = true;
    $mensajeInvalido = $e->getMessage();
}
esperar(
    $lanzoInvalido
    && strpos($mensajeInvalido, 'CRM_TABLA_CONVERSACIONES') !== false
    && $GLOBALS['crm_sql_log'] === [],
    "PDO: un nombre de tabla inválido (inyección) se rechaza, se registra y no llega al SQL",
    $mensajeInvalido
);
prepararEntorno(['CRM_HABILITADO' => '1', 'CRM_BD_TIPO' => 'archivo']);

$esquema = (string) file_get_contents(__DIR__ . '/crm/esquema.sql');
esperar(
    strpos($esquema, 'wa_conversaciones') !== false && strpos($esquema, 'wa_mensajes') !== false
    && strpos($esquema, 'UX_wa_conv_abierta_por_cliente') !== false && strpos($esquema, 'UX_wa_msj_wamid') !== false
    && strpos($esquema, "'pendiente', 'en_atencion', 'cerrada'") !== false,
    "esquema.sql define las dos tablas, sus índices y los 3 estados"
);

// --- 14. Repositorio en archivo (demo) ---------------------------------------
$archivoDemo = $dirPruebas . '/crm_demo_prueba.json';
@unlink($archivoDemo);
$ra = new RepositorioCrmArchivo($archivoDemo);
$idArch = $ra->crearConversacion('573001112233', 'Ana', '2026-12-04 21:00:00');
$ra->agregarMensaje($idArch, ['direccion' => 'entrante', 'autor' => 'cliente', 'texto' => 'Hola', 'wamid' => 'wamid.F1', 'fecha' => '2026-12-04 21:00:05']);
$rb = new RepositorioCrmArchivo($archivoDemo);
esperar(
    $rb->obtenerConversacionAbierta('573001112233')['id'] === $idArch && count($rb->listarMensajes($idArch, 0, 10)) === 1
    && $rb->tomarConversacion($idArch, '7', 'Laura', '2026-12-04 21:01:00') === ['ok' => true]
    && $rb->obtenerConversacion($idArch)['asesor_id'] === '7',
    "el repositorio en archivo conserva los datos entre instancias (demo sin SQL Server)"
);
@unlink($archivoDemo);

// --- 15. Archivos del panel de ejemplo --------------------------------------
$panel = (string) file_get_contents(__DIR__ . '/crm/panel-ejemplo.php');
$panelJs = (string) file_get_contents(__DIR__ . '/crm/panel-ejemplo.js');
esperar(
    strpos($panelJs, 'CRM_API_TOKEN') === false && strpos($panelJs, 'Authorization') === false && strpos($panelJs, 'setInterval(cargarMensajes, 3000)') !== false
    && strpos($panel, "\$cuerpo['asesor_id'] = \$asesor['id']") !== false && strpos($panelJs, 'innerHTML') === false
    && strpos($panelJs, 'data-msg-id') !== false && strpos($panelJs, 'idempotencia') !== false
    && strpos($panelJs, '__crmPanelIniciado') !== false && strpos($panelJs, 'enviando') !== false && strpos($panelJs, 'cerrando') !== false,
    "el panel de ejemplo no expone el token en JS, hace polling cada 3 s, toma el asesor de la sesión, no usa innerHTML y evita duplicar burbujas o envíos"
);


// --- 16. Ventana 24 h, caso Andrés y envío idempotente ----------------------
esperar(crmFechaIso('2026-12-07 18:41:00.0000000') === '2026-12-07T18:41:00Z', "crmFechaIso parsea datetime2 de sqlsrv con 7 decimales");
esperar(
    crmFechaIso(new DateTime('2026-12-07 18:41:00', new DateTimeZone('UTC'))) === '2026-12-07T18:41:00Z',
    "crmFechaIso acepta un DateTime de PDO/sqlsrv"
);
esperar(crmVentanaAbierta(['ultimo_entrante_fecha' => null]) === true, "sin ultimo_entrante_fecha la ventana no se bloquea");
esperar(crmVentanaAbierta(['ultimo_entrante_fecha' => '']) === true, "ultimo_entrante_fecha vacío no bloquea la ventana");
$GLOBALS['tiempo_actual_prueba'] = strtotime('2026-12-07 20:00:00 UTC');
esperar(crmVentanaAbierta(['ultimo_entrante_fecha' => '2026-12-07 18:41:00.0000000']) === true, "datetime2 reciente: ventana abierta");
$GLOBALS['tiempo_actual_prueba'] = strtotime('2026-12-09 20:00:00 UTC');
esperar(crmVentanaAbierta(['ultimo_entrante_fecha' => '2026-12-07 18:41:00.0000000']) === false, "datetime2 de hace más de 24 h: ventana cerrada");
unset($GLOBALS['tiempo_actual_prueba']);

// Caso Andrés: el CRM falló al elegir 3 (bd.php viejo), el modo humano quedó
// en la sesión local y no había fila; al volver el CRM, el siguiente mensaje se guarda.
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$andres = '573001119999';
crmSimular(payloadMeta('hola', 'wamid.AND1', 'text', null, $andres, 'Andrés Betancourth'));
$repo->fallar = true;
crmSimular(payloadMeta('3', 'wamid.AND2', 'text', null, $andres, 'Andrés Betancourth'));
$repo->fallar = false;
esperar(
    conversacionEnModoHumano($andres) && $repo->listarConversaciones('abiertas', 10) === [],
    "caso Andrés: modo humano local sin fila en el CRM después de un fallo al abrir"
);
$hib = crmSimular(payloadMeta('Hib', 'wamid.AND3', 'text', null, $andres, 'Andrés Betancourth'));
$convAndres = $repo->obtenerConversacionAbierta($andres);
$textosAndres = $convAndres !== null ? crmTextos($repo, (int) $convAndres['id']) : [];
esperar(
    $convAndres !== null && in_array('cliente:Hib', $textosAndres, true) && $convAndres['ultimo_entrante_fecha'] !== null,
    "caso Andrés: al volver el CRM se crea la conversación y se guarda el mensaje nuevo",
    ['silenciados' => $hib['silenciados'] ?? null, 'textos' => $textosAndres, 'conv' => $convAndres]
);
$listaAndres = crmApi('conversaciones', 'GET', ['estado' => 'abiertas']);
esperar(
    ($listaAndres['body']['conversaciones'][0]['ventana_24h_abierta'] ?? null) === true,
    "caso Andrés: con el entrante guardado, la ventana de 24 h queda abierta",
    $listaAndres
);

// Conversación en atención vacía (sin ultimo_entrante_fecha) y sesión ya no en modo humano.
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$andres2 = '573001118888';
$idVacia = $repo->crearConversacion($andres2, 'Andrés', crmAhoraUtc());
$repo->tomarConversacion($idVacia, 'demo', 'Asesor demo', crmAhoraUtc());
$salidaVacia = crmApiConversacionSalida($repo->obtenerConversacion($idVacia));
esperar($salidaVacia['ventana_24h_abierta'] === true, "conversación vacía: el panel no marca la ventana como cerrada", $salidaVacia);
crmSimular(payloadMeta('Hib', 'wamid.AND4', 'text', null, $andres2, 'Andrés'));
esperar(conversacionEnModoHumano($andres2), "si hay conversación CRM abierta se reactiva el modo humano");
esperar(in_array('cliente:Hib', crmTextos($repo, $idVacia), true), "el mensaje entra en la conversación ya abierta, no se crea otra");

// Id cacheado apunta a una fila cerrada: se crea una nueva y se guarda el mensaje.
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
$anaCache = '573001117777';
$idViejo = $repo->crearConversacion($anaCache, 'Ana', crmAhoraUtc());
$repo->cerrarConversacion($idViejo, 'asesor', crmAhoraUtc());
$ahoraCache = date('Y-m-d H:i:s', tiempoActual());
mutarConversacion($anaCache, function (array $d) use ($idViejo, $ahoraCache) {
    $d['modo'] = 'humano';
    $d['desde'] = $ahoraCache;
    $d['ultima_actividad'] = $ahoraCache;
    $d['nombre'] = 'Ana';
    $d['crm_conversacion_id'] = $idViejo;
    return $d;
});
crmSimular(payloadMeta('sigo aquí', 'wamid.STALE1', 'text', null, $anaCache, 'Ana'));
$abiertaNueva = $repo->obtenerConversacionAbierta($anaCache);
esperar(
    $abiertaNueva !== null && (int) $abiertaNueva['id'] !== $idViejo
    && in_array('cliente:sigo aquí', crmTextos($repo, (int) $abiertaNueva['id']), true),
    "el crm_conversacion_id de una fila cerrada no se reutiliza; se crea otra y se guarda el mensaje",
    $abiertaNueva
);

// El volcado del historial puede fallar: igual se devuelve el id y el entrante se guarda.
class RepoHistorialFragil extends RepositorioCrmMemoria
{
    public $fallosAgregarRestantes = 0;
    public function agregarMensaje(int $conversacionId, array $mensaje): int
    {
        if ($this->fallosAgregarRestantes > 0) {
            $this->fallosAgregarRestantes--;
            throw new RuntimeException('fallo al volcar historial');
        }
        return parent::agregarMensaje($conversacionId, $mensaje);
    }
}
prepararEntorno(crmEnv());
$repoFragil = new RepoHistorialFragil();
crmRepositorio($repoFragil);
$fragilTel = '573001116555';
crmSimular(payloadMeta('hola', 'wamid.FRAG1', 'text', null, $fragilTel, 'Ana'));
$repoFragil->fallosAgregarRestantes = 20;
$idFragil = crmAbrirConversacionPendiente($fragilTel, 'Ana');
esperar($idFragil !== null && $idFragil > 0, "si falla el volcado del historial, igual se obtiene el id de la conversación", $idFragil);
$repoFragil->fallosAgregarRestantes = 0;
$idMsgFragil = crmGuardarEntranteHumano($fragilTel, 'Ana', 'después del fallo', 'text', 'wamid.FRAG2');
esperar(
    $idMsgFragil !== null && in_array('cliente:después del fallo', crmTextos($repoFragil, (int) $idFragil), true),
    "tras un volcado a medias, el mensaje nuevo del cliente sí se guarda"
);

// Envío idempotente: el mismo nonce no vuelve a llamar a WhatsApp ni duplica la fila.
prepararEntorno(crmEnv());
$repo = crmNuevoRepo();
crmSimular(payloadMeta('3', 'wamid.IDEM1', 'text', null, '573001116666', 'Ana'));
$idIdem = (int) $repo->obtenerConversacionAbierta('573001116666')['id'];
crmApi('tomar', 'POST', [], ['conversacion_id' => $idIdem, 'asesor_id' => '7', 'asesor_nombre' => 'Laura']);
crmCapturarEnvios();
$cuerpoIdem = [
    'conversacion_id' => $idIdem,
    'asesor_id'       => '7',
    'texto'           => 'hola',
    'idempotencia'    => 'abc12345-aaaa-bbbb-cccc-ddddeeeeffff',
];
$rIdem1 = crmApi('enviar', 'POST', [], $cuerpoIdem);
$rIdem2 = crmApi('enviar', 'POST', [], $cuerpoIdem);
$holas = array_values(array_filter($repo->listarMensajes($idIdem, 0, 50), function ($m) {
    return $m['texto'] === 'hola' && $m['autor'] === 'asesor';
}));
esperar(
    $rIdem1['http'] === 200 && $rIdem2['http'] === 200 && count($GLOBALS['crm_envios_prueba']) === 1 && count($holas) === 1,
    "el mismo idempotencia no reenvía a WhatsApp ni inserta una segunda fila",
    ['r1' => $rIdem1, 'r2' => $rIdem2, 'envios' => count($GLOBALS['crm_envios_prueba']), 'filas' => count($holas)]
);

$msgsPoll = crmApi('mensajes', 'GET', ['conversacion_id' => $idIdem, 'desde_id' => 1]);
esperar(
    isset($msgsPoll['body']['estados_entrega']) && is_array($msgsPoll['body']['estados_entrega']),
    "GET mensajes incluye estados_entrega para actualizar palomitas sin repetir burbujas",
    $msgsPoll
);

// PDO: DateTime de sqlsrv se normaliza a UTC texto.
prepararEntorno();
$GLOBALS['crm_sql_log'] = [];
$fakeFecha = new CrmFakePdo();
$fakeFecha->filas = [[
    'id' => 1, 'wa_id' => '573001112233', 'nombre' => 'Ana', 'estado' => 'en_atencion',
    'asesor_id' => 'demo', 'asesor_nombre' => 'Demo',
    'creada' => new DateTime('2026-12-07 18:41:00', new DateTimeZone('UTC')),
    'actualizada' => new DateTime('2026-12-07 18:41:00', new DateTimeZone('UTC')),
    'tomada_en' => null, 'cerrada_en' => null, 'cerrada_por' => null,
    'ultimo_mensaje' => null, 'ultimo_mensaje_fecha' => null,
    'ultimo_entrante_fecha' => new DateTime('2026-12-07 18:41:00.0000000', new DateTimeZone('UTC')),
]];
$convPdoFecha = (new RepositorioCrmPdo($fakeFecha))->obtenerConversacion(1);
esperar(
    $convPdoFecha !== null && $convPdoFecha['ultimo_entrante_fecha'] === '2026-12-07 18:41:00'
    && crmFechaIso($convPdoFecha['ultimo_entrante_fecha']) === '2026-12-07T18:41:00Z',
    "PDO normaliza DateTime de sqlsrv a 'Y-m-d H:i:s' UTC",
    $convPdoFecha
);

// --- 17. Plantillas: listar (Meta) y enviar con la ventana de 24 h cerrada ----
echo "\nPlantillas (crm/api/plantillas.php y enviar_plantilla.php)\n";

/** Plantillas tal como las devuelve GET /{waba}/message_templates (dos páginas). */
function tplPaginasMeta(): array
{
    $comp = function (string $cuerpo, array $extra = []): array {
        return array_merge([['type' => 'BODY', 'text' => $cuerpo]], $extra);
    };
    $p1 = [
        ['name' => 'seguimiento', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $comp(
            'Hola {{1}}, queremos saber cómo vas con tu póliza {{2}}.',
            [['type' => 'FOOTER', 'text' => 'Fidelissa'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí']]]]
        )],
        ['name' => 'seguimiento', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $comp('Hi {{1}}, how is policy {{2}}?')],
        ['name' => 'cita_nombre', 'language' => 'es_CO', 'status' => 'APPROVED', 'category' => 'MARKETING', 'parameter_format' => 'NAMED',
            'components' => $comp('Hola {{nombre}}, tu cita es el {{fecha}}.')],
    ];
    $p2 = [
        ['name' => 'con_encabezado', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => array_merge(
            [['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Cita {{1}}']],
            $comp('Hola {{1}}, te esperamos.')
        )],
        ['name' => 'con_imagen', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => array_merge(
            [['type' => 'HEADER', 'format' => 'IMAGE']],
            $comp('Promoción de diciembre')
        )],
        ['name' => 'con_boton_url', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $comp(
            'Mira {{1}}',
            [['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver', 'url' => 'https://ejemplo.co/{{1}}']]]]
        )],
        ['name' => 'sin_variables', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $comp('Hola, ¿sigues interesado?')],
        ['name' => 'ya_no', 'language' => 'es', 'status' => 'REJECTED', 'category' => 'UTILITY', 'components' => $comp('Rechazada')],
    ];
    return [$p1, $p2];
}

/** Graph falso: registra las llamadas y pagina con cursores. $falla = respuesta de error o null. */
function tplInstalarGraphFalso(?array $falla = null): void
{
    $GLOBALS['tpl_graph_llamadas'] = [];
    $GLOBALS['whatsapp_graph_get_http'] = function (string $ruta, array $query) use ($falla) {
        $GLOBALS['tpl_graph_llamadas'][] = ['ruta' => $ruta, 'query' => $query];
        if ($falla !== null) {
            return $falla;
        }
        [$p1, $p2] = tplPaginasMeta();
        if (empty($query['after'])) {
            return ['ok' => true, 'http' => 200, 'body' => ['data' => $p1, 'paging' => ['cursors' => ['before' => 'A', 'after' => 'CURSOR1'], 'next' => 'https://graph.facebook.com/x?after=CURSOR1']]];
        }
        return ['ok' => true, 'http' => 200, 'body' => ['data' => $p2, 'paging' => ['cursors' => ['before' => 'B', 'after' => 'CURSOR2']]]];
    };
}

function tplEnv(array $extra = []): array
{
    return crmEnv(array_merge(['WA_WABA_ID' => '109876543210987'], $extra));
}

function tplNombres(array $resp): array
{
    return array_map(function ($p) {
        return $p['nombre'] . '/' . $p['idioma'];
    }, $resp['body']['plantillas'] ?? []);
}

// 17.1 Configuración
prepararEntorno(crmEnv());
crmNuevoRepo();
tplInstalarGraphFalso();
$sinWaba = crmApi('plantillas', 'GET');
esperar($sinWaba['http'] === 503 && $sinWaba['body']['error'] === 'falta_waba_id' && $GLOBALS['tpl_graph_llamadas'] === [], "plantillas sin WA_WABA_ID → 503 falta_waba_id (y no llama a Meta)", $sinWaba);
$sinWabaEnv = crmApi('enviar_plantilla', 'POST', [], ['conversacion_id' => 1, 'asesor_id' => '7', 'plantilla' => 'seguimiento', 'idioma' => 'es', 'variables' => ['A', 'B']]);
esperar($sinWabaEnv['http'] === 503 && $sinWabaEnv['body']['error'] === 'falta_waba_id', "enviar_plantilla sin WA_WABA_ID → 503 falta_waba_id", $sinWabaEnv);
prepararEntorno(tplEnv(['WA_WABA_ID' => 'abc']));
crmNuevoRepo();
esperar(crmApi('plantillas', 'GET')['body']['error'] === 'falta_waba_id', "WA_WABA_ID no numérico → 503 falta_waba_id");
prepararEntorno(tplEnv());
crmNuevoRepo();
esperar(crmApi('plantillas', 'GET', [], [], null)['http'] === 401 && crmApi('plantillas', 'POST')['http'] === 405 && crmApi('enviar_plantilla', 'GET')['http'] === 405, "plantillas exige token (401) y el método correcto (405)");

// 17.2 Listado: paginación, filtros y campos
prepararEntorno(tplEnv());
crmNuevoRepo();
tplInstalarGraphFalso();
$lista = crmApi('plantillas', 'GET');
$llam = $GLOBALS['tpl_graph_llamadas'];
esperar(
    $lista['http'] === 200 && count($llam) === 2 && $llam[0]['ruta'] === '109876543210987/message_templates'
    && $llam[0]['query']['status'] === 'APPROVED' && ($llam[1]['query']['after'] ?? '') === 'CURSOR1',
    "plantillas pide status=APPROVED al /{WABA}/message_templates y sigue la paginación (cursor after)",
    $llam
);
esperar(
    $lista['body']['total'] === 7 && $lista['body']['desde_cache'] === false && !in_array('ya_no/es', tplNombres($lista), true),
    "plantillas devuelve las 7 aprobadas de las dos páginas (la rechazada no)",
    tplNombres($lista)
);
$porNombre = [];
foreach ($lista['body']['plantillas'] as $p) {
    $porNombre[$p['nombre'] . '/' . $p['idioma']] = $p;
}
$sg = $porNombre['seguimiento/es'];
esperar(
    $sg['categoria'] === 'UTILITY' && $sg['variables_cuerpo'] === 2 && $sg['variables_encabezado'] === 0 && $sg['tipo_encabezado'] === 'NONE'
    && $sg['botones_url_variable'] === false && $sg['enviable'] === true
    && $sg['texto_muestra'] === 'Hola {{1}}, queremos saber cómo vas con tu póliza {{2}}.' && $sg['formato_parametros'] === 'POSITIONAL',
    "cada plantilla trae nombre, idioma, categoria, variables_cuerpo, texto_muestra (BODY)",
    $sg
);
$cn = $porNombre['cita_nombre/es_CO'];
esperar($cn['variables_cuerpo'] === 2 && $cn['nombres_variables_cuerpo'] === ['nombre', 'fecha'] && $cn['formato_parametros'] === 'NAMED', "cuenta también las variables con nombre ({{nombre}})", $cn);
$ce = $porNombre['con_encabezado/es'];
esperar($ce['variables_encabezado'] === 1 && $ce['tipo_encabezado'] === 'TEXT' && $ce['variables_cuerpo'] === 1, "variables del encabezado de texto", $ce);
esperar($porNombre['con_imagen/es']['tipo_encabezado'] === 'IMAGE' && $porNombre['con_imagen/es']['enviable'] === false, "encabezado de imagen: tipo IMAGE y no enviable");
esperar(
    $porNombre['con_boton_url/es']['botones_url_variable'] === true && $porNombre['con_boton_url/es']['enviable'] === false
    && $porNombre['sin_variables/es']['variables_cuerpo'] === 0,
    "botón de URL con variable se marca (y no es enviable); sin variables = 0"
);
$GLOBALS['tpl_graph_llamadas'] = [];
$fi = crmApi('plantillas', 'GET', ['idioma' => 'es']);
$fc = crmApi('plantillas', 'GET', ['categoria' => 'marketing']);
$fic = crmApi('plantillas', 'GET', ['idioma' => 'es_co', 'categoria' => 'MARKETING']);
esperar(
    $fi['body']['total'] === 5 && $fc['body']['total'] === 2 && tplNombres($fic) === ['cita_nombre/es_CO'] && $fi['body']['desde_cache'] === true
    && $GLOBALS['tpl_graph_llamadas'] === [],
    "filtros idioma y categoria (sin distinguir mayúsculas), servidos desde la caché sin llamar a Meta",
    [$fi['body']['total'], $fc['body']['total'], tplNombres($fic)]
);
esperar(crmApi('plantillas', 'GET', ['categoria' => 'X'])['body']['error'] === 'categoria_invalida', "categoria desconocida → 400 categoria_invalida");

// 17.3 Caché de ~10 min y ?refrescar=1
esperar(is_file(rutaCarpetaDatosCrm() . '/plantillas_cache.json'), "la lista queda cacheada en data/plantillas_cache.json");
$GLOBALS['tpl_graph_llamadas'] = [];
$GLOBALS['tiempo_actual_prueba'] = time() + 9 * 60;
crmApi('plantillas', 'GET');
$sinLlamada = $GLOBALS['tpl_graph_llamadas'] === [];
$GLOBALS['tiempo_actual_prueba'] = time() + 11 * 60;
crmApi('plantillas', 'GET');
$conLlamada = count($GLOBALS['tpl_graph_llamadas']) === 2;
unset($GLOBALS['tiempo_actual_prueba']);
esperar($sinLlamada && $conLlamada, "la caché dura ~10 min: a los 9 min no llama a Meta, a los 11 sí");
$GLOBALS['tpl_graph_llamadas'] = [];
$ref = crmApi('plantillas', 'GET', ['refrescar' => '1']);
esperar(count($GLOBALS['tpl_graph_llamadas']) === 2 && $ref['body']['desde_cache'] === false, "?refrescar=1 fuerza la consulta a Meta");

// 17.4 Error de Meta
prepararEntorno(tplEnv());
crmNuevoRepo();
tplInstalarGraphFalso(['ok' => false, 'http' => 403, 'body' => ['error' => ['code' => 200, 'message' => '(#200) Requires whatsapp_business_management permission']]]);
$mErr = crmApi('plantillas', 'GET');
esperar(
    $mErr['http'] === 502 && $mErr['body']['error'] === 'meta_error' && $mErr['body']['codigo_meta'] === 200 && $mErr['body']['http'] === 403
    && strpos((string) $mErr['body']['mensaje_meta'], 'whatsapp_business_management') !== false
    && !is_file(rutaCarpetaDatosCrm() . '/plantillas_cache.json'),
    "si Meta rechaza → 502 meta_error con codigo_meta (y no se cachea el error)",
    $mErr
);
$enviarErr = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001115555', 'asesor_id' => '7', 'plantilla' => 'seguimiento', 'idioma' => 'es', 'variables' => ['A', 'B']]);
esperar($enviarErr['http'] === 502 && $enviarErr['body']['error'] === 'meta_error', "enviar_plantilla con Meta caído al validar → 502 meta_error", $enviarErr);
esperar(strpos(json_encode($mErr), 'token-de-prueba-no-real') === false, "el error no revela el token de WhatsApp");

// 17.5 Enviar: conversación cerrada → conversación NUEVA, modo humano y la respuesta le llega al asesor
prepararEntorno(tplEnv());
$repo = crmNuevoRepo();
tplInstalarGraphFalso();
$cli = '573001116666';
$GLOBALS['tiempo_actual_prueba'] = 1760000000;
crmSimular(payloadMeta('hola', 'wamid.T_1', 'text', null, $cli, 'Marta'));
crmSimular(payloadMeta('3', 'wamid.T_2', 'text', null, $cli, 'Marta'));
$idVieja = (int) $repo->obtenerConversacionAbierta($cli)['id'];
crmApi('tomar', 'POST', [], ['conversacion_id' => $idVieja, 'asesor_id' => '7', 'asesor_nombre' => 'Laura']);
crmApi('cerrar', 'POST', [], ['conversacion_id' => $idVieja, 'asesor_id' => '7']);
// pasan más de 24 h: ya no se puede escribir con texto libre
$GLOBALS['tiempo_actual_prueba'] = 1760000000 + 30 * 3600;
crmCapturarEnvios();
$txt = crmApi('enviar', 'POST', [], ['conversacion_id' => $idVieja, 'asesor_id' => '7', 'texto' => 'hola']);
esperar($txt['http'] === 409, "(punto de partida) la conversación está cerrada y fuera de ventana");
$pl = crmApi('enviar_plantilla', 'POST', [], [
    'conversacion_id' => $idVieja, 'asesor_id' => '7', 'asesor_nombre' => 'Laura', 'plantilla' => 'seguimiento', 'idioma' => 'es',
    'variables' => ['Marta', 'P-123'], 'idempotencia' => 'idem-plantilla-0001',
]);
$env0 = $GLOBALS['crm_envios_prueba'][0] ?? ['payload' => [], 'phone_id' => ''];
$idNueva = (int) ($pl['body']['conversacion_id'] ?? 0);
esperar(
    $pl['http'] === 200 && $pl['body']['ok'] === true && $pl['body']['conversacion_nueva'] === true && $idNueva > 0 && $idNueva !== $idVieja
    && is_int($pl['body']['mensaje_id']) && strpos((string) $pl['body']['wamid'], 'wamid.crm.') === 0,
    "plantilla sobre una conversación cerrada y fuera de 24 h → 200 con conversación NUEVA (conversacion_nueva=true)",
    $pl
);
esperar(
    count($GLOBALS['crm_envios_prueba']) === 1 && ($env0['payload']['type'] ?? '') === 'template' && ($env0['payload']['to'] ?? '') === $cli
    && ($env0['payload']['template']['name'] ?? '') === 'seguimiento' && ($env0['payload']['template']['language']['code'] ?? '') === 'es'
    && ($env0['payload']['template']['components'] ?? []) === [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Marta'], ['type' => 'text', 'text' => 'P-123']]]]
    && $env0['phone_id'] === '100000000000001',
    "el envío a Graph lleva type=template, nombre, idioma y las variables del cuerpo en orden",
    $env0
);
$viejaDespues = $repo->obtenerConversacion($idVieja);
$nuevaConv = $repo->obtenerConversacion($idNueva);
esperar($viejaDespues['estado'] === 'cerrada' && $viejaDespues['cerrada_por'] === 'asesor', "la conversación cerrada NO se reabre");
esperar(
    $nuevaConv['estado'] === 'en_atencion' && $nuevaConv['asesor_id'] === '7' && $nuevaConv['asesor_nombre'] === 'Laura' && $nuevaConv['wa_id'] === $cli && $nuevaConv['nombre'] === 'Marta',
    "la conversación nueva queda en_atencion, asignada al asesor, con el nombre del cliente",
    $nuevaConv
);
$msgT = $repo->obtenerMensajePorWamid((string) $pl['body']['wamid']);
esperar(
    $msgT !== null && $msgT['direccion'] === 'saliente' && $msgT['autor'] === 'asesor' && $msgT['tipo'] === 'template'
    && $msgT['estado_entrega'] === 'enviado' && $msgT['asesor_id'] === '7' && (int) $msgT['conversacion_id'] === $idNueva
    && $msgT['texto'] === 'Hola Marta, queremos saber cómo vas con tu póliza P-123.',
    "el historial guarda saliente/asesor/template/enviado con el cuerpo ya con las variables reemplazadas",
    $msgT
);
$sesT = almacenConversaciones()->obtener($cli);
esperar(($sesT['modo'] ?? '') === 'humano' && (int) ($sesT['crm_conversacion_id'] ?? 0) === $idNueva && conversacionEnModoHumano($cli), "se activa el modo humano y la sesión apunta a la conversación nueva", $sesT);
$envs = count($GLOBALS['crm_envios_prueba']);
$rep = crmApi('enviar_plantilla', 'POST', [], [
    'conversacion_id' => $idVieja, 'asesor_id' => '7', 'plantilla' => 'seguimiento', 'idioma' => 'es', 'variables' => ['Marta', 'P-123'], 'idempotencia' => 'idem-plantilla-0001',
]);
esperar($rep['http'] === 200 && $rep['body'] === $pl['body'] && count($GLOBALS['crm_envios_prueba']) === $envs && count($repo->listarConversaciones('abiertas', 10)) === 1, "la misma idempotencia devuelve el resultado anterior sin reenviar ni duplicar conversación", $rep);

// La respuesta del cliente (horas después, ya con el reloj > 2 h) cae en la conversación nueva y Snoopy calla
$GLOBALS['tiempo_actual_prueba'] = 1760000000 + 30 * 3600 + 5 * 3600;
$resp = crmSimular(payloadMeta('Sí, todo bien, gracias', 'wamid.T_R1', 'text', null, $cli, 'Marta'));
$textosNueva = crmTextos($repo, $idNueva);
esperar(
    $resp['textos'] === [] && $resp['silenciados'] === 1 && end($textosNueva) === 'cliente:Sí, todo bien, gracias'
    && $repo->obtenerConversacion($idNueva)['estado'] === 'en_atencion' && $repo->obtenerConversacion($idNueva)['ultimo_entrante_fecha'] !== null,
    "la respuesta del cliente 5 h después queda en la conversación NUEVA y Snoopy no contesta (el plazo de modo humano se amplía tras la plantilla)",
    ['resp' => $resp, 'textos' => $textosNueva]
);
$sesR = almacenConversaciones()->obtener($cli);
esperar(!isset($sesR['retorno_horas']) && count($repo->listarConversaciones('abiertas', 10)) === 1, "al contestar el cliente vuelve el plazo normal y sigue habiendo una sola conversación abierta", $sesR);
// Con el cliente de nuevo dentro de la ventana, el texto libre del asesor ya funciona
crmCapturarEnvios();
$libre = crmApi('enviar', 'POST', [], ['conversacion_id' => $idNueva, 'asesor_id' => '7', 'texto' => 'Perfecto, Marta']);
esperar($libre['http'] === 200, "tras la respuesta del cliente se vuelve a poder enviar texto libre", $libre);
// El plazo largo no es infinito: sin respuesta pasadas ~24 h el modo humano vence como siempre
prepararEntorno(tplEnv());
$repo = crmNuevoRepo();
tplInstalarGraphFalso();
$GLOBALS['tiempo_actual_prueba'] = 1760000000;
crmCapturarEnvios();
$pn = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001117777', 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
$GLOBALS['tiempo_actual_prueba'] = 1760000000 + 23 * 3600;
$sigue = conversacionEnModoHumano('573001117777');
$GLOBALS['tiempo_actual_prueba'] = 1760000000 + 25 * 3600;
$vence = !conversacionEnModoHumano('573001117777');
esperar($pn['http'] === 200 && $sigue && $vence, "sin respuesta del cliente, el modo humano tras una plantilla dura WA_PLANTILLA_HORAS_RETORNO (24 h) y luego vence");
unset($GLOBALS['tiempo_actual_prueba']);

// 17.6 Reglas de estado con wa_id
prepararEntorno(tplEnv());
$repo = crmNuevoRepo();
tplInstalarGraphFalso();
$w = '573001118000';
crmCapturarEnvios();
$a = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => $w, 'asesor_id' => '7', 'asesor_nombre' => 'Laura', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar(
    $a['http'] === 200 && $a['body']['conversacion_nueva'] === true && $repo->obtenerConversacion($a['body']['conversacion_id'])['estado'] === 'en_atencion'
    && $repo->obtenerMensajePorWamid($a['body']['wamid'])['texto'] === 'Hola, ¿sigues interesado?'
    && !isset($GLOBALS['crm_envios_prueba'][0]['payload']['template']['components']),
    "solo wa_id y sin conversación abierta → crea una nueva en_atencion (plantilla sin variables, sin components)",
    $a
);
$b = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => $w, 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar($b['http'] === 200 && $b['body']['conversacion_nueva'] === false && $b['body']['conversacion_id'] === $a['body']['conversacion_id'] && count($repo->listarConversaciones('abiertas', 10)) === 1, "wa_id con conversación del mismo asesor en_atencion → la reutiliza (conversacion_nueva=false)", $b);
$n0 = count($GLOBALS['crm_envios_prueba']);
$c = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => $w, 'asesor_id' => '9', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
$c2 = crmApi('enviar_plantilla', 'POST', [], ['conversacion_id' => $a['body']['conversacion_id'], 'asesor_id' => '9', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar($c['http'] === 403 && $c['body']['error'] === 'otro_asesor' && $c2['http'] === 403 && count($GLOBALS['crm_envios_prueba']) === $n0, "en_atencion con otro asesor → 403 otro_asesor y no se envía nada", [$c, $c2]);
// Pendiente: la toma el asesor automáticamente
$pend = '573001118111';
crmSimular(payloadMeta('3', 'wamid.T_P1', 'text', null, $pend, 'Pedro'));
$idPend = (int) $repo->obtenerConversacionAbierta($pend)['id'];
crmCapturarEnvios();
$d = crmApi('enviar_plantilla', 'POST', [], ['conversacion_id' => $idPend, 'asesor_id' => '9', 'asesor_nombre' => 'Sara', 'plantilla' => 'seguimiento', 'idioma' => 'es', 'variables' => ['Pedro', 'X1']]);
$convPend = $repo->obtenerConversacion($idPend);
esperar($d['http'] === 200 && $d['body']['conversacion_nueva'] === false && $d['body']['conversacion_id'] === $idPend && $convPend['estado'] === 'en_atencion' && $convPend['asesor_id'] === '9' && $convPend['asesor_nombre'] === 'Sara', "conversación pendiente → la toma automáticamente el asesor que envía la plantilla", $d);
// No aplica el bloqueo de 24 h aunque el último mensaje del cliente sea viejísimo
$GLOBALS['tiempo_actual_prueba'] = tiempoActual() + 10 * 24 * 3600;
crmCapturarEnvios();
$e = crmApi('enviar_plantilla', 'POST', [], ['conversacion_id' => $idPend, 'asesor_id' => '9', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar($e['http'] === 200 && crmApi('enviar', 'POST', [], ['conversacion_id' => $idPend, 'asesor_id' => '9', 'texto' => 'x'])['http'] === 409, "la plantilla NO aplica el bloqueo de 24 h (el texto libre sí lo aplica)", $e);
unset($GLOBALS['tiempo_actual_prueba']);
// Cerrada y, mientras tanto, el cliente abrió otra → se usa esa, no se crea una tercera
$repo2 = crmNuevoRepo();
tplInstalarGraphFalso();
$idc1 = $repo2->crearConversacion('573001118222', 'Ana', crmAhoraUtc());
$repo2->cerrarConversacion($idc1, 'cliente', crmAhoraUtc());
$idc2 = $repo2->crearConversacion('573001118222', 'Ana', crmAhoraUtc());
crmCapturarEnvios();
$f = crmApi('enviar_plantilla', 'POST', [], ['conversacion_id' => $idc1, 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar($f['http'] === 200 && $f['body']['conversacion_id'] === $idc2 && $f['body']['conversacion_nueva'] === false && count($repo2->listarConversaciones('abiertas', 10)) === 1, "cerrada pero el cliente ya tiene otra abierta → usa esa (nunca dos abiertas)", $f);

// 17.7 Validaciones: datos_invalidos, no_existe, plantilla_invalida
prepararEntorno(tplEnv());
$repo = crmNuevoRepo();
tplInstalarGraphFalso();
crmCapturarEnvios();
$base = ['wa_id' => '573001119000', 'asesor_id' => '7', 'plantilla' => 'seguimiento', 'idioma' => 'es', 'variables' => ['A', 'B']];
$malos = [
    'sin conversacion_id ni wa_id' => array_diff_key($base, ['wa_id' => 1]),
    'sin asesor_id' => array_diff_key($base, ['asesor_id' => 1]),
    'sin plantilla' => array_diff_key($base, ['plantilla' => 1]),
    'sin idioma' => array_diff_key($base, ['idioma' => 1]),
    'wa_id con basura' => array_merge($base, ['wa_id' => 'hola']),
];
foreach ($malos as $titulo => $cuerpoMalo) {
    $r = crmApi('enviar_plantilla', 'POST', [], $cuerpoMalo);
    esperar($r['http'] === 400 && $r['body']['error'] === 'datos_invalidos', "datos inválidos ($titulo) → 400 datos_invalidos", $r);
}
$r = crmApi('enviar_plantilla', 'POST', [], array_merge($base, ['wa_id' => '', 'conversacion_id' => 9999]));
esperar($r['http'] === 404 && $r['body']['error'] === 'no_existe', "conversacion_id inexistente → 404 no_existe", $r);
$idX = $repo->crearConversacion('573001119001', 'Z', crmAhoraUtc());
$r = crmApi('enviar_plantilla', 'POST', [], array_merge($base, ['wa_id' => '573001119999', 'conversacion_id' => $idX]));
esperar($r['http'] === 400 && $r['body']['error'] === 'datos_invalidos', "wa_id que no corresponde a la conversación → 400 datos_invalidos", $r);
$casos = [
    'plantilla inexistente' => [array_merge($base, ['plantilla' => 'no_existe']), 'No existe una plantilla'],
    'idioma que no existe' => [array_merge($base, ['idioma' => 'pt_BR']), 'no en el idioma'],
    'faltan variables' => [array_merge($base, ['variables' => ['A']]), 'espera 2'],
    'sobran variables' => [array_merge($base, ['variables' => ['A', 'B', 'C']]), 'espera 2'],
    'variable vacía' => [array_merge($base, ['variables' => ['A', '  ']]), 'vacía'],
    'variable no escalar' => [array_merge($base, ['variables' => ['A', ['x']]]), 'texto o número'],
    'variables no es lista' => [array_merge($base, ['variables' => 'A']), 'lista'],
    'faltan variables de encabezado' => [array_merge($base, ['plantilla' => 'con_encabezado', 'variables' => ['A']]), 'variables_encabezado'],
    'encabezado de imagen' => [array_merge($base, ['plantilla' => 'con_imagen', 'variables' => []]), 'encabezado IMAGE'],
    'botón con URL variable' => [array_merge($base, ['plantilla' => 'con_boton_url', 'variables' => ['A']]), 'botón de URL con variable'],
];
foreach ($casos as $titulo => [$cuerpoMalo, $fragmento]) {
    $r = crmApi('enviar_plantilla', 'POST', [], $cuerpoMalo);
    esperar(
        $r['http'] === 400 && $r['body']['error'] === 'plantilla_invalida' && strpos((string) ($r['body']['detalle'] ?? ''), $fragmento) !== false,
        "plantilla_invalida ($titulo) → 400 con detalle",
        $r
    );
}
$r = crmApi('enviar_plantilla', 'POST', [], array_merge($base, ['variables' => ['A']]));
esperar($r['body']['variables_cuerpo_esperadas'] === 2 && $r['body']['variables_cuerpo_recibidas'] === 1, "el 400 plantilla_invalida indica variables esperadas y recibidas", $r);
$r = crmApi('enviar_plantilla', 'POST', [], array_merge($base, ['idioma' => 'pt_BR']));
esperar($r['body']['idiomas_disponibles'] === ['es', 'en_US'], "plantilla_invalida por idioma lista los idiomas disponibles", $r);
esperar(count($repo->listarConversaciones(null, 50)) === 1, "ninguna validación fallida crea conversaciones (solo existe la del caso de wa_id distinto)");
esperar($GLOBALS['crm_envios_prueba'] === [], "ninguna validación fallida llega a WhatsApp");

// 17.8 Rechazo de WhatsApp: 502 y sin efectos secundarios
prepararEntorno(tplEnv());
$repo = crmNuevoRepo();
tplInstalarGraphFalso();
crmCapturarEnvios(['ok' => false, 'http' => 400, 'body' => ['error' => ['code' => 132001, 'message' => 'Template name does not exist in the translation', 'error_data' => ['details' => 'x']]]]);
$rz = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119500', 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar(
    $rz['http'] === 502 && $rz['body']['error'] === 'whatsapp_rechazo' && $rz['body']['codigo_meta'] === 132001 && $rz['body']['http'] === 400
    && $repo->listarConversaciones(null, 50) === [] && almacenConversaciones()->obtener('573001119500') === null,
    "Meta rechaza la plantilla → 502 whatsapp_rechazo con codigo_meta; no se crea conversación ni modo humano",
    $rz
);
// Con idempotencia: el fallo no se memoriza (se puede reintentar)
crmCapturarEnvios(['ok' => false, 'http' => 500, 'body' => ['error' => ['code' => 1, 'message' => 'x']]]);
crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119500', 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'es', 'idempotencia' => 'idem-reintento-01']);
crmCapturarEnvios();
$reint = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119500', 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'es', 'idempotencia' => 'idem-reintento-01']);
esperar($reint['http'] === 200 && count($GLOBALS['crm_envios_prueba']) === 1, "un envío fallido no se memoriza en la idempotencia: el reintento sí envía", $reint);
// Pendiente + rechazo: queda tomada por el asesor (como si pulsara Tomar), sin mensaje guardado
$pend2 = '573001119600';
crmSimular(payloadMeta('3', 'wamid.T_P2', 'text', null, $pend2, 'Paula'));
$idP2 = (int) $repo->obtenerConversacionAbierta($pend2)['id'];
$antesP2 = count($repo->listarMensajes($idP2, 0, 500));
crmCapturarEnvios(['ok' => false, 'http' => 400, 'body' => ['error' => ['code' => 131049, 'message' => 'Not delivered to maintain healthy ecosystem engagement']]]);
$rz2 = crmApi('enviar_plantilla', 'POST', [], ['conversacion_id' => $idP2, 'asesor_id' => '9', 'plantilla' => 'sin_variables', 'idioma' => 'es']);
esperar($rz2['http'] === 502 && $rz2['body']['codigo_meta'] === 131049 && count($repo->listarMensajes($idP2, 0, 500)) === $antesP2, "rechazo sobre una pendiente → 502 y no se guarda el mensaje", $rz2);

// 17.9 Variables con nombre, encabezado y limpieza de valores
prepararEntorno(tplEnv());
$repo = crmNuevoRepo();
tplInstalarGraphFalso();
crmCapturarEnvios();
$nm = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119700', 'asesor_id' => '7', 'plantilla' => 'cita_nombre', 'idioma' => 'es_CO', 'variables' => ['fecha' => "lunes\n10 am", 'nombre' => 'Ana']]);
$pn = $GLOBALS['crm_envios_prueba'][0]['payload']['template']['components'][0]['parameters'] ?? [];
esperar(
    $nm['http'] === 200 && $pn === [['type' => 'text', 'text' => 'Ana', 'parameter_name' => 'nombre'], ['type' => 'text', 'text' => 'lunes 10 am', 'parameter_name' => 'fecha']]
    && $repo->obtenerMensajePorWamid($nm['body']['wamid'])['texto'] === 'Hola Ana, tu cita es el lunes 10 am.',
    "plantilla con parámetros con nombre: acepta objeto, envía parameter_name, quita saltos de línea y reemplaza {{nombre}} en el historial",
    [$nm, $pn]
);
$nl = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119701', 'asesor_id' => '7', 'plantilla' => 'cita_nombre', 'idioma' => 'es_CO', 'variables' => ['Ana', 'lunes']]);
$pl2 = $GLOBALS['crm_envios_prueba'][1]['payload']['template']['components'][0]['parameters'] ?? [];
esperar($nl['http'] === 200 && ($pl2[0]['parameter_name'] ?? '') === 'nombre' && ($pl2[1]['parameter_name'] ?? '') === 'fecha', "con nombre también se puede enviar una lista (se asigna en orden de aparición)", $pl2);
$nf = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119702', 'asesor_id' => '7', 'plantilla' => 'cita_nombre', 'idioma' => 'es_CO', 'variables' => ['nombre' => 'Ana']]);
esperar($nf['http'] === 400 && strpos($nf['body']['detalle'], 'fecha') !== false, "con nombre, si falta una variable el detalle dice cuál", $nf);
$he = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119703', 'asesor_id' => '7', 'plantilla' => 'con_encabezado', 'idioma' => 'es', 'variables' => ['Ana'], 'variables_encabezado' => ['Martes']]);
$comps = $GLOBALS['crm_envios_prueba'][2]['payload']['template']['components'] ?? [];
esperar(
    $he['http'] === 200 && ($comps[0]['type'] ?? '') === 'header' && ($comps[0]['parameters'][0]['text'] ?? '') === 'Martes'
    && ($comps[1]['type'] ?? '') === 'body' && ($comps[1]['parameters'][0]['text'] ?? '') === 'Ana',
    "variables_encabezado viaja en el componente header y las del cuerpo en body",
    $comps
);
$bs = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '+57 300 111 9704', 'asesor_id' => '7', 'plantilla' => 'sin_variables', 'idioma' => 'ES']);
esperar($bs['http'] === 200 && $repo->obtenerConversacionAbierta('573001119704') !== null && ($GLOBALS['crm_envios_prueba'][3]['payload']['to'] ?? '') === '573001119704', "wa_id con +, espacios e idioma en mayúsculas se normalizan", $bs);

// 17.10 También con el repositorio en archivo (CRM_BD_TIPO=archivo)
prepararEntorno(tplEnv());
$archivoPrueba = $dirPruebas . '/crm_plantillas_prueba.json';
@unlink($archivoPrueba);
$repoArch = new RepositorioCrmArchivo($archivoPrueba);
crmRepositorio($repoArch);
tplInstalarGraphFalso();
crmCapturarEnvios();
$ar = crmApi('enviar_plantilla', 'POST', [], ['wa_id' => '573001119800', 'asesor_id' => '7', 'asesor_nombre' => 'Laura', 'plantilla' => 'seguimiento', 'idioma' => 'es', 'variables' => ['Ana', 'Z9']]);
$arConv = (new RepositorioCrmArchivo($archivoPrueba))->obtenerConversacion((int) ($ar['body']['conversacion_id'] ?? 0));
esperar(
    $ar['http'] === 200 && $ar['body']['conversacion_nueva'] === true && $arConv !== null && $arConv['estado'] === 'en_atencion' && $arConv['asesor_id'] === '7'
    && (new RepositorioCrmArchivo($archivoPrueba))->obtenerMensajePorWamid((string) $ar['body']['wamid'])['tipo'] === 'template',
    "con el repositorio en archivo (persistente) el flujo completo también funciona",
    $ar
);
@unlink($archivoPrueba);

// 17.11 Archivos nuevos y documentación
$wrap = (string) file_get_contents(__DIR__ . '/crm/api/enviar_plantilla.php') . (string) file_get_contents(__DIR__ . '/crm/api/plantillas.php');
esperar(
    strpos($wrap, "crmApiAtenderPeticion('enviar_plantilla')") !== false && strpos($wrap, "crmApiAtenderPeticion('plantillas')") !== false,
    "existen crm/api/plantillas.php y crm/api/enviar_plantilla.php y despachan a crmApiManejar"
);
esperar(preg_match('/^# WA_WABA_ID=/m', $ejemploEnv) === 1 && strpos($ejemploEnv, 'whatsapp_business_management') !== false && strpos($ejemploEnv, 'WA_PLANTILLA_HORAS_RETORNO') !== false, ".env.example documenta WA_WABA_ID, el permiso whatsapp_business_management y WA_PLANTILLA_HORAS_RETORNO");
esperar(strpos((string) file_get_contents(__DIR__ . '/crm/api.php'), 'enviar_plantilla.php') !== false && strpos((string) file_get_contents(__DIR__ . '/README.md'), 'enviar_plantilla.php') !== false, "el encabezado de crm/api.php y el README documentan los endpoints de plantillas");
unset($GLOBALS['whatsapp_graph_get_http'], $GLOBALS['tpl_graph_llamadas']);


crmRepositorio(new RepositorioCrmMemoria());
unset($GLOBALS['whatsapp_enviar_http'], $GLOBALS['crm_envios_prueba']);
prepararEntorno();

echo "\nResultado: {$ok} ok, {$fallos} fallos\n";

// Limpieza del directorio temporal de pruebas (no toca data/ real).
$archivos = glob($dirPruebas . '/*') ?: [];
foreach ($archivos as $f) {
    @unlink($f);
}
@rmdir($dirPruebas);

exit($fallos === 0 ? 0 : 1);
