<?php
/**
 * Opción 2 — Consultar mi perfil, con verificación de identidad.
 *
 * Flujo:
 *   1. El cliente escribe 2 / perfil → "Escribe tu número de cédula."
 *   2. Se valida el formato (5-12 dígitos; máx. 3 intentos).
 *   3. Se busca la cédula en la API propia (SQL Server) → teléfono registrado.
 *   4. Se genera un código de 6 dígitos, se guarda solo su hash y se envía por
 *      SMS al teléfono registrado (por defecto), por correo (OTP_CANAL=correo,
 *      vía la API HTTP de turboSMTP o SMTP) o por WhatsApp (OTP_CANAL=whatsapp).
 *      Se puede indicar una lista con prioridad, p. ej. correo,sms.
 *      (perfil_paso = esperando_codigo)
 *   5. El cliente escribe el código → si es correcto se consulta la API de
 *      perfil y se muestran los campos configurados. Al final se ofrece
 *      escribir *otra* para consultar otra cédula, o *menu* para volver al
 *      menú (paso perfil_mostrado, 30 minutos). Queda verificado durante
 *      VERIFICACION_MINUTOS (repetir 2 en ese tiempo muestra el perfil otra
 *      vez, sin código). Si VERIFICACION_MINUTOS=0, no se reutiliza: cada 2
 *      pide cédula y código de nuevo.
 *
 * "menu" cancela el flujo en los pasos de cédula y código.
 *
 * El estado vive en el mismo registro de la conversación
 * (data/conversaciones.json). Los límites de envío por cédula se guardan en
 * data/otp_limites.json con la cédula convertida en HMAC (nunca en claro).
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/respuestas.php';
require_once __DIR__ . '/conversaciones.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/correo.php';

const PERFIL_PASO_CEDULA = 'esperando_cedula';
const PERFIL_PASO_CODIGO = 'esperando_codigo';
const PERFIL_PASO_MOSTRADO = 'perfil_mostrado';

/* ------------------------------------------------------------------ */
/* Textos                                                              */
/* ------------------------------------------------------------------ */

function textoPedirCedula(): string
{
    return 'Escribe tu número de cédula.';
}

function textoCedulaInvalida(int $restantes): string
{
    return 'La cédula debe tener solo números (entre 5 y 12 dígitos). Escríbela de nuevo. '
        . ($restantes === 1 ? 'Te queda 1 intento.' : 'Te quedan ' . $restantes . ' intentos.');
}

function textoCedulaNoEncontrada(): string
{
    return 'No encontramos un registro con esa cédula. Verifica el número o escribe 3 para hablar con un asesor.';
}

function textoErrorApiPerfil(): string
{
    return 'En este momento no podemos consultar tu información. Intenta de nuevo en unos minutos o escribe 3 para hablar con un asesor.';
}

function textoSinTelefonoRegistrado(): string
{
    return 'No pudimos enviar el código de verificación porque no hay un celular registrado para esa cédula. Escribe 3 para hablar con un asesor.';
}

function textoSinCorreoRegistrado(): string
{
    return 'No pudimos enviar el código de verificación porque no hay un correo registrado para esa cédula. Escribe 3 para hablar con un asesor.';
}

function textoErrorEnvioCodigo(): string
{
    return 'No pudimos enviar el código de verificación. Escribe reenviar para intentarlo de nuevo o escribe 3 para hablar con un asesor.';
}

function textoCodigoEnviado(string $canal, string $ultimos4, string $correoEnmascarado = ''): string
{
    if ($canal === 'whatsapp') {
        return 'Te enviamos un código de verificación por este chat de WhatsApp. Escríbelo aquí.';
    }
    if ($canal === 'correo') {
        $destino = $correoEnmascarado !== '' ? $correoEnmascarado : 'tu correo registrado';
        return 'Te enviamos un código de verificación al correo ' . $destino . '. Escríbelo aquí.';
    }
    return 'Te enviamos un código por SMS al número terminado en ' . $ultimos4 . '. Escríbelo aquí.';
}

function textoSmsCodigo(string $codigo): string
{
    $plantilla = envValor('OTP_TEXTO_SMS', 'Tu código de verificación es {codigo}. Vence en {minutos} minutos. No lo compartas.');
    return strtr($plantilla, [
        '{codigo}'  => $codigo,
        '{minutos}' => (string) minutosVigenciaOtp(),
    ]);
}

function textoCodigoIncorrecto(int $restantes): string
{
    return 'El código no es correcto. '
        . ($restantes === 1 ? 'Te queda 1 intento.' : 'Te quedan ' . $restantes . ' intentos.')
        . ' Escríbelo de nuevo o escribe reenviar para recibir otro código.';
}

function textoCodigoVencido(): string
{
    return 'El código venció. Escribe reenviar para recibir uno nuevo o menu para volver al menú.';
}

function textoBloqueoCodigo(int $minutos): string
{
    return 'Superaste el número de intentos con el código. Por seguridad, podrás volver a consultar tu perfil en '
        . $minutos . ' minutos.' . "\n\n" . textoMenu();
}

function textoBloqueoCedula(): string
{
    return 'No pudimos validar la cédula después de varios intentos.' . "\n\n" . textoMenu();
}

function textoLimiteEnvios(): string
{
    return 'Alcanzaste el límite de códigos por hora. Intenta más tarde o escribe 3 para hablar con un asesor.';
}

function textoTelefonoDistinto(): string
{
    return 'Por seguridad, solo puedes consultar el perfil desde el número de celular registrado. Escribe 3 para hablar con un asesor.';
}

function textoCanceladoMenu(): string
{
    return "Listo, cancelé la consulta de perfil.\n\n" . textoMenu();
}

function textoOtraCedula(): string
{
    return 'Si quieres consultar otra cédula, escribe *otra*. Para volver al menú escribe *menu*.';
}

function conPieOtraCedula(string $mensaje): string
{
    return rtrim($mensaje) . "\n\n" . textoOtraCedula();
}

/* ------------------------------------------------------------------ */
/* Configuración                                                       */
/* ------------------------------------------------------------------ */

function perfilVerificacionActiva(): bool
{
    return envValor('PERFIL_API_URL_BUSCAR') !== '';
}

function minutosVigenciaOtp(): int
{
    $n = (int) envValor('OTP_MINUTOS_VIGENCIA', '5');
    return $n > 0 ? $n : 5;
}

function minutosVerificacion(): int
{
    $n = (int) envValor('VERIFICACION_MINUTOS', '30');
    return $n > 0 ? $n : 0;
}

/**
 * Ventana en la que, tras mostrar el perfil, se acepta *otra* (o sinónimos).
 * Independiente de VERIFICACION_MINUTOS, para que también funcione si vale 0.
 */
function minutosVentanaOtraCedula(): int
{
    return 30;
}

function minutosBloqueoOtp(): int
{
    $n = (int) envValor('OTP_MINUTOS_BLOQUEO', '15');
    return $n > 0 ? $n : 15;
}

function maxIntentosCedula(): int
{
    $n = (int) envValor('PERFIL_MAX_INTENTOS_CEDULA', '3');
    return $n > 0 ? $n : 3;
}

function maxIntentosCodigo(): int
{
    $n = (int) envValor('OTP_MAX_INTENTOS', '3');
    return $n > 0 ? $n : 3;
}

function maxEnviosPorHora(): int
{
    $n = (int) envValor('OTP_MAX_ENVIOS_HORA', '3');
    return $n > 0 ? $n : 3;
}

/**
 * Canales del código, en orden de prioridad.
 * OTP_CANAL=sms (por defecto) | whatsapp | correo
 * También acepta una lista: correo,sms  (si el correo falla o no hay email, se prueba el SMS).
 *
 * @return list<string>
 */
function canalesOtp(): array
{
    $raw = strtolower(envValor('OTP_CANAL', 'sms'));
    $validos = [];
    foreach (preg_split('/\s*,\s*/', $raw) as $p) {
        $p = trim((string) $p);
        if ($p === 'email') {
            $p = 'correo';
        }
        if (($p === 'sms' || $p === 'whatsapp' || $p === 'correo') && !in_array($p, $validos, true)) {
            $validos[] = $p;
        }
    }
    return $validos !== [] ? $validos : ['sms'];
}

/**
 * Primer canal de OTP_CANAL (compatibilidad). El envío real recorre canalesOtp().
 */
function canalOtp(): string
{
    $c = canalesOtp();
    return $c[0];
}

function exigirMismoTelefono(): bool
{
    return envValor('PERFIL_EXIGIR_MISMO_TELEFONO', '0') === '1';
}

/**
 * Secreto para los HMAC (cédula en los límites, código). OTP_SECRETO o,
 * si no está, ADMIN_CLAVE.
 */
function secretoOtp(): string
{
    $s = envValor('OTP_SECRETO');
    if ($s !== '' && !empiezaCon($s, 'REEMPLAZA_')) {
        return $s;
    }
    $a = envValor('ADMIN_CLAVE');
    if ($a !== '' && !empiezaCon($a, 'REEMPLAZA_')) {
        return $a;
    }
    return 'sin-secreto-configura-OTP_SECRETO';
}

/* ------------------------------------------------------------------ */
/* Utilidades                                                          */
/* ------------------------------------------------------------------ */

function enmascararCedula(string $cedula): string
{
    $c = preg_replace('/\D/', '', $cedula);
    $c = is_string($c) ? $c : '';
    if ($c === '') {
        return '***';
    }
    if (strlen($c) <= 3) {
        return '***';
    }
    return str_repeat('*', strlen($c) - 3) . substr($c, -3);
}

function ultimosDigitosTelefono(string $telefono, int $n = 4): string
{
    $d = preg_replace('/\D/', '', $telefono);
    $d = is_string($d) ? $d : '';
    return substr($d, -min($n, strlen($d)));
}

/**
 * Valida la cédula escrita: solo dígitos, se aceptan puntos, espacios o
 * guiones como separadores (se quitan). Devuelve la cédula limpia o null.
 */
function normalizarCedula(string $texto): ?string
{
    $t = trim($texto);
    if ($t === '' || preg_match('/[^\d\s.\-]/u', $t)) {
        return null;
    }
    $d = preg_replace('/\D/', '', $t);
    if (!is_string($d) || !preg_match('/^\d{5,12}$/', $d)) {
        return null;
    }
    return $d;
}

/**
 * Teléfono del registro con indicativo de país para SMS.
 * Si tiene 10 dígitos (celular colombiano) se antepone PERFIL_INDICATIVO_PAIS (57).
 */
function normalizarTelefonoSms(string $telefono): string
{
    $d = preg_replace('/\D/', '', $telefono);
    $d = is_string($d) ? $d : '';
    $indicativo = preg_replace('/\D/', '', envValor('PERFIL_INDICATIVO_PAIS', '57'));
    $indicativo = is_string($indicativo) ? $indicativo : '57';
    if (strlen($d) === 10 && $indicativo !== '') {
        return $indicativo . $d;
    }
    return $d;
}

/**
 * ¿El remitente de WhatsApp es el mismo teléfono registrado?
 * Compara los últimos 10 dígitos. Un remitente BSUID (sin número) nunca coincide.
 */
function mismoTelefono(string $remitente, string $registrado): bool
{
    if (esIdentificadorBsuid($remitente)) {
        return false;
    }
    $a = preg_replace('/\D/', '', $remitente);
    $b = preg_replace('/\D/', '', $registrado);
    if (!is_string($a) || !is_string($b) || strlen($a) < 7 || strlen($b) < 7) {
        return false;
    }
    return substr($a, -10) === substr($b, -10);
}

function fechaDesdeTs(int $ts): string
{
    return date('Y-m-d H:i:s', $ts);
}

function tsDeCampo(array $datos, string $campo): ?int
{
    $raw = (string) ($datos[$campo] ?? '');
    if ($raw === '') {
        return null;
    }
    $ts = strtotime($raw);
    return $ts === false ? null : $ts;
}

/* ------------------------------------------------------------------ */
/* Estado en la conversación                                           */
/* ------------------------------------------------------------------ */

function leerConversacionPerfil(string $remitente): array
{
    $id = normalizarIdentificador($remitente);
    if ($id === '') {
        return [];
    }
    $d = almacenConversaciones()->obtener($id);
    return is_array($d) ? $d : [];
}

/**
 * @param callable(array): array $mutador
 */
function actualizarConversacionPerfil(string $remitente, callable $mutador): void
{
    $id = normalizarIdentificador($remitente);
    if ($id === '') {
        return;
    }
    $d = almacenConversaciones()->obtener($id);
    $d = is_array($d) ? $d : [];
    $d['telefono'] = $id;
    $d['identificador'] = $id;
    $d = $mutador($d);
    almacenConversaciones()->guardar($id, $d);
}

function pasoPerfil(string $remitente): string
{
    $d = leerConversacionPerfil($remitente);
    return (string) ($d['perfil_paso'] ?? '');
}

/**
 * Campos del flujo que se borran al terminar o cancelar (no borra la
 * verificación vigente ni el bloqueo).
 *
 * @return list<string>
 */
function camposFlujoPerfil(): array
{
    return [
        'perfil_paso',
        'perfil_cedula',
        'perfil_cedula_intentos',
        'perfil_tel_registrado',
        'perfil_correo_registrado',
        'otp_hash',
        'otp_expira',
        'otp_intentos',
        'otp_canal',
        'perfil_mostrado_hasta',
    ];
}

function limpiarFlujoPerfil(array $datos): array
{
    foreach (camposFlujoPerfil() as $c) {
        unset($datos[$c]);
    }
    return $datos;
}

/**
 * Usada por el cron de inactividad cuando cierra una conversación:
 * el siguiente mensaje del cliente debe empezar de cero con el menú.
 */
function limpiarFlujoPerfilPorCierreInactividad(array $datos): array
{
    return limpiarFlujoPerfil($datos);
}

function perfilBloqueado(array $datos): bool
{
    $hasta = tsDeCampo($datos, 'perfil_bloqueado_hasta');
    return $hasta !== null && tiempoActual() < $hasta;
}

function minutosRestantesBloqueo(array $datos): int
{
    $hasta = tsDeCampo($datos, 'perfil_bloqueado_hasta');
    if ($hasta === null) {
        return 0;
    }
    return max(1, (int) ceil(($hasta - tiempoActual()) / 60));
}

function perfilVerificadoVigente(array $datos): bool
{
    if (minutosVerificacion() <= 0) {
        return false;
    }
    $hasta = tsDeCampo($datos, 'perfil_verificado_hasta');
    $cedula = (string) ($datos['perfil_verificado_cedula'] ?? '');
    return $hasta !== null && $cedula !== '' && tiempoActual() < $hasta;
}

function perfilMostradoVigente(array $datos): bool
{
    if ((string) ($datos['perfil_paso'] ?? '') !== PERFIL_PASO_MOSTRADO) {
        return false;
    }
    $hasta = tsDeCampo($datos, 'perfil_mostrado_hasta');
    return $hasta !== null && tiempoActual() < $hasta;
}

function pideOtraCedula(string $texto): bool
{
    $n = normalizarTexto($texto);
    return $n === 'otra'
        || $n === 'otra cedula'
        || $n === 'nueva'
        || $n === 'nueva cedula';
}

function pideCancelarPerfil(string $texto): bool
{
    $n = normalizarTexto($texto);
    return $n === 'menu' || $n === 'bot' || $n === 'cancelar' || $n === 'salir';
}

function pideReenviarCodigo(string $texto): bool
{
    $n = normalizarTexto($texto);
    return $n === 'reenviar' || $n === 'reenviar codigo' || $n === 'otro codigo' || $n === 'nuevo codigo';
}

/* ------------------------------------------------------------------ */
/* Límites de envío (por cédula y por remitente, por hora)              */
/* ------------------------------------------------------------------ */

function rutaLimitesOtp(): string
{
    return rtrim(rutaCarpetaDatos(), '/\\') . '/otp_limites.json';
}

function claveLimiteCedula(string $cedula): string
{
    return 'cedula:' . hash_hmac('sha256', 'cedula:' . $cedula, secretoOtp());
}

function claveLimiteRemitente(string $remitente): string
{
    return 'remitente:' . hash_hmac('sha256', 'remitente:' . normalizarIdentificador($remitente), secretoOtp());
}

/**
 * @return array<string, list<int>>
 */
function leerLimitesOtp($fh): array
{
    $tam = fstat($fh);
    $tamano = is_array($tam) ? (int) $tam['size'] : 0;
    rewind($fh);
    $raw = $tamano > 0 ? fread($fh, $tamano) : '';
    $datos = json_decode((string) $raw, true);
    return is_array($datos) ? $datos : [];
}

/**
 * Revisa y, si hay cupo, registra un envío para la cédula y el remitente.
 * Máximo OTP_MAX_ENVIOS_HORA (3) en la última hora para cada uno.
 */
function reservarEnvioOtp(string $cedula, string $remitente): bool
{
    $dir = rutaCarpetaDatos();
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $fh = fopen(rutaLimitesOtp(), 'c+');
    if ($fh === false) {
        registrarLog('error', 'No se pudo abrir data/otp_limites.json');
        return false;
    }
    permisosCompartidos(rutaLimitesOtp());
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return false;
    }
    $datos = leerLimitesOtp($fh);
    $ahora = tiempoActual();
    $desde = $ahora - 3600;
    $claves = [claveLimiteCedula($cedula), claveLimiteRemitente($remitente)];
    $max = maxEnviosPorHora();

    $permitido = true;
    foreach ($claves as $k) {
        $lista = isset($datos[$k]) && is_array($datos[$k]) ? $datos[$k] : [];
        $lista = array_values(array_filter($lista, function ($t) use ($desde) {
            return (int) $t > $desde;
        }));
        $datos[$k] = $lista;
        if (count($lista) >= $max) {
            $permitido = false;
        }
    }

    if ($permitido) {
        foreach ($claves as $k) {
            $datos[$k][] = $ahora;
        }
    }

    // Limpieza de claves viejas para que el archivo no crezca.
    foreach ($datos as $k => $lista) {
        if (!is_array($lista)) {
            unset($datos[$k]);
            continue;
        }
        $vigentes = array_values(array_filter($lista, function ($t) use ($desde) {
            return (int) $t > $desde;
        }));
        if ($vigentes === []) {
            unset($datos[$k]);
        } else {
            $datos[$k] = $vigentes;
        }
    }

    $json = json_encode($datos, JSON_UNESCAPED_UNICODE);
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, $json !== false ? $json : '{}');
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    return $permitido;
}

/* ------------------------------------------------------------------ */
/* Cliente de la API propia (SQL Server)                               */
/* ------------------------------------------------------------------ */

class ClientePerfilApi
{
    /**
     * Busca la cédula y devuelve el teléfono registrado (y nombre si viene).
     *
     * @return array{estado: string, telefono: string, nombre: string, correo: string, datos: array}
     *         estado: encontrado | no_encontrado | error
     */
    public function buscarPorCedula(string $cedula): array
    {
        $vacio = ['estado' => 'error', 'telefono' => '', 'nombre' => '', 'correo' => '', 'datos' => []];
        $url = envValor('PERFIL_API_URL_BUSCAR');
        $r = $this->llamar($url, envValor('PERFIL_API_CUERPO_BUSCAR'), $cedula);
        if ($r['estado'] !== 'ok') {
            $vacio['estado'] = $r['estado'];
            return $vacio;
        }
        $json = $r['json'];

        $campoEncontrado = envValor('PERFIL_CAMPO_ENCONTRADO');
        if ($campoEncontrado !== '') {
            $v = valorPorRuta($json, $campoEncontrado);
            if (!valorVerdadero($v)) {
                return ['estado' => 'no_encontrado', 'telefono' => '', 'nombre' => '', 'correo' => '', 'datos' => $json];
            }
        }

        $telefono = valorPorRuta($json, envValor('PERFIL_CAMPO_TELEFONO', 'telefono'));
        $nombre = valorPorRuta($json, envValor('PERFIL_CAMPO_NOMBRE', 'nombre'));
        $telefono = is_scalar($telefono) ? (string) $telefono : '';
        $nombre = is_scalar($nombre) ? (string) $nombre : '';
        $correo = correoDesdeRespuestaApi($json);

        if ($campoEncontrado === '' && trim($telefono) === '' && trim($nombre) === '' && $correo === '' && $this->pareceVacio($json)) {
            return ['estado' => 'no_encontrado', 'telefono' => '', 'nombre' => '', 'correo' => '', 'datos' => $json];
        }

        return ['estado' => 'encontrado', 'telefono' => trim($telefono), 'nombre' => trim($nombre), 'correo' => $correo, 'datos' => $json];
    }

    /**
     * Consulta los datos del perfil ya verificado.
     *
     * @return array{estado: string, perfil: array}
     */
    public function consultarPerfil(string $cedula): array
    {
        $url = envValor('PERFIL_API_URL_PERFIL');
        if ($url === '') {
            $url = envValor('PERFIL_API_URL_BUSCAR');
        }
        $cuerpo = envValor('PERFIL_API_CUERPO_PERFIL', envValor('PERFIL_API_CUERPO_BUSCAR'));
        $r = $this->llamar($url, $cuerpo, $cedula);
        if ($r['estado'] !== 'ok') {
            return ['estado' => $r['estado'], 'perfil' => []];
        }
        $json = $r['json'];
        $campoEncontrado = envValor('PERFIL_CAMPO_ENCONTRADO');
        if ($campoEncontrado !== '' && !valorVerdadero(valorPorRuta($json, $campoEncontrado))) {
            return ['estado' => 'no_encontrado', 'perfil' => []];
        }
        $raiz = envValor('PERFIL_CAMPO_RAIZ_PERFIL');
        if ($raiz === '' && isset($json['perfil']) && is_array($json['perfil'])) {
            $raiz = 'perfil';
        }
        if ($raiz === '' && isset($json['data']) && is_array($json['data'])) {
            $raiz = 'data';
        }
        if ($raiz === '' && isset($json['Data']) && is_array($json['Data'])) {
            $raiz = 'Data';
        }
        if ($raiz !== '') {
            $sub = valorPorRuta($json, $raiz);
            if (is_array($sub)) {
                $json = $sub;
            }
        }
        // Si la respuesta es una lista con un solo registro, usar ese registro.
        if (isset($json[0]) && is_array($json[0]) && count($json) === 1) {
            $json = $json[0];
        }
        return ['estado' => 'encontrado', 'perfil' => $json];
    }

    private function pareceVacio(array $json): bool
    {
        if ($json === []) {
            return true;
        }
        if (array_key_exists('encontrado', $json) && !valorVerdadero($json['encontrado'])) {
            return true;
        }
        if (array_key_exists('existe', $json) && !valorVerdadero($json['existe'])) {
            return true;
        }
        if (count($json) === 1 && isset($json[0]) && $json[0] === []) {
            return true;
        }
        return false;
    }

    /**
     * @return array{estado: string, json: array, http: int}
     */
    private function llamar(string $url, string $plantillaCuerpo, string $cedula): array
    {
        if ($url === '') {
            return ['estado' => 'error', 'json' => [], 'http' => 0];
        }
        $metodo = strtoupper(envValor('PERFIL_API_METODO', 'GET'));
        $urlFinal = strtr($url, ['{cedula}' => rawurlencode($cedula)]);
        if ($metodo === 'GET' && strpos($url, '{cedula}') === false) {
            $param = envValor('PERFIL_API_PARAM_CEDULA', 'cedula');
            $urlFinal .= (strpos($urlFinal, '?') === false ? '?' : '&') . rawurlencode($param) . '=' . rawurlencode($cedula);
        }

        $headers = cabecerasAuthGenericas(
            strtolower(envValor('PERFIL_API_AUTH_TIPO', 'none')),
            envValor('PERFIL_API_TOKEN'),
            envValor('PERFIL_API_HEADER'),
            envValor('PERFIL_API_USUARIO')
        );
        $headers[] = 'Accept: application/json';
        foreach (cabecerasExtraSms(envValor('PERFIL_API_HEADERS_EXTRA')) as $h) {
            $headers[] = $h;
        }

        $cuerpo = null;
        if ($metodo !== 'GET') {
            if ($plantillaCuerpo === '') {
                $plantillaCuerpo = '{"cedula":"{cedula}"}';
            }
            $jsonCed = json_encode($cedula);
            $cedEsc = $jsonCed === false ? $cedula : substr($jsonCed, 1, -1);
            $cuerpo = strtr($plantillaCuerpo, ['{cedula}' => $cedEsc]);
            $headers[] = 'Content-Type: application/json';
        }

        $timeout = (int) envValor('PERFIL_API_TIMEOUT', '10');
        $r = solicitudHttpExterna($metodo, $urlFinal, $headers, $cuerpo, $timeout > 0 ? $timeout : 10);
        $http = (int) ($r['http'] ?? 0);

        // 400 (cédula inválida) y 404 (no encontrada) no son un fallo de la API:
        // el bot responde el mismo mensaje genérico, sin revelar el motivo.
        if ($http === 400 || $http === 404) {
            return ['estado' => 'no_encontrado', 'json' => [], 'http' => $http];
        }
        if ($http < 200 || $http >= 300) {
            registrarLog('error', 'La API de perfil respondió con error', [
                'http'   => $http,
                'cedula' => enmascararCedula($cedula),
                'error'  => $r['error'] ?? null,
            ]);
            return ['estado' => 'error', 'json' => [], 'http' => $http];
        }

        $json = json_decode((string) ($r['body'] ?? ''), true);
        if (!is_array($json)) {
            registrarLog('error', 'La API de perfil no devolvió JSON', [
                'http'   => $http,
                'cedula' => enmascararCedula($cedula),
            ]);
            return ['estado' => 'error', 'json' => [], 'http' => $http];
        }

        $st = $json['status'] ?? null;
        if ($st === 400 || $st === 404 || $st === '400' || $st === '404') {
            return ['estado' => 'no_encontrado', 'json' => $json, 'http' => $http];
        }

        return ['estado' => 'ok', 'json' => $json, 'http' => $http];
    }
}

/**
 * Lee un campo por ruta con puntos: "data.cliente.telefono".
 *
 * @param mixed $datos
 * @return mixed
 */
function valorPorRuta($datos, string $ruta)
{
    if ($ruta === '') {
        return null;
    }
    $actual = $datos;
    foreach (explode('.', $ruta) as $parte) {
        if (is_array($actual) && array_key_exists($parte, $actual)) {
            $actual = $actual[$parte];
            continue;
        }
        return null;
    }
    return $actual;
}

/**
 * @param mixed $v
 */
function valorVerdadero($v): bool
{
    if (is_bool($v)) {
        return $v;
    }
    if (is_int($v) || is_float($v)) {
        return $v != 0;
    }
    if (is_string($v)) {
        return in_array(strtolower(trim($v)), ['1', 'true', 'si', 'sí', 'yes', 'ok'], true);
    }
    return is_array($v) && $v !== [];
}

function clientePerfilApi(): ClientePerfilApi
{
    if (isset($GLOBALS['cliente_perfil_api_prueba']) && $GLOBALS['cliente_perfil_api_prueba'] instanceof ClientePerfilApi) {
        return $GLOBALS['cliente_perfil_api_prueba'];
    }
    return new ClientePerfilApi();
}

/**
 * Extrae el correo del cliente de la respuesta de búsqueda por cédula.
 *
 * Si PERFIL_CAMPO_CORREO está definido (recomendado: Data.0.EMAIL si tu API
 * devuelve un arreglo Data), se usa esa ruta. Si no, se prueban nombres habituales:
 * correo, email, EMAIL, CORREO, Data.0.EMAIL, Data.0.CORREO, data.0.email.
 */
function correoDesdeRespuestaApi(array $json): string
{
    $campo = trim(envValor('PERFIL_CAMPO_CORREO'));
    $rutas = [];
    if ($campo !== '') {
        $rutas[] = $campo;
    } else {
        $rutas = [
            'correo', 'email', 'EMAIL', 'CORREO',
            'Data.0.EMAIL', 'Data.0.CORREO', 'Data.0.correo', 'Data.0.email',
            'data.0.EMAIL', 'data.0.email', 'data.correo', 'data.email',
        ];
    }
    foreach ($rutas as $ruta) {
        $v = valorPorRuta($json, $ruta);
        if (!is_scalar($v)) {
            continue;
        }
        $c = normalizarCorreo((string) $v);
        if (correoEsValido($c)) {
            return $c;
        }
    }
    return '';
}

/**
 * Arma el mensaje del perfil con PERFIL_CAMPOS_MOSTRAR=campo:Etiqueta,campo2:Etiqueta2
 *
 * @param array<string, mixed> $perfil
 */
function formatearPerfilConfigurable(array $perfil): string
{
    $config = envValor('PERFIL_CAMPOS_MOSTRAR', 'nombre:Nombre');
    $lineas = ['Estos son los datos de tu perfil:', ''];
    $mostrados = 0;
    foreach (explode(',', $config) as $par) {
        $par = trim($par);
        if ($par === '') {
            continue;
        }
        $partes = explode(':', $par, 2);
        $campo = trim($partes[0]);
        $etiqueta = isset($partes[1]) && trim($partes[1]) !== '' ? trim($partes[1]) : ucfirst($campo);
        $v = valorPorRuta($perfil, $campo);
        if (!is_scalar($v) || trim((string) $v) === '') {
            continue;
        }
        $lineas[] = $etiqueta . ': ' . trim((string) $v);
        $mostrados++;
    }
    if ($mostrados === 0) {
        return 'Tu identidad fue verificada, pero no hay datos para mostrar en este momento.';
    }
    return implode("\n", $lineas);
}

/* ------------------------------------------------------------------ */
/* OTP                                                                 */
/* ------------------------------------------------------------------ */

function generarCodigoOtp(): string
{
    if (isset($GLOBALS['otp_codigo_prueba']) && is_string($GLOBALS['otp_codigo_prueba'])) {
        return $GLOBALS['otp_codigo_prueba'];
    }
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function hashCodigoOtp(string $codigo, string $remitente): string
{
    return hash_hmac('sha256', 'otp:' . normalizarIdentificador($remitente) . ':' . $codigo, secretoOtp());
}

/**
 * Genera y envía un código. Devuelve las respuestas para el cliente.
 *
 * @return list<string>
 */
function enviarCodigoVerificacion(string $remitente, string $cedula, string $telefonoRegistrado, ?string $phoneNumberId, string $correoRegistrado = ''): array
{
    $canales = canalesOtp();
    $mismo = mismoTelefono($remitente, $telefonoRegistrado);

    if (exigirMismoTelefono() && !$mismo) {
        actualizarConversacionPerfil($remitente, function (array $d) {
            return limpiarFlujoPerfil($d);
        });
        registrarLog('info', 'Perfil: el remitente no coincide con el teléfono registrado', [
            'cedula' => enmascararCedula($cedula),
        ]);
        return [textoTelefonoDistinto()];
    }

    $intentables = [];
    foreach ($canales as $canal) {
        if ($canal === 'whatsapp') {
            $intentables[] = $canal;
        } elseif ($canal === 'correo') {
            if (correoEsValido($correoRegistrado)) {
                $intentables[] = $canal;
            }
        } elseif (normalizarTelefonoSms($telefonoRegistrado) !== '') {
            $intentables[] = $canal;
        }
    }

    if ($intentables === []) {
        actualizarConversacionPerfil($remitente, function (array $d) {
            return limpiarFlujoPerfil($d);
        });
        if (in_array('correo', $canales, true) && !in_array('sms', $canales, true) && !in_array('whatsapp', $canales, true)) {
            registrarLog('warning', 'Perfil: la cédula no tiene correo registrado', [
                'cedula' => enmascararCedula($cedula),
            ]);
            return [textoSinCorreoRegistrado()];
        }
        registrarLog('warning', 'Perfil: la cédula no tiene un destino para enviar el código', [
            'cedula' => enmascararCedula($cedula),
        ]);
        return [textoSinTelefonoRegistrado()];
    }

    if (!reservarEnvioOtp($cedula, $remitente)) {
        actualizarConversacionPerfil($remitente, function (array $d) {
            return limpiarFlujoPerfil($d);
        });
        registrarLog('info', 'Perfil: límite de envíos de código por hora alcanzado', [
            'cedula' => enmascararCedula($cedula),
        ]);
        return [textoLimiteEnvios()];
    }

    $codigo = generarCodigoOtp();
    $hash = hashCodigoOtp($codigo, $remitente);
    $expira = tiempoActual() + minutosVigenciaOtp() * 60;
    $texto = textoSmsCodigo($codigo);

    $ok = false;
    $canalOk = '';
    $proveedor = '';
    foreach ($intentables as $canal) {
        if ($canal === 'whatsapp') {
            $envio = enviarTexto($remitente, $texto, false, null, $phoneNumberId);
            $ok = !empty($envio['ok']);
            $proveedor = 'whatsapp';
        } elseif ($canal === 'correo') {
            $r = enviarCodigoPorCorreo($correoRegistrado, $codigo);
            $ok = !empty($r['ok']);
            $proveedor = (string) ($r['proveedor'] ?? 'correo');
        } else {
            $destino = normalizarTelefonoSms($telefonoRegistrado);
            $r = crearProveedorSms()->enviar($destino, $texto);
            $ok = !empty($r['ok']);
            $proveedor = (string) ($r['proveedor'] ?? 'sms');
        }
        if ($ok) {
            $canalOk = $canal;
            break;
        }
        registrarLog('warning', 'Perfil: falló un canal del código; se prueba el siguiente si está configurado', [
            'cedula'    => enmascararCedula($cedula),
            'canal'     => $canal,
            'proveedor' => $proveedor,
        ]);
    }

    if (!$ok) {
        // Deja el paso en esperando_codigo para que pueda escribir "reenviar".
        actualizarConversacionPerfil($remitente, function (array $d) use ($cedula, $telefonoRegistrado, $correoRegistrado) {
            $d['perfil_paso'] = PERFIL_PASO_CODIGO;
            $d['perfil_cedula'] = $cedula;
            $d['perfil_tel_registrado'] = $telefonoRegistrado;
            $d['perfil_correo_registrado'] = $correoRegistrado;
            unset($d['otp_hash'], $d['otp_expira']);
            $d['otp_intentos'] = 0;
            return $d;
        });
        registrarLog('error', 'Perfil: no se pudo enviar el código', [
            'cedula'    => enmascararCedula($cedula),
            'proveedor' => $proveedor,
        ]);
        return [textoErrorEnvioCodigo()];
    }

    actualizarConversacionPerfil($remitente, function (array $d) use ($cedula, $telefonoRegistrado, $correoRegistrado, $hash, $expira, $canalOk) {
        $d['perfil_paso'] = PERFIL_PASO_CODIGO;
        $d['perfil_cedula'] = $cedula;
        $d['perfil_tel_registrado'] = $telefonoRegistrado;
        $d['perfil_correo_registrado'] = $correoRegistrado;
        $d['otp_hash'] = $hash;
        $d['otp_expira'] = fechaDesdeTs($expira);
        $d['otp_intentos'] = 0;
        $d['otp_canal'] = $canalOk;
        return $d;
    });

    registrarLog('info', 'Perfil: código de verificación enviado', [
        'cedula'    => enmascararCedula($cedula),
        'canal'     => $canalOk,
        'proveedor' => $proveedor,
        'destino'   => $canalOk === 'correo' ? enmascararCorreo($correoRegistrado) : null,
    ]);

    return [textoCodigoEnviado($canalOk, ultimosDigitosTelefono($telefonoRegistrado), enmascararCorreo($correoRegistrado))];
}

/**
 * Consulta y arma el perfil una vez verificada la identidad.
 *
 * @return list<string>
 */
function entregarPerfilVerificado(string $remitente, string $cedula): array
{
    $r = clientePerfilApi()->consultarPerfil($cedula);
    if ($r['estado'] === 'error') {
        $texto = 'Tu identidad fue verificada. ' . lcfirst(textoErrorApiPerfil());
    } elseif ($r['estado'] === 'no_encontrado') {
        $texto = textoCedulaNoEncontrada();
    } else {
        registrarLog('info', 'Perfil: datos entregados tras verificación', [
            'cedula' => enmascararCedula($cedula),
        ]);
        $texto = formatearPerfilConfigurable($r['perfil']);
    }
    marcarPerfilMostrado($remitente);
    return [conPieOtraCedula($texto)];
}

function marcarPerfilMostrado(string $remitente): void
{
    $hasta = tiempoActual() + minutosVentanaOtraCedula() * 60;
    actualizarConversacionPerfil($remitente, function (array $d) use ($hasta) {
        $d['perfil_paso'] = PERFIL_PASO_MOSTRADO;
        $d['perfil_mostrado_hasta'] = fechaDesdeTs($hasta);
        return $d;
    });
}

/**
 * Borra la verificación vigente y arranca el flujo desde la cédula.
 *
 * @return list<string>
 */
function iniciarOtraCedula(string $remitente, ?string $phoneNumberId): array
{
    actualizarConversacionPerfil($remitente, function (array $d) {
        $d = limpiarFlujoPerfil($d);
        unset($d['perfil_verificado_cedula'], $d['perfil_verificado_hasta']);
        return $d;
    });
    registrarLog('info', 'Perfil: el cliente pide consultar otra cédula');
    return iniciarFlujoPerfil($remitente, $phoneNumberId);
}

/* ------------------------------------------------------------------ */
/* Flujo                                                               */
/* ------------------------------------------------------------------ */

/**
 * Procesa un mensaje del cliente para la opción 2.
 *
 * @return array{manejado: bool, respuestas: list<string>}
 */
function manejarMensajePerfil(string $remitente, string $texto, string $intencion, ?string $phoneNumberId = null): array
{
    if (!perfilVerificacionActiva()) {
        return ['manejado' => false, 'respuestas' => []];
    }

    $datos = leerConversacionPerfil($remitente);
    $paso = (string) ($datos['perfil_paso'] ?? '');

    if ($paso === PERFIL_PASO_MOSTRADO && !perfilMostradoVigente($datos)) {
        actualizarConversacionPerfil($remitente, function (array $d) {
            return limpiarFlujoPerfil($d);
        });
        $paso = '';
    }

    // En perfil_mostrado, menu/1/2/3 y el texto libre siguen el enrutado normal.
    if ($paso !== '' && $paso !== PERFIL_PASO_MOSTRADO && pideCancelarPerfil($texto)) {
        actualizarConversacionPerfil($remitente, function (array $d) {
            return limpiarFlujoPerfil($d);
        });
        registrarLog('info', 'Perfil: flujo cancelado por el cliente');
        return ['manejado' => true, 'respuestas' => [textoCanceladoMenu()]];
    }

    if ($paso === PERFIL_PASO_CEDULA) {
        return ['manejado' => true, 'respuestas' => recibirCedula($remitente, $texto, $phoneNumberId)];
    }

    if ($paso === PERFIL_PASO_CODIGO) {
        return ['manejado' => true, 'respuestas' => recibirCodigo($remitente, $texto, $phoneNumberId)];
    }

    if ($paso === PERFIL_PASO_MOSTRADO && pideOtraCedula($texto)) {
        return ['manejado' => true, 'respuestas' => iniciarOtraCedula($remitente, $phoneNumberId)];
    }

    if ($intencion === INTENCION_PERFIL) {
        return ['manejado' => true, 'respuestas' => iniciarFlujoPerfil($remitente, $phoneNumberId)];
    }

    return ['manejado' => false, 'respuestas' => []];
}

/**
 * @return list<string>
 */
function iniciarFlujoPerfil(string $remitente, ?string $phoneNumberId): array
{
    $datos = leerConversacionPerfil($remitente);

    if (perfilBloqueado($datos)) {
        $min = minutosRestantesBloqueo($datos);
        return ['Por seguridad, podrás volver a consultar tu perfil en ' . $min . ' minutos. Escribe 3 para hablar con un asesor.'];
    }

    if (perfilVerificadoVigente($datos)) {
        $cedula = (string) $datos['perfil_verificado_cedula'];
        registrarLog('info', 'Perfil: verificación vigente, no se pide código', [
            'cedula' => enmascararCedula($cedula),
        ]);
        return entregarPerfilVerificado($remitente, $cedula);
    }

    actualizarConversacionPerfil($remitente, function (array $d) {
        $d = limpiarFlujoPerfil($d);
        $d['perfil_paso'] = PERFIL_PASO_CEDULA;
        $d['perfil_cedula_intentos'] = 0;
        return $d;
    });
    return [textoPedirCedula()];
}

/**
 * @return list<string>
 */
function recibirCedula(string $remitente, string $texto, ?string $phoneNumberId = null): array
{
    $datos = leerConversacionPerfil($remitente);
    $cedula = normalizarCedula($texto);

    if ($cedula === null) {
        $intentos = (int) ($datos['perfil_cedula_intentos'] ?? 0) + 1;
        if ($intentos >= maxIntentosCedula()) {
            actualizarConversacionPerfil($remitente, function (array $d) {
                return limpiarFlujoPerfil($d);
            });
            return [textoBloqueoCedula()];
        }
        actualizarConversacionPerfil($remitente, function (array $d) use ($intentos) {
            $d['perfil_cedula_intentos'] = $intentos;
            return $d;
        });
        return [textoCedulaInvalida(maxIntentosCedula() - $intentos)];
    }

    $r = clientePerfilApi()->buscarPorCedula($cedula);
    if ($r['estado'] === 'error') {
        actualizarConversacionPerfil($remitente, function (array $d) {
            return limpiarFlujoPerfil($d);
        });
        return [textoErrorApiPerfil()];
    }
    if ($r['estado'] === 'no_encontrado') {
        registrarLog('info', 'Perfil: cédula sin registro', ['cedula' => enmascararCedula($cedula)]);
        $intentos = (int) ($datos['perfil_cedula_intentos'] ?? 0) + 1;
        if ($intentos >= maxIntentosCedula()) {
            actualizarConversacionPerfil($remitente, function (array $d) {
                return limpiarFlujoPerfil($d);
            });
            return [textoCedulaNoEncontrada(), textoMenu()];
        }
        actualizarConversacionPerfil($remitente, function (array $d) use ($intentos) {
            $d['perfil_cedula_intentos'] = $intentos;
            return $d;
        });
        return [textoCedulaNoEncontrada()];
    }

    return enviarCodigoVerificacion($remitente, $cedula, (string) $r['telefono'], $phoneNumberId, (string) ($r['correo'] ?? ''));
}

/**
 * @return list<string>
 */
function recibirCodigo(string $remitente, string $texto, ?string $phoneNumberId): array
{
    $datos = leerConversacionPerfil($remitente);
    $cedula = (string) ($datos['perfil_cedula'] ?? '');
    $telRegistrado = (string) ($datos['perfil_tel_registrado'] ?? '');
    $correoRegistrado = (string) ($datos['perfil_correo_registrado'] ?? '');

    if (pideReenviarCodigo($texto)) {
        if ($cedula === '') {
            actualizarConversacionPerfil($remitente, function (array $d) {
                return limpiarFlujoPerfil($d);
            });
            return [textoMenu()];
        }
        return enviarCodigoVerificacion($remitente, $cedula, $telRegistrado, $phoneNumberId, $correoRegistrado);
    }

    $hash = (string) ($datos['otp_hash'] ?? '');
    $expira = tsDeCampo($datos, 'otp_expira');

    if ($hash === '' || $expira === null || tiempoActual() >= $expira) {
        return [textoCodigoVencido()];
    }

    $limpio = preg_replace('/[\s\-]/', '', trim($texto));
    $limpio = is_string($limpio) ? $limpio : '';
    $correcto = preg_match('/^\d{6}$/', $limpio) === 1
        && hash_equals($hash, hashCodigoOtp($limpio, $remitente));

    if ($correcto) {
        $mins = minutosVerificacion();
        $hasta = $mins > 0 ? tiempoActual() + $mins * 60 : 0;
        actualizarConversacionPerfil($remitente, function (array $d) use ($cedula, $hasta) {
            $d = limpiarFlujoPerfil($d);
            if ($hasta > 0) {
                $d['perfil_verificado_cedula'] = $cedula;
                $d['perfil_verificado_hasta'] = fechaDesdeTs($hasta);
            } else {
                unset($d['perfil_verificado_cedula'], $d['perfil_verificado_hasta']);
            }
            return $d;
        });
        registrarLog('info', 'Perfil: identidad verificada con código', [
            'cedula' => enmascararCedula($cedula),
        ]);
        return entregarPerfilVerificado($remitente, $cedula);
    }

    $intentos = (int) ($datos['otp_intentos'] ?? 0) + 1;
    if ($intentos >= maxIntentosCodigo()) {
        $bloqueo = tiempoActual() + minutosBloqueoOtp() * 60;
        actualizarConversacionPerfil($remitente, function (array $d) use ($bloqueo) {
            $d = limpiarFlujoPerfil($d);
            $d['perfil_bloqueado_hasta'] = fechaDesdeTs($bloqueo);
            return $d;
        });
        registrarLog('warning', 'Perfil: código incorrecto demasiadas veces; bloqueo temporal', [
            'cedula' => enmascararCedula($cedula),
        ]);
        return [textoBloqueoCodigo(minutosBloqueoOtp())];
    }

    actualizarConversacionPerfil($remitente, function (array $d) use ($intentos) {
        $d['otp_intentos'] = $intentos;
        return $d;
    });
    return [textoCodigoIncorrecto(maxIntentosCodigo() - $intentos)];
}
