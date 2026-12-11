/*
  Chat del CRM para el bot Snoopy (WhatsApp) - esquema para SQL Server 2016+.

  Cómo usarlo:
    1) Crea (o elige) la base de datos del CRM.
    2) Ejecuta este archivo completo (SSMS, Azure Data Studio o sqlcmd).
    3) Es seguro correrlo dos veces: solo crea lo que falta.

  Todas las fechas se guardan en UTC (DATETIME2). La API las devuelve en
  formato ISO 8601 con "Z" (ej. 2026-12-04T21:24:00Z); conviértelas a la
  hora local de Bogotá (UTC-5) en la pantalla.

  Estados de wa_conversaciones.estado:
    pendiente   - el cliente eligió "3. Hablar con un asesor" y nadie la tomó.
    en_atencion - un asesor la tomó (asesor_id).
    cerrada     - terminó; Snoopy vuelve a atender al cliente.
  Solo puede haber UNA conversación abierta (pendiente o en_atencion) por cliente.

  Si renombraste las tablas, no hace falta cambiar este archivo: deja las
  tablas como están y pon los nombres en el .env (CRM_BD_ESQUEMA,
  CRM_TABLA_CONVERSACIONES y CRM_TABLA_MENSAJES). Por defecto el bot
  usa dbo.wa_conversaciones y dbo.wa_mensajes.
*/

IF OBJECT_ID(N'dbo.wa_conversaciones', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.wa_conversaciones (
        id                    BIGINT         IDENTITY(1,1) NOT NULL CONSTRAINT PK_wa_conversaciones PRIMARY KEY,
        wa_id                 NVARCHAR(160)  NOT NULL,   -- teléfono (573001112233) o BSUID (CO.123...)
        nombre                NVARCHAR(150)  NULL,       -- nombre del perfil de WhatsApp
        estado                VARCHAR(20)    NOT NULL CONSTRAINT DF_wa_conv_estado DEFAULT 'pendiente',
        asesor_id             NVARCHAR(64)   NULL,       -- id del usuario del CRM que la tomó
        asesor_nombre         NVARCHAR(150)  NULL,
        creada                DATETIME2(0)   NOT NULL CONSTRAINT DF_wa_conv_creada DEFAULT SYSUTCDATETIME(),
        actualizada           DATETIME2(0)   NOT NULL CONSTRAINT DF_wa_conv_actualizada DEFAULT SYSUTCDATETIME(),
        tomada_en             DATETIME2(0)   NULL,
        cerrada_en            DATETIME2(0)   NULL,
        cerrada_por           VARCHAR(20)    NULL,       -- asesor | cliente | timeout | admin
        ultimo_mensaje        NVARCHAR(200)  NULL,       -- vista previa para la lista
        ultimo_mensaje_fecha  DATETIME2(0)   NULL,
        ultimo_entrante_fecha DATETIME2(0)   NULL,       -- último mensaje del cliente: base de la ventana de 24 h
        CONSTRAINT CK_wa_conv_estado CHECK (estado IN ('pendiente', 'en_atencion', 'cerrada'))
    );
END
GO

IF OBJECT_ID(N'dbo.wa_mensajes', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.wa_mensajes (
        id               BIGINT         IDENTITY(1,1) NOT NULL CONSTRAINT PK_wa_mensajes PRIMARY KEY,
        conversacion_id  BIGINT         NOT NULL CONSTRAINT FK_wa_mensajes_conv FOREIGN KEY REFERENCES dbo.wa_conversaciones(id),
        direccion        VARCHAR(10)    NOT NULL,        -- entrante (cliente->nosotros) | saliente
        autor            VARCHAR(10)    NOT NULL,        -- cliente | bot | asesor
        texto            NVARCHAR(MAX)  NULL,
        tipo             VARCHAR(30)    NOT NULL CONSTRAINT DF_wa_msj_tipo DEFAULT 'text',
        wamid            NVARCHAR(200)  NULL,            -- id del mensaje en WhatsApp
        estado_entrega   VARCHAR(12)    NULL,            -- enviado | entregado | leido | fallido (solo salientes)
        error_entrega    NVARCHAR(300)  NULL,
        asesor_id        NVARCHAR(64)   NULL,            -- quién lo escribió, si autor = asesor
        fecha            DATETIME2(0)   NOT NULL CONSTRAINT DF_wa_msj_fecha DEFAULT SYSUTCDATETIME(),
        CONSTRAINT CK_wa_msj_direccion CHECK (direccion IN ('entrante', 'saliente')),
        CONSTRAINT CK_wa_msj_autor CHECK (autor IN ('cliente', 'bot', 'asesor'))
    );
END
GO

/* Una sola conversación abierta por cliente (evita duplicados si llegan dos mensajes a la vez). */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_wa_conv_abierta_por_cliente' AND object_id = OBJECT_ID(N'dbo.wa_conversaciones'))
    CREATE UNIQUE INDEX UX_wa_conv_abierta_por_cliente
        ON dbo.wa_conversaciones (wa_id)
        WHERE estado IN ('pendiente', 'en_atencion');
GO

/* Lista del panel: filtrar por estado y ordenar por actividad. */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_wa_conv_estado_actualizada' AND object_id = OBJECT_ID(N'dbo.wa_conversaciones'))
    CREATE INDEX IX_wa_conv_estado_actualizada
        ON dbo.wa_conversaciones (estado, actualizada DESC)
        INCLUDE (wa_id, nombre, asesor_id, ultimo_mensaje);
GO

/* Polling de mensajes: WHERE conversacion_id = ? AND id > ? ORDER BY id */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_wa_msj_conv_id' AND object_id = OBJECT_ID(N'dbo.wa_mensajes'))
    CREATE INDEX IX_wa_msj_conv_id
        ON dbo.wa_mensajes (conversacion_id, id);
GO

/* Estados de entrega: buscar por wamid, y no repetir el mismo wamid. */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_wa_msj_wamid' AND object_id = OBJECT_ID(N'dbo.wa_mensajes'))
    CREATE UNIQUE INDEX UX_wa_msj_wamid
        ON dbo.wa_mensajes (wamid)
        WHERE wamid IS NOT NULL;
GO
