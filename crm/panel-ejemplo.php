<?php
/**
 * EJEMPLO MÍNIMO de pantalla de chat para asesores. Cópialo a tu CRM y adáptalo.
 *
 * Cómo está armado (importante para la seguridad):
 *
 *   Navegador  --(JS, sin token)-->  panel-ejemplo.php?api=...  --(cURL + Bearer)-->  crm/api/*.php
 *
 * El token CRM_API_TOKEN vive solo en el servidor. El navegador nunca lo ve,
 * y el asesor que se envía (asesor_id) sale de la SESIÓN del CRM, no de lo
 * que mande el navegador: así nadie puede escribir "como otro asesor".
 *
 * Qué tienes que cambiar en tu CRM:
 *   1) crmPanelAsesorActual(): devolver el asesor logueado en tu CRM.
 *   2) CRM_PANEL_API_URL en .env si el CRM y el bot están en servidores distintos
 *      (por defecto usa la carpeta api/ de este mismo sitio).
 *
 * Para ver una demo sin login: CRM_PANEL_DEMO=1 (solo en pruebas; apágalo después).
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/../config.php';

/**
 * Devuelve el asesor logueado: ['id' => '7', 'nombre' => 'Laura'] o null.
 * >>> REEMPLAZA ESTO por el login de tu CRM. <<<
 */
function crmPanelAsesorActual(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (!empty($_SESSION['asesor_id'])) {
        return ['id' => (string) $_SESSION['asesor_id'], 'nombre' => (string) ($_SESSION['asesor_nombre'] ?? '')];
    }
    if (envValor('CRM_PANEL_DEMO', '0') === '1') {
        return ['id' => 'demo', 'nombre' => 'Asesor demo'];
    }
    return null;
}

/** URL base de la API (termina en /). */
function crmPanelUrlApi(): string
{
    $base = envValor('CRM_PANEL_API_URL');
    if ($base !== '') {
        return rtrim($base, '/') . '/';
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https' : 'http') . '://' . $host . rtrim(dirname((string) $_SERVER['SCRIPT_NAME']), '/\\') . '/api/';
}

/**
 * Llama a la API del bot con el token (servidor a servidor).
 *
 * @param array<string, mixed>|null $cuerpo null = GET
 * @param array<string, mixed> $query
 * @return array{http: int, texto: string}
 */
function crmPanelLlamarApi(string $accion, array $query, ?array $cuerpo): array
{
    $url = crmPanelUrlApi() . $accion . '.php';
    if ($cuerpo === null && $query !== []) {
        $url .= '?' . http_build_query($query);
    }
    $ch = curl_init($url);
    $opciones = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . envValor('CRM_API_TOKEN'),
            'Content-Type: application/json',
        ],
    ];
    if ($cuerpo !== null) {
        $opciones[CURLOPT_POST] = true;
        $opciones[CURLOPT_POSTFIELDS] = json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opciones);
    $texto = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($texto === false) {
        return ['http' => 502, 'texto' => json_encode(['ok' => false, 'error' => 'sin_conexion', 'mensaje' => 'No se pudo llegar a la API del bot.'])];
    }
    return ['http' => $http, 'texto' => (string) $texto];
}

/** Modo proxy: ?api=conversaciones|mensajes|tomar|enviar|cerrar */
function crmPanelProxy(string $accion): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $asesor = crmPanelAsesorActual();
    if ($asesor === null) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'sin_sesion', 'mensaje' => 'Inicia sesión en el CRM.']);
        return;
    }
    // Anti-CSRF simple: un formulario de otro sitio no puede poner esta cabecera.
    if (($_SERVER['HTTP_X_PANEL'] ?? '') !== '1') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'cabecera_faltante', 'mensaje' => 'Petición no válida.']);
        return;
    }
    if (!in_array($accion, ['conversaciones', 'mensajes', 'tomar', 'enviar', 'cerrar'], true)) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'ruta_desconocida', 'mensaje' => 'Ruta desconocida.']);
        return;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $entrada = json_decode((string) file_get_contents('php://input'), true);
        $cuerpo = is_array($entrada) ? $entrada : [];
        // El asesor sale de la sesión, nunca del navegador.
        $cuerpo['asesor_id'] = $asesor['id'];
        $cuerpo['asesor_nombre'] = $asesor['nombre'];
        $r = crmPanelLlamarApi($accion, [], $cuerpo);
    } else {
        $permitidos = ['estado', 'limite', 'conversacion_id', 'desde_id'];
        $q = array_intersect_key($_GET, array_flip($permitidos));
        $r = crmPanelLlamarApi($accion, $q, null);
    }
    http_response_code($r['http'] > 0 ? $r['http'] : 502);
    echo $r['texto'];
}

if (envValor('CRM_HABILITADO', '0') !== '1') {
    http_response_code(404);
    echo 'Chat del CRM desactivado.';
    exit;
}

if (isset($_GET['api'])) {
    crmPanelProxy((string) $_GET['api']);
    exit;
}

$asesor = crmPanelAsesorActual();
if ($asesor === null) {
    http_response_code(401);
    echo 'Inicia sesión en el CRM para usar el chat.';
    exit;
}
$nombreAsesor = htmlspecialchars($asesor['nombre'] !== '' ? $asesor['nombre'] : $asesor['id'], ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Chat WhatsApp - ejemplo</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font: 14px system-ui, sans-serif; color: #1a1a1a; background: #f3f4f6; }
  header { background: #075e54; color: #fff; padding: 10px 16px; display: flex; justify-content: space-between; }
  main { display: grid; grid-template-columns: 300px 1fr; height: calc(100vh - 42px); }
  #lista { overflow-y: auto; background: #fff; border-right: 1px solid #ddd; }
  .conv { padding: 10px 12px; border-bottom: 1px solid #eee; cursor: pointer; }
  .conv:hover, .conv.activa { background: #e8f5e9; }
  .conv b { display: block; }
  .conv small { color: #666; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .etq { font-size: 11px; padding: 1px 6px; border-radius: 8px; color: #fff; }
  .etq.pendiente { background: #e67e22; } .etq.en_atencion { background: #2980b9; } .etq.cerrada { background: #7f8c8d; }
  #chat { display: flex; flex-direction: column; min-width: 0; }
  #barra { background: #fff; padding: 8px 12px; border-bottom: 1px solid #ddd; display: flex; gap: 8px; align-items: center; }
  #barra .espacio { flex: 1; }
  #mensajes { flex: 1; overflow-y: auto; padding: 12px; display: flex; flex-direction: column; gap: 6px; }
  .m { max-width: 70%; padding: 6px 10px; border-radius: 8px; background: #fff; white-space: pre-wrap; word-break: break-word; }
  .m.saliente { align-self: flex-end; background: #dcf8c6; }
  .m.bot { background: #eef; }
  .m .meta { display: block; font-size: 11px; color: #777; margin-top: 2px; }
  #envio { display: flex; gap: 8px; padding: 8px 12px; background: #fff; border-top: 1px solid #ddd; }
  #texto { flex: 1; resize: none; padding: 8px; font: inherit; }
  button { padding: 7px 14px; border: 0; border-radius: 6px; background: #075e54; color: #fff; cursor: pointer; }
  button.sec { background: #888; } button:disabled { opacity: .5; cursor: default; }
  #aviso { color: #b00020; padding: 4px 12px; min-height: 22px; }
  .vacio { padding: 24px; color: #777; }
</style>
</head>
<body>
<header><span>Chat WhatsApp (ejemplo)</span><span>Asesor: <?= $nombreAsesor ?></span></header>
<main>
  <section id="lista"><div class="vacio">Cargando…</div></section>
  <section id="chat">
    <div id="barra">
      <strong id="titulo">Elige una conversación</strong>
      <span id="ventana"></span>
      <span class="espacio"></span>
      <button id="btnTomar" disabled>Tomar</button>
      <button id="btnCerrar" class="sec" disabled>Cerrar</button>
    </div>
    <div id="mensajes"></div>
    <div id="aviso"></div>
    <form id="envio">
      <textarea id="texto" rows="2" placeholder="Escribe un mensaje…" disabled></textarea>
      <button id="btnEnviar" disabled>Enviar</button>
    </form>
  </section>
</main>
<script src="panel-ejemplo.js?v=20261207b"></script>
</body>
</html>
