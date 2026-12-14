# Snoopy — Agente de WhatsApp Business (Cloud API + PHP)

Bot de atención en WhatsApp escrito en **PHP puro** (sin frameworks ni Composer) sobre la **WhatsApp Cloud API** de Meta. Recibe los mensajes en un webhook, responde un menú fijo al instante y encadena flujos reales de negocio: consulta de perfil con verificación por código (SMS o correo), paso a un asesor humano y cierre por inactividad.

Este repositorio es un proyecto de portafolio. Los identificadores, números, dominios y claves que aparecen aquí son **ficticios**; para usarlo hay que copiar `.env.example` a `.env` y poner las credenciales propias.

También incluye un [servidor MCP](mcp-server/README.md) en PHP: expone el envío de textos y plantillas, el listado de plantillas de la cuenta y la lectura de conversaciones y handoffs como herramientas de un asistente (Claude Desktop o Cursor), por stdio, sin tocar el webhook.

**Autor:** José Ángel Agustín

## Funciones

- Menú de bienvenida en PHP (saludos, opciones 1, 2 y 3, y cualquier texto que no sea una opción).
- **Opción 2 — Consultar perfil:** pide la cédula, busca el registro en una API propia (por ejemplo SQL Server), envía un código de un solo uso y muestra el perfil. El código puede ir por **SMS**, **correo (turboSMTP)** o WhatsApp, con prioridad en lista (`correo,sms`). Controla vigencia, intentos, bloqueo y reenvíos. El código nunca se guarda en claro: solo un HMAC.
- Tras ver el perfil, el cliente puede escribir `otra` para consultar otra cédula (con un código nuevo) o `menu` para volver al inicio.
- **Opción 3 — Hablar con un asesor:** el bot se calla, avisa a uno o varios asesores y, si hace falta, usa la plantilla UTILITY `aviso_asesor` cuando está cerrada la ventana de 24 horas.
- Cierre manual del modo humano (`asesor.php`, protegido con clave) o retorno automático después de `ASESOR_HORAS_RETORNO` horas.
- **Inactividad:** un cron pregunta una sola vez «¿Sigues ahí?» y, si no hay respuesta, cierra la conversación una sola vez.
- **Módulo CRM opcional** (apagado por defecto): los asesores atienden desde un panel, con persistencia en SQL Server (`pdo_sqlsrv`), en una API HTTP propia o en un JSON de demostración.
- Reenvío opcional del texto libre a un asistente de IA (desactivado por defecto).
- **Servidor MCP** opcional (`mcp-server/`): las mismas operaciones de envío, plantillas y lectura de conversaciones, como herramientas de un asistente. No forma parte del webhook.
- Suite de pruebas locales (`probar-menu.php`) que no llama a Graph API. El servidor MCP tiene la suya (`php mcp-server/probar.php`).

## Stack

- PHP 7.4+ (también 8.x), extensiones `curl` y, recomendado, `mbstring`.
- WhatsApp Cloud API / Graph API **v27.0**.
- Almacén de conversaciones en JSON (`data/`, con `flock`) y, si se activa el CRM, SQL Server, HTTP o archivo.
- Envío de correo: API HTTP de turboSMTP (recomendado) o SMTP nativo, sin PHPMailer.
- SMS: Twilio, proveedor HTTP genérico, o `log` para pruebas.
- Servidor con HTTPS (Apache o Nginx). En local: `php -S` + un túnel como ngrok.

## Arquitectura
```mermaid
flowchart TD
  A[Cliente en WhatsApp] -->|mensaje| B[Meta Cloud API]
  B -->|POST /webhook.php| C[webhook.php]
  C --> D{Firma X-Hub-Signature-256}
  D -->|inválida| E[HTTP 403]
  D -->|válida| F{¿Qué escribió?}
  F -->|saludo, menú u opción 1| G[respuestas.php]
  F -->|opción 2: perfil| H[perfil.php]
  H -->|OTP por SMS| I[sms.php]
  H -->|OTP por correo| J[correo.php]
  J --> K[API turboSMTP]
  H -->|cédula / perfil| L[API de perfil del negocio]
  F -->|opción 3: asesor| M[conversaciones.php]
  M -->|aviso al asesor| N[Plantilla UTILITY aviso_asesor]
  M -->|opcional| O[crm/hooks.php]
  O --> P[SQL Server / API HTTP / JSON demo]
  Q["Cron */2 inactividad.php"] --> M
  R[asesor.php] -->|cierre manual| M
  G --> S[whatsapp.php]
  H --> S
  M --> S
  S -->|Graph API v27.0| B
  B --> A
```

`webhook.php` responde 200 lo antes posible. Valida el GET de verificación de Meta y, en cada POST, la cabecera `X-Hub-Signature-256` con un HMAC-SHA256 del cuerpo crudo y el `APP_SECRET`. Ignora los eventos que solo traen `statuses` (enviado, entregado, leído). Contesta desde el `phone_number_id` que viene en el evento y cita el mensaje original.

## Estructura de archivos

| Archivo | Qué hace |
| --- | --- |
| `.env.example` | Plantilla de variables. Cópiala a `.env` y rellena tus valores. |
| `config.php` | Carga el `.env` (sin `getenv`) y expone la configuración. |
| `webhook.php` | GET de verificación y POST de eventos. |
| `whatsapp.php` | `enviarTexto()` y `enviarPlantilla()` hacia Graph API con cURL. |
| `respuestas.php` | Menú fijo (opciones 1, 2, 3 y saludos). |
| `perfil.php` | Opción 2: cédula, código y perfil desde tu API. |
| `sms.php` | Envío del código por SMS (Twilio, HTTP o `log`). |
| `correo.php` | Envío del código por correo (API de turboSMTP o SMTP nativo). |
| `probar-correo.php` | Prueba el envío desde el navegador. Protégelo con clave y **bórralo** después. |
| `smtp-falso.php` | Servidor SMTP de pruebas, usado por `probar-menu.php`. |
| `conversaciones.php` | Estado de cada chat (modo humano e inactividad) en `data/`. |
| `asesor.php` | Cierra el modo humano (`accion=cerrar`, protegido con `ADMIN_CLAVE`). |
| `inactividad.php` | Cron: un aviso de «¿Sigues ahí?» y un cierre si no hay respuesta. |
| `crm/` | Chat del CRM (opcional): `esquema.sql`, `bd.php`, `hooks.php`, `api/` (incluye plantillas) y `panel-ejemplo.php`. |
| `probar-menu.php` | Pruebas locales de la lógica, sin llamar a Graph. **No lo dejes público.** |
| [`mcp-server/`](mcp-server/README.md) | Servidor MCP (stdio) que expone el bot como herramientas de un asistente. PHP 8.1+, sin Composer. |
| `debug.php` | Diagnóstico puntual. **No lo dejes público.** |
| `data/` | JSON de conversaciones (protegido con `.htaccess`). |
| `logs/` | `whatsapp.log` y los `wamid` ya procesados. |

## Instalación

```bash
git clone https://github.com/josagu-star/snoopy-whatsapp-bot.git
cd snoopy-whatsapp-bot
cp .env.example .env
```

Edita `.env` y rellena al menos:

- `WHATSAPP_TOKEN` — token permanente (usuario del sistema en Meta Business).
- `PHONE_NUMBER_ID` — el Phone number ID del panel, no el número `+57…`.
- `VERIFY_TOKEN` — una cadena que tú inventas; la misma se pega en el webhook de Meta.
- `APP_SECRET` — App Secret de la app (Configuración → Básico). Si lo dejas vacío, **no** se valida `X-Hub-Signature-256` (solo aceptable en pruebas locales).
- `ADMIN_CLAVE` — clave para `asesor.php`, el cron por HTTP y `probar-correo.php`.
- `ASESOR_TELEFONO` — uno o varios números (código de país, sin `+`), separados por coma.
- `ASESOR_PLANTILLA=aviso_asesor` y `ASESOR_PLANTILLA_IDIOMA=es` cuando la plantilla esté aprobada.

Sube el proyecto a un hosting con PHP 7.4+ y HTTPS, o sírvelo en local:

```bash
php -S 0.0.0.0:8080
```

En otra terminal, un túnel (por ejemplo [ngrok](https://ngrok.com/)):

```bash
ngrok http 8080
```

El callback queda en `https://xxxx.ngrok-free.app/webhook.php`. Puedes comprobar la verificación a mano:

```bash
curl -i "https://xxxx.ngrok-free.app/webhook.php?hub.mode=subscribe&hub.verify_token=EL_MISMO_DE_TU_ENV&hub.challenge=12345"
```

Debes recibir HTTP 200 y el cuerpo `12345`.

## Configuración en Meta

1. **App.** En [Meta for Developers](https://developers.facebook.com/) crea una app tipo Business y agrégale el producto WhatsApp (Cloud API).
2. **Número y WABA.** En WhatsApp → Configuración de la API agrega el número (tiene que poder recibir un SMS o una llamada y no puede seguir activo en la app de WhatsApp, salvo coexistencia). Anota el *Phone number ID* y el *WhatsApp Business Account ID*. Suscribe la app a la WABA y registra el número con un PIN de 6 dígitos; guarda el PIN fuera del repositorio (por ejemplo en `private/`, que está en `.gitignore`).
3. **Token permanente.** En Meta Business Suite → Configuración de empresa → Usuarios → **Usuarios del sistema**, crea uno administrador, asígnale la app y la WABA con control total, y genera un token que no caduque con `whatsapp_business_messaging` y `whatsapp_business_management`. Comprueba con `debug_token` que sea de tipo `SYSTEM_USER`. Trátalo como una contraseña.
4. **Webhook.** En la app, Callback URL = `https://TU-DOMINIO/webhook.php`. Verify token = el valor de `VERIFY_TOKEN`. Meta enviará un GET; `webhook.php` devolverá el `hub.challenge` si coincide.
5. **Suscripción.** Suscríbete al campo **`messages`**. Sin eso no llegan los mensajes entrantes.
6. **Plantilla `aviso_asesor`.** Créala en WhatsApp Manager como categoría **UTILITY**, idioma `es`, y espera la aprobación. El cuerpo lleva dos parámetros: (1) nombre del cliente y (2) teléfono del cliente. Úsala cuando el aviso de texto libre falle con el error **131047** (el asesor no le ha escrito al número de negocio en las últimas 24 horas).
7. **Modo Live.** En modo desarrollo solo reciben y envían mensajes los administradores, desarrolladores y testers de la app. Para que un cliente real llegue al webhook, la app tiene que estar en modo **Live** (y el número, verificado). En Live también aplica la ventana de 24 horas y la política de plantillas.

Perfil visible (foto y nombre): WhatsApp Manager → Números de teléfono → Perfil. El nombre pasa por revisión de Meta.

## Cron de inactividad

Si el bot habló último y el cliente no responde:

1. A los `INACTIVIDAD_MINUTOS_AVISO` minutos (por defecto 10) envía **una sola vez**: «¿Sigues ahí?…». El aviso se marca en la conversación *antes* de enviarlo; si no se puede guardar el marcador, no se envía.
2. Si siguen sin responder, espera `INACTIVIDAD_MINUTOS_CIERRE` minutos más (por defecto 10, desde el aviso) y envía **una sola vez** el cierre. El siguiente mensaje del cliente arranca de cero, normalmente con el menú. El historial de WhatsApp no se borra.

Programación recomendada (cada 2 minutos):

```cron
*/2 * * * * php /ruta/inactividad.php
```

Sustituye `/ruta/` por la ruta absoluta del proyecto en el servidor. El script está pensado para CLI. Si se llama por HTTP, solo corre con `?clave=ADMIN_CLAVE` (comparada con `hash_equals`). El usuario del cron debe poder escribir en `data/` y `logs/`.

## Opción 2: perfil y código de verificación

El flujo se activa cuando `PERFIL_API_URL_BUSCAR` tiene una URL. Si está vacía, la opción 2 responde que estará disponible muy pronto.

1. El cliente escribe `2` o `perfil`. El bot pide la cédula (5 a 12 dígitos; se aceptan puntos, espacios o guiones).
2. Consulta tu API, obtiene el celular o el correo, genera un código de 6 dígitos (`random_int`) y lo envía por `OTP_CANAL`. En WhatsApp avisa con el destino enmascarado (`***0000` o `ju***@example.com`).
3. Código correcto: muestra los campos de `PERFIL_CAMPOS_MOSTRAR` y ofrece escribir `otra` o `menu`. Queda verificado durante `VERIFICACION_MINUTOS` (30 por defecto; `0` = no reutilizar).
4. Tres intentos fallidos bloquean 15 minutos. El código vence en 5. `reenviar` respeta un máximo de envíos por hora.

Los nombres de los campos se ajustan en el `.env` (`PERFIL_CAMPO_TELEFONO=Data.0.CELULAR`, `PERFIL_CAMPO_CORREO=Data.0.EMAIL`, `PERFIL_API_CUERPO_BUSCAR={"NIT_CEDULACNS":"{cedula}"}`, etc.) sin tocar el código. La autenticación puede ser `bearer`, `header`, `basic` o `none`.

**Correo (turboSMTP).** Con `OTP_CANAL=correo` y `CORREO_METODO=api` el bot hace un POST HTTPS a la API v2; no necesita que el hosting abra los puertos 25, 465 o 587. Las claves se crean en el panel de turboSMTP (Settings → Integrations → API Keys) con el permiso de envío por HTTP. El remitente debe ser de un dominio verificado (SPF y DKIM). `CORREO_METODO=smtp` queda como alternativa nativa, sin PHPMailer.

**SMS.** `SMS_PROVEEDOR=log` (pruebas, no envía), `twilio` o `http` (Hablame, LabsMobile, Onurix u otro, con la URL y el cuerpo que indique el proveedor).

## Chat del CRM (opcional)

Está apagado por defecto (`CRM_HABILITADO=0`). Apagado, el bot no toca ninguna base de datos. Si la BD falla, el bot sigue contestando y avisando al asesor por WhatsApp.

Cuando está activo y el cliente elige la opción 3, se crea una conversación (estado `PENDIENTE`), se vuelca un historial corto y el asesor puede tomarla, escribir y cerrarla desde `crm/api/` (Bearer `CRM_API_TOKEN`) o desde `crm/panel-ejemplo.php`.

Backends (`CRM_BD_TIPO`):

- `pdo` — SQL Server directo (`pdo_sqlsrv` + ODBC), tablas de `crm/esquema.sql`. Si las tablas tienen otro nombre, configura `CRM_BD_ESQUEMA` (por defecto `dbo`), `CRM_TABLA_CONVERSACIONES` (`wa_conversaciones`) y `CRM_TABLA_MENSAJES` (`wa_mensajes`).
- `http` — el bot hace POST a tu API con `{"op":"...","args":[...]}` y un token Bearer.
- `archivo` — JSON de demostración en `data/crm_demo.json` (no para producción).


Variables `.env` del módulo de plantillas: `WA_WABA_ID` (ID de la cuenta de WhatsApp Business) y `WA_PLANTILLA_HORAS_RETORNO` (24). Rutas del API del CRM: `conversaciones`, `mensajes`, `tomar`, `enviar`, `cerrar`, `plantillas` y `enviar_plantilla`; todas con `Authorization: Bearer CRM_API_TOKEN`.

#### Plantillas: escribirle al cliente con la ventana de 24 h cerrada

Dos endpoints extra para el panel. Necesitan `WA_WABA_ID` en el `.env` y que el `WHATSAPP_TOKEN` (usuario del sistema) tenga el permiso **`whatsapp_business_management`** además de `whatsapp_business_messaging`.

**`GET plantillas.php?idioma=es&categoria=UTILITY&refrescar=1`** lista las plantillas `APPROVED` de la WABA (`GET /{WABA_ID}/message_templates`, con paginación) y las guarda 10 minutos en `data/plantillas_cache.json`; `refrescar=1` fuerza la consulta a Meta. Por cada una devuelve `nombre`, `idioma`, `categoria`, `variables_cuerpo` (cuenta `{{1}}` y también `{{nombre}}`), `nombres_variables_cuerpo`, `variables_encabezado`, `tipo_encabezado`, `botones_url_variable`, `enviable` y `texto_muestra` (el BODY). Si Meta falla: 502 `meta_error`; sin `WA_WABA_ID`: 503 `falta_waba_id`.

```bash
curl -s -H "Authorization: Bearer $TOKEN" "$BASE/plantillas.php?idioma=es"
# {"ok":true,"total":1,"desde_cache":false,"actualizado":"2026-12-07T20:10:00Z","plantillas":[
#   {"nombre":"seguimiento","idioma":"es","categoria":"UTILITY","formato_parametros":"POSITIONAL",
#    "variables_cuerpo":2,"nombres_variables_cuerpo":["1","2"],"variables_encabezado":0,"tipo_encabezado":"NONE",
#    "botones_url_variable":false,"enviable":true,"motivo_no_enviable":null,
#    "texto_muestra":"Hola {{1}}, queremos saber cómo vas con tu póliza {{2}}.", ...}]}
```

**`POST enviar_plantilla.php`** envía una plantilla aprobada; **no aplica** el bloqueo de 24 h. Valida contra la lista (cacheada) que exista con ese idioma y que el número de variables coincida (si no, 400 `plantilla_invalida` con `detalle`). Las plantillas con encabezado de imagen/video/documento, botón de URL con variable, copiar código u OTP salen con `enviable: false` y no se pueden enviar por aquí.

```bash
curl -s -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"conversacion_id":12,"asesor_id":"7","asesor_nombre":"Laura","plantilla":"seguimiento","idioma":"es","variables":["Ana","P-123"],"idempotencia":"3f9a1c2e-0001"}' \
  "$BASE/enviar_plantilla.php"
# {"ok":true,"wamid":"wamid.HBg...","mensaje_id":31,"conversacion_id":18,"conversacion_nueva":true}
```

Reglas de estado:

- `en_atencion`: solo la puede usar el mismo asesor (403 `otro_asesor`).
- `pendiente`: la toma ese asesor automáticamente.
- `cerrada`, o solo `wa_id` sin conversación abierta: se crea una conversación **nueva** `en_atencion` asignada al asesor (la cerrada no se reabre; si el cliente ya tiene otra abierta se usa esa, nunca hay dos).
- Se activa el modo humano con un plazo de `WA_PLANTILLA_HORAS_RETORNO` (24 h) en vez de `ASESOR_HORAS_RETORNO` (2 h), porque el cliente puede tardar horas en contestar. Cuando contesta, su mensaje cae en esa conversación (no en Snoopy), la ventana de 24 h se abre y el plazo vuelve a la normalidad.
- El historial guarda el mensaje como saliente, autor `asesor`, tipo `template`, con el texto del cuerpo ya con las variables reemplazadas.
- Funciona igual con `CRM_BD_TIPO=pdo`, `http` y `archivo` (solo usa los métodos de `RepositorioCrm`).

El panel de ejemplo (`CRM_PANEL_DEMO=1`) no tiene login: úsalo solo en pruebas y déjalo en `0` después.

## Servidor MCP

Un asistente de escritorio puede usar la cuenta de WhatsApp como herramientas: enviar un texto (solo dentro de la ventana de 24 horas), enviar una plantilla aprobada, listar las plantillas de la WABA con su estado, y leer las conversaciones o los handoffs a un asesor que el bot ya guarda. El proceso habla [MCP](https://modelcontextprotocol.io) por stdin/stdout. No abre un puerto y no sustituye a `webhook.php`.

La guía de variables, el JSON para Claude Desktop y Cursor, los prompts de ejemplo y el porqué de no usar el SDK oficial están en [mcp-server/README.md](mcp-server/README.md).

```bash
php mcp-server/probar.php
```

Esa suite no llama a Graph. Comprueba el saludo del protocolo y `tools/list`.

## Pruebas

La suite cubre el menú, el modo asesor, la plantilla `aviso_asesor`, la inactividad, el flujo de perfil (SMS y correo), la firma del webhook y el CRM en modo archivo/HTTP simulado. No llama a Graph ni a turboSMTP reales.

```bash
php probar-menu.php
php mcp-server/probar.php
```

Después de probar el correo en el servidor (`probar-correo.php?clave=TU_ADMIN_CLAVE`), **borra ese archivo**. Tampoco dejes públicos `probar-menu.php` ni `debug.php`.

## Notas de seguridad

- **No subir el `.env`** ni tokens, claves o datos de clientes a un repositorio. Este proyecto incluye un `.gitignore` para `.env`, `data/*.json`, `logs/` y `private/`. El `.env` de `mcp-server/` tampoco se sube: el servidor MCP usa las mismas credenciales.
- El servidor MCP puede enviar mensajes reales y leer conversaciones. Regístralo solo en el asistente de quien opera el bot, no en el que contesta solo a los clientes. `mcp-server/server.php` no debe quedar público (en Apache lo niega su `.htaccess`; en Nginx bloquea `/mcp-server/`).
- **Rota** el token de WhatsApp, `ADMIN_CLAVE`, `CRM_API_TOKEN` y las claves de turboSMTP si alguna vez se filtraron.
- Deja `APP_SECRET` configurado en producción para validar **`X-Hub-Signature-256`**. Sin él, cualquiera que adivine la URL puede enviar eventos falsos.
- `CRM_PANEL_DEMO=0` en producción. El token de la API del CRM es de servidor a servidor: no lo pongas en JavaScript.
- Borra `probar-correo.php`, `probar-menu.php` y `debug.php` del servidor público (o deja esos PHP fuera del document root).
- La carpeta `data/` debe ser escribible por el usuario de PHP y del cron, y no pública: el `.htaccess` incluido niega el acceso HTTP. En Nginx, bloquea `/data/` y `/logs/` a propósito. Un umask o `chmod 0666` en los JSON evita que un usuario de FTP y `apache` se pisen los permisos.
- Los logs enmascaran cédulas, celulares y correos. Nunca registran el código OTP ni los secretos.
- Las consultas a SQL usan parámetros; el panel pinta el texto con `textContent`.
- En modo desarrollo de la app, un número que no sea tester no llegará al webhook: no es un fallo del bot.

## Licencia

[MIT](LICENSE) © 2026 José Ángel Agustín

## Documentación oficial

- [Crear el endpoint del webhook](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/create-webhook-endpoint)
- [Referencia del webhook `messages`](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/)
- [Enviar mensajes](https://developers.facebook.com/docs/whatsapp/cloud-api/guides/send-messages)
- [Business-scoped user IDs](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids)
- [Changelog de Graph API](https://developers.facebook.com/docs/graph-api/changelog/)
