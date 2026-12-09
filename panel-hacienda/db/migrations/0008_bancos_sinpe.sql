-- 0008: Bancos > Transferencias SINPE MOVIL (deteccion de correos de notificacion del banco).
-- Aditiva e idempotente (solo crea 3 tablas nuevas; no toca ninguna existente). Rollback: db/rollback/0008_bancos_sinpe_rollback.sql
--   SINPE_CONFIG          reglas de deteccion/extraccion y datos IMAP (clave/valor; la contrasena IMAP va cifrada con la clave de /etc/lospaticas/smtp.key)
--   SINPE_TRANSFERENCIAS  transferencias detectadas (REFERENCIA unica; texto original del correo)
--   SINPE_BUZON_ESTADO    ultimo UID leido por cuenta/carpeta (el lector solo avanza, jamas borra ni mueve correos)
-- objetos: dbo.SINPE_CONFIG, dbo.SINPE_TRANSFERENCIAS, dbo.SINPE_TRANSFERENCIAS.UX_SINPE_TRANSF_REFERENCIA, dbo.SINPE_TRANSFERENCIAS.UX_SINPE_TRANSF_UID, dbo.SINPE_TRANSFERENCIAS.IX_SINPE_TRANSF_FECHA, dbo.SINPE_BUZON_ESTADO
IF OBJECT_ID('dbo.SINPE_CONFIG', 'U') IS NULL
CREATE TABLE dbo.SINPE_CONFIG (
    CLAVE          varchar(60)    NOT NULL CONSTRAINT PK_SINPE_CONFIG PRIMARY KEY,
    VALOR          nvarchar(max)  NULL,
    ACTUALIZADO    datetime2(0)   NOT NULL CONSTRAINT DF_SINPE_CONFIG_ACT DEFAULT (SYSDATETIME()),
    ACTUALIZADO_POR nvarchar(60)  NULL
);
GO
IF OBJECT_ID('dbo.SINPE_TRANSFERENCIAS', 'U') IS NULL
CREATE TABLE dbo.SINPE_TRANSFERENCIAS (
    ID               bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_SINPE_TRANSFERENCIAS PRIMARY KEY,
    REFERENCIA       varchar(60)    NULL,        -- unica (indice filtrado); NULL solo si no se pudo extraer (ESTADO = revisar)
    TELEFONO         varchar(30)    NULL,        -- parcial, tal como viene en el correo (6******7)
    MONTO            decimal(18,2)  NULL,
    MONEDA           varchar(10)    NULL,        -- CRC / USD
    CONCEPTO         nvarchar(300)  NULL,
    CLIENTE          nvarchar(200)  NULL,        -- cliente destinatario ("Estimado Cliente ...")
    FECHA_APLICACION datetime2(0)   NULL,        -- fecha + hora de aplicacion segun el banco (hora Costa Rica)
    FECHA_CORREO     datetime2(0)   NULL,        -- recepcion del correo en el buzon
    REMITENTE        nvarchar(400)  NULL,
    ASUNTO           nvarchar(500)  NULL,
    CUENTA           nvarchar(254)  NULL,        -- buzon IMAP
    CARPETA          nvarchar(200)  NULL,
    UIDVALIDITY      bigint         NULL,
    UID              bigint         NULL,
    MESSAGE_ID       varchar(400)   NULL,
    ESTADO           varchar(12)    NOT NULL CONSTRAINT DF_SINPE_TRANSF_ESTADO DEFAULT ('ok'),   -- ok | revisar (faltan campos)
    FALTANTES        varchar(200)   NULL,        -- campos que las reglas no pudieron extraer
    TEXTO_ORIGINAL   nvarchar(max)  NULL,        -- texto plano del correo (si era HTML, ya convertido)
    ES_PRUEBA        bit            NOT NULL CONSTRAINT DF_SINPE_TRANSF_PRUEBA DEFAULT (0),
    FECHA_REGISTRO   datetime2(0)   NOT NULL CONSTRAINT DF_SINPE_TRANSF_REG DEFAULT (SYSDATETIME())
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.SINPE_TRANSFERENCIAS') AND name = 'UX_SINPE_TRANSF_REFERENCIA')
    CREATE UNIQUE NONCLUSTERED INDEX UX_SINPE_TRANSF_REFERENCIA ON dbo.SINPE_TRANSFERENCIAS (REFERENCIA) WHERE REFERENCIA IS NOT NULL;
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.SINPE_TRANSFERENCIAS') AND name = 'UX_SINPE_TRANSF_UID')
    CREATE UNIQUE NONCLUSTERED INDEX UX_SINPE_TRANSF_UID ON dbo.SINPE_TRANSFERENCIAS (CUENTA, CARPETA, UIDVALIDITY, UID) WHERE UID IS NOT NULL;
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.SINPE_TRANSFERENCIAS') AND name = 'IX_SINPE_TRANSF_FECHA')
    CREATE NONCLUSTERED INDEX IX_SINPE_TRANSF_FECHA ON dbo.SINPE_TRANSFERENCIAS (FECHA_APLICACION DESC, ID DESC);
GO
IF OBJECT_ID('dbo.SINPE_BUZON_ESTADO', 'U') IS NULL
CREATE TABLE dbo.SINPE_BUZON_ESTADO (
    CUENTA       nvarchar(254) NOT NULL,
    CARPETA      nvarchar(200) NOT NULL,
    UIDVALIDITY  bigint        NOT NULL,
    ULTIMO_UID   bigint        NOT NULL CONSTRAINT DF_SINPE_BUZON_UID DEFAULT (0),
    ACTUALIZADO  datetime2(0)  NOT NULL CONSTRAINT DF_SINPE_BUZON_ACT DEFAULT (SYSDATETIME()),
    CONSTRAINT PK_SINPE_BUZON_ESTADO PRIMARY KEY (CUENTA, CARPETA)
);
GO
