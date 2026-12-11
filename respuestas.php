<?php
/**
 * Menú fijo del agente Snoopy.
 * El servidor PHP contesta las opciones 1, 2, 3, los saludos y, por
 * defecto, cualquier otro texto con el menú. El texto libre solo se
 * reenvía a Snoopy si SNOOPY_REENVIAR_TEXTO_LIBRE=1.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';

/** Intenciones que el PHP responde solo. */
const INTENCION_SERVICIOS = 'servicios';
const INTENCION_PERFIL    = 'perfil';
const INTENCION_ASESOR    = 'asesor';
const INTENCION_MENU      = 'menu';
const INTENCION_LIBRE     = 'libre';

/**
 * Clasifica el mensaje del usuario.
 *
 * @param string $texto Texto extraído (o vacío).
 * @param string $tipo  Tipo de WhatsApp: text, image, audio, button, etc.
 * @return string Una de las constantes INTENCION_*.
 */
function clasificarIntencion(string $texto, string $tipo = 'text'): string
{
    $tiposConTexto = ['text', 'button', 'interactive'];
    if (!in_array($tipo, $tiposConTexto, true) && trim($texto) === '') {
        return INTENCION_MENU;
    }

    $normalizado = normalizarTexto($texto);
    if ($normalizado === '') {
        return INTENCION_MENU;
    }

    if ($normalizado === '1' || contieneTexto($normalizado, 'servicios')) {
        return INTENCION_SERVICIOS;
    }

    if ($normalizado === '2' || contieneTexto($normalizado, 'perfil')) {
        return INTENCION_PERFIL;
    }

    if ($normalizado === '3'
        || contieneTexto($normalizado, 'asesor')
        || contieneTexto($normalizado, 'humano')
        || contieneTexto($normalizado, 'persona')
        || contieneTexto($normalizado, 'agente humano')
    ) {
        return INTENCION_ASESOR;
    }

    $saludos = [
        'hola',
        'buenas',
        'buenos dias',
        'buenas tardes',
        'buenas noches',
        'hi',
        'hello',
        'menu',
        'inicio',
        'empezar',
    ];
    if (coincidePalabra($normalizado, $saludos)) {
        return INTENCION_MENU;
    }

    return INTENCION_LIBRE;
}

/**
 * Texto fijo que el PHP envía para una intención (o null si es texto libre).
 *
 * Para "perfil" se llama al stub consultarPerfilPorTelefono(); mientras
 * devuelva null se envía el mensaje de "muy pronto".
 */
function textoRespuestaFija(string $intencion, string $from = ''): ?string
{
    if ($intencion === INTENCION_SERVICIOS) {
        return 'Ya te muestro los servicios';
    }

    if ($intencion === INTENCION_PERFIL) {
        $perfil = consultarPerfilPorTelefono($from);
        if (is_array($perfil) && $perfil !== []) {
            return formatearPerfil($perfil);
        }
        return 'Estoy consultando tu perfil. Esta opción estará disponible muy pronto.';
    }

    if ($intencion === INTENCION_ASESOR) {
        return 'Te comunico con un asesor, en un momento te escribe.';
    }

    if ($intencion === INTENCION_MENU) {
        return textoMenu();
    }

    return null;
}

/**
 * Decide el texto de respuesta. Conservada por compatibilidad: para texto
 * libre, si no hay reenvío a Snoopy, devuelve el menú.
 *
 * @param string $texto Mensaje recibido (texto, título de botón, etc.).
 * @param string $from  Número (wa_id) o identificador del remitente.
 * @param string $tipo  Tipo de mensaje de WhatsApp.
 * @return string Texto que se enviará por WhatsApp (vacío si debe reenviarse a Snoopy).
 */
function decidirRespuesta(string $texto, string $from, string $tipo = 'text'): string
{
    $intencion = clasificarIntencion($texto, $tipo);
    if ($intencion === INTENCION_LIBRE) {
        if (debeReenviarTextoLibre()) {
            return '';
        }
        return textoMenu();
    }

    $respuesta = textoRespuestaFija($intencion, $from);
    return $respuesta !== null ? $respuesta : textoMenu();
}

/**
 * Menú de bienvenida.
 */
function textoMenu(): string
{
    return "Hola, ¿qué tal? Soy tu agente Snoopy y estoy para ayudarte. Dime en qué puedo ayudarte:\n"
        . "1) Conocer los servicios\n"
        . "2) Consultar mi perfil\n"
        . "3) Hablar con un asesor";
}

/**
 * ¿Hay que reenviar el texto libre a Snoopy en vez de contestarlo aquí?
 */
function debeReenviarTextoLibre(): bool
{
    return envValor('SNOOPY_REENVIAR_TEXTO_LIBRE') === '1'
        && envValor('SNOOPY_WEBHOOK_URL') !== '';
}

/**
 * Stub: consulta el perfil del cliente por teléfono en una API propia.
 *
 * Aún no está conectada. Cuando exista el endpoint, implementar aquí la
 * llamada HTTP (GET o POST) con el número del remitente y devolver un
 * arreglo asociativo (nombre, correo, plan, etc.). Si no hay datos o
 * falla, devolver null para que el bot use el mensaje de "muy pronto".
 *
 * Variables previstas (cuando se active):
 *   PERFIL_API_URL, PERFIL_API_TOKEN, PERFIL_API_METODO (GET/POST).
 *
 * @param string $telefono Número del remitente (wa_id, ej. 570000000000).
 * @return array<string, mixed>|null
 */
function consultarPerfilPorTelefono(string $telefono): ?array
{
    $url = envValor('PERFIL_API_URL');
    if ($url === '') {
        registrarLog('info', 'Consulta de perfil aún no implementada', [
            'telefono' => $telefono,
        ]);
        return null;
    }

    // Punto de integración futuro: GET/POST a $url con $telefono.
    // No implementar la llamada hasta tener la API lista.
    registrarLog('info', 'PERFIL_API_URL está definida, pero la consulta aún es un stub', [
        'telefono' => $telefono,
    ]);
    return null;
}

/**
 * Formatea un arreglo de perfil para WhatsApp, cuando la API ya responda.
 *
 * @param array<string, mixed> $perfil
 */
function formatearPerfil(array $perfil): string
{
    $lineas = ["Estos son los datos de tu perfil:\n"];
    $etiquetas = [
        'nombre'  => 'Nombre',
        'correo'  => 'Correo',
        'email'   => 'Correo',
        'plan'    => 'Plan',
        'telefono'=> 'Teléfono',
    ];
    foreach ($etiquetas as $clave => $rotulo) {
        if (isset($perfil[$clave]) && $perfil[$clave] !== '') {
            $lineas[] = $rotulo . ': ' . $perfil[$clave];
        }
    }
    if (count($lineas) === 1) {
        foreach ($perfil as $clave => $valor) {
            if (is_scalar($valor) && $valor !== '') {
                $lineas[] = $clave . ': ' . $valor;
            }
        }
    }
    return trim(implode("\n", $lineas));
}

/**
 * Minúsculas UTF-8, con fallback si no está la extensión mbstring.
 */
function enMinusculas(string $texto): string
{
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($texto, 'UTF-8');
    }

    return strtolower($texto);
}

/**
 * Minúsculas, sin tildes y con espacios compactados, para comparar palabras clave.
 */
function normalizarTexto(string $texto): string
{
    $texto = trim(enMinusculas($texto));
    $reemplazos = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ];
    $texto = strtr($texto, $reemplazos);
    $texto = preg_replace('/[^a-z0-9\s]/u', ' ', $texto) ?? $texto;
    $texto = preg_replace('/\s+/', ' ', $texto) ?? $texto;

    return trim($texto);
}

/**
 * ¿El texto normalizado contiene el fragmento (ya normalizado)?
 */
function contieneTexto(string $normalizado, string $fragmento): bool
{
    $fragmento = normalizarTexto($fragmento);
    if ($fragmento === '') {
        return false;
    }
    return strpos($normalizado, $fragmento) !== false;
}

/**
 * ¿El texto es exactamente una clave, o la contiene como palabra?
 */
function coincidePalabra(string $normalizado, array $claves): bool
{
    foreach ($claves as $clave) {
        $clave = normalizarTexto($clave);
        if ($clave === '') {
            continue;
        }
        if ($normalizado === $clave) {
            return true;
        }
        if (preg_match('/\b' . preg_quote($clave, '/') . '\b/', $normalizado)) {
            return true;
        }
    }

    return false;
}
