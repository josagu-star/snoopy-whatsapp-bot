# Servidor MCP de Snoopy

Este servidor expone el bot de WhatsApp como herramientas de un asistente (Claude Desktop, Cursor u otro cliente MCP). El asistente puede enviar un texto, enviar una plantilla aprobada, listar las plantillas de la cuenta y leer las conversaciones o los handoffs a un asesor que el bot ya guarda.

MCP (Model Context Protocol) es un protocolo para que un asistente descubra y llame herramientas de un programa local. Aquí el programa es PHP: habla JSON-RPC 2.0 por la entrada y la salida estándar, y por debajo usa el mismo cliente de la Cloud API que el webhook.

El webhook (`webhook.php`) no cambia. Este proceso es otro programa: no escucha HTTP y no sustituye al bot.

**Autor:** José Ángel Agustín

## Por qué no usa el SDK oficial

El [SDK oficial de PHP](https://github.com/modelcontextprotocol/php-sdk) (`composer require mcp/sdk`) implementa el protocolo completo, stdio y HTTP. Pide PHP 8.2 y arrastra Symfony, PSR y un validador de JSON Schema. Este repositorio es PHP sin Composer (el webhook sigue en PHP 7.4+). El servidor MCP pide PHP 8.1+ y solo necesita el saludo `initialize`, el aviso `notifications/initialized`, `tools/list` y `tools/call`. Eso cabe en un bucle legible, se arranca con `php mcp-server/server.php` y el protocolo queda a la vista.

No hay transporte Streamable HTTP. Claude Desktop y Cursor hablan con un servidor local por stdio; HTTP añadiría sesiones y SSE que este caso no usa. Si alguien abre `server.php` desde el navegador, responde 404 y no lee el cuerpo. `mcp-server/.htaccess` niega el acceso en Apache. En Nginx hay que bloquear `/mcp-server/`.

## Requisitos

- PHP 8.1 o superior, con `curl` y `json` (esta última viene con PHP). `mbstring` es recomendable, igual que en el bot.
- El servidor tiene que vivir dentro de este repositorio: carga `../whatsapp.php` y `../conversaciones.php`.
- Un token de usuario del sistema con `whatsapp_business_messaging` (enviar) y `whatsapp_business_management` (listar plantillas).

Comprueba el binario que va a usar el cliente:

```bash
php -v
```

Tiene que decir 8.1 o más. Si `php` en el PATH es más viejo, pon en la configuración la ruta absoluta de un PHP 8.1+ (`/usr/bin/php8.3`, el PHP de Homebrew, etc.).

## Variables de entorno

No hay tokens en el código. La precedencia es:

1. El entorno del proceso (el bloque `env` de Claude o Cursor, o un `export`).
2. `mcp-server/.env`, si existe. Está en `.gitignore`. No lo subas.
3. El `.env` de la raíz del bot, el mismo que ya usa el webhook, solo para las claves que falten.

| Variable | Para qué |
| --- | --- |
| `WHATSAPP_TOKEN` | Token permanente. Trátalo como una contraseña. |
| `PHONE_NUMBER_ID` | Phone number ID numérico del panel de Meta. No es el número `+57…`. |
| `WA_WABA_ID` | ID numérico de la cuenta de WhatsApp Business. Hace falta para `listar_plantillas`. |
| `GRAPH_API_VERSION` | Versión de Graph. Por defecto `v27.0`, la misma del bot. |
| `GRAPH_BASE_URL` | Opcional. Por defecto `https://graph.facebook.com`. |
| `WHATSAPP_SIMULAR` | `1` no llama a Graph y finge un envío aceptado. |

`CRM_HABILITADO`, `DATA_DIR` y el resto de claves del CRM se leen igual que en el bot. Si el CRM está apagado, las herramientas de conversación solo miran `data/conversaciones.json`.

```bash
cp mcp-server/.env.example mcp-server/.env
```

El ejemplo solo tiene placeholders (`REEMPLAZA_CON_TU_TOKEN`). No pongas el token en `args`: quedaría visible en la lista de procesos.

## Registrar el servidor

Sustituye la ruta y los placeholders. El comando es el mismo en los dos clientes.

### Claude Desktop

Archivo de configuración:

- macOS: `~/Library/Application Support/Claude/claude_desktop_config.json`
- Windows: `%APPDATA%\Claude\claude_desktop_config.json`
- Linux: `~/.config/Claude/claude_desktop_config.json`

```json
{
  "mcpServers": {
    "snoopy-whatsapp": {
      "command": "php",
      "args": ["/ruta/absoluta/al/repo/mcp-server/server.php"],
      "env": {
        "WHATSAPP_TOKEN": "REEMPLAZA_CON_TU_TOKEN",
        "PHONE_NUMBER_ID": "REEMPLAZA_CON_TU_PHONE_NUMBER_ID",
        "WA_WABA_ID": "REEMPLAZA_CON_TU_WABA_ID",
        "GRAPH_API_VERSION": "v27.0"
      }
    }
  }
}
```

Reinicia Claude Desktop. En el icono de herramientas debería aparecer `snoopy-whatsapp`.

### Cursor

En el proyecto, `.cursor/mcp.json`, o en la configuración global de MCP de Cursor:

```json
{
  "mcpServers": {
    "snoopy-whatsapp": {
      "command": "php",
      "args": ["/ruta/absoluta/al/repo/mcp-server/server.php"],
      "env": {
        "WHATSAPP_TOKEN": "REEMPLAZA_CON_TU_TOKEN",
        "PHONE_NUMBER_ID": "REEMPLAZA_CON_TU_PHONE_NUMBER_ID",
        "WA_WABA_ID": "REEMPLAZA_CON_TU_WABA_ID",
        "GRAPH_API_VERSION": "v27.0"
      }
    }
  }
}
```

Cursor arranca el proceso al abrir el proyecto. Los logs del servidor (no el protocolo) salen por stderr; stdout es solo JSON-RPC.

Para probarlo a mano, sin un cliente:

```bash
php mcp-server/server.php
```

Pega una línea y pulsa Enter (el proceso espera otra línea; ciérralo con Ctrl+D):

```json
{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"manual","version":"0"}}}
```

La respuesta es otra línea JSON, con `serverInfo.name` igual a `snoopy-whatsapp`.

## Herramientas

| Herramienta | Qué hace |
| --- | --- |
| `enviar_texto` | Envía un texto. Solo entra si el cliente escribió en las últimas 24 horas. |
| `enviar_plantilla` | Envía una plantilla por nombre, idioma y parámetros. También vale con la ventana cerrada, si está aprobada. |
| `listar_plantillas` | Lista las plantillas de la WABA y su estado (`APPROVED`, `PENDING`, `REJECTED`, `PAUSED`, `DISABLED`, …). |
| `listar_conversaciones` | Conversaciones recientes del almacén local (`data/conversaciones.json`). |
| `listar_handoffs_pendientes` | Clientes en modo humano todavía vigente y, si el CRM está activo, conversaciones en estado `pendiente`. |
| `ver_conversacion` | El estado de un número y el historial corto, más los mensajes del CRM si hay un id asociado. |

Cada una publica un `inputSchema` (JSON Schema). Si falta un campo o sobra uno, la herramienta devuelve `isError: true` con un texto que dice qué corregir, sin llamar a Meta.

### Ventana de 24 horas y errores de Meta

Meta solo acepta texto libre dentro de la ventana de atención: el cliente tiene que haberte escrito en las últimas 24 horas. Fuera de esa ventana hay que usar una plantilla aprobada.

Si Graph rechaza la llamada, el proceso no se cae. La herramienta responde con `isError: true` y un texto en español. Los dos códigos que más se ven:

- **131047** — ventana de 24 horas cerrada. No reintentes el texto; usa `enviar_plantilla`.
- **131042** — problema de pago o de elegibilidad de la cuenta. Revisa el método de pago en Meta Business Suite.

También se explican, entre otros, el token caducado (190), la falta de permiso (10), una plantilla que no existe o no coincide (132001, 132000, 132012), una plantilla en pausa o deshabilitada (132015, 132016) y un número no registrado (133010). El texto incluye el mensaje de Meta y el HTTP, nunca el token.

`listar_plantillas` recorre las páginas de `GET /{WABA_ID}/message_templates`. `enviar_plantilla` manda los parámetros del cuerpo en orden (`{{1}}`, `{{2}}`) o por nombre (`parametros_nombrados`), no las dos formas a la vez. No cubre encabezados de imagen, vídeo o documento ni botones con URL variable: `listar_plantillas` marca esas plantillas como no enviables por aquí.

### Conversaciones y handoffs

El bot guarda el estado de cada chat en `data/conversaciones.json` (modo humano, inactividad, nombre). Si `CRM_HABILITADO=1`, también hay un historial corto y, al elegir la opción 3, una conversación en el CRM.

Estas herramientas leen eso. No son el historial de la app de WhatsApp. No devuelven la cédula, el código de verificación ni el correo del flujo de perfil: esos campos viven en la misma sesión y se quedan fuera del texto. Listar no cierra el modo humano ni toma la conversación en el CRM. Si el CRM está apagado o no responde, el listado local sale igual y el error del CRM no incluye la cadena de conexión.

## Prompts de ejemplo

Con el servidor registrado, en el chat del asistente:

- «Lista las plantillas de la cuenta y dime cuáles están APPROVED y cuántas variables pide cada una.»
- «El cliente 573000000001 escribió hace una hora. Envíale: Hola, te escribo del equipo de Snoopy.»
- «La ventana de 24 horas ya se cerró. Envíale a 573000000001 la plantilla aviso_asesor en español con los parámetros Ana y 573000000001.»
- «¿Quién está esperando a un asesor ahora mismo?»
- «Muéstrame las conversaciones recientes y, de la de Ana, el último texto que guardó el bot.»

Los números de esos ejemplos son ficticios. El envío es real: el asistente usará el token de la cuenta.

## Pruebas

No llaman a Graph. Sustituyen la capa HTTP (`whatsapp_enviar_http` y `whatsapp_graph_get_http`) y, en el proceso hijo, activan `MCP_SIN_RED=1`.

```bash
php mcp-server/probar.php
```

Comprueban el saludo `initialize`, que `notifications/initialized` no robe la respuesta siguiente, `tools/list`, los errores JSON-RPC (`-32700`, `-32601`, `-32002`), la validación de argumentos, los códigos 131047, 131042 y 132001 como `isError`, el listado de plantillas con paginación, las conversaciones y los handoffs, y que stdout del proceso sea solo JSON-RPC (el arranque va a stderr). También comprueban que el token de prueba no aparece en la salida.

La suite del bot sigue siendo `php probar-menu.php`. Esta no la sustituye.

## Seguridad

- El token puede enviar WhatsApp en nombre del negocio y leer las conversaciones que el bot guardó. Registra el servidor solo en el Claude o el Cursor de quien opera el bot.
- No lo conectes al asistente que contesta solo a los clientes. Un mensaje entrante podría intentar que ese asistente use `enviar_texto`.
- No subas `.env` ni `mcp-server/.env`. Los logs del bot enmascaran datos de clientes; este servidor, además, no escribe el token en stdout ni en stderr.
- `server.php` sale enseguida si no es CLI. Aun así, no lo dejes público: en Apache vale el `.htaccess` de esta carpeta; en Nginx bloquea `/mcp-server/`.
- Las herramientas de lectura omiten cédula, OTP y correo del flujo de perfil. El número de WhatsApp del cliente sí sale: hace falta para poder escribirle después.

## English

This folder is a stdio MCP server for the Snoopy WhatsApp bot. It speaks newline-delimited JSON-RPC 2.0 (`initialize`, `notifications/initialized`, `tools/list`, `tools/call`) and reuses the bot's Cloud API client. Logs go to stderr; stdout is protocol only.

The official PHP SDK (`mcp/sdk`) needs PHP 8.2 and Composer. This repository has no Composer and the webhook still runs on PHP 7.4+, so the MCP server is a small PHP 8.1+ program with no dependencies. There is no Streamable HTTP transport: Claude Desktop and Cursor launch local servers over stdio.

Configuration is environment variables: `WHATSAPP_TOKEN`, `PHONE_NUMBER_ID`, `WA_WABA_ID`, `GRAPH_API_VERSION`. See `.env.example` for placeholders. Do not commit tokens or real phone numbers.

Register it with `php` and the absolute path to `server.php`, as in the JSON blocks above. `enviar_texto` only works inside Meta's 24-hour customer service window (error 131047). Outside that window use `enviar_plantilla`. Error 131042 means a payment or eligibility problem on the WhatsApp Business account. Both come back as tool results with `isError: true`.

```bash
php mcp-server/probar.php
```
