-- 0007: Bitácora SMTP por comprobante (conversación completa con el servidor de correo en cada envío al cliente).
-- Idempotente y aditiva (solo crea una tabla nueva). Rollback: db/rollback/0007_fe_correo_log_rollback.sql
-- objetos: dbo.FE_CORREO_LOG, dbo.FE_CORREO_LOG.IX_FE_CORREO_LOG_DOC
IF OBJECT_ID('dbo.FE_CORREO_LOG', 'U') IS NULL
CREATE TABLE dbo.FE_CORREO_LOG (
    ID             bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_FE_CORREO_LOG PRIMARY KEY,
    FECHA_HORA     datetime2(0)   NOT NULL CONSTRAINT DF_FE_CORREO_LOG_FECHA DEFAULT (SYSDATETIME()),
    TIPO_DOC       nvarchar(4)    NULL,
    NUMERO_DOC     nvarchar(50)   NOT NULL,
    SELLO_SAT      nvarchar(60)   NULL,
    DESTINATARIOS  nvarchar(500)  NULL,
    ASUNTO         nvarchar(300)  NULL,
    RESULTADO      varchar(10)    NOT NULL,   -- OK | ERROR
    ENVIADOS       int            NULL,       -- destinatarios aceptados por el servidor
    FALLIDOS       nvarchar(500)  NULL,       -- destinatarios rechazados
    ERROR_MSG      nvarchar(1000) NULL,
    SMTP_SERVIDOR  nvarchar(120)  NULL,       -- host:puerto
    SMTP_CODIGO    varchar(10)    NULL,       -- codigo de la respuesta clave (tras DATA, o el primer error)
    SMTP_RESPUESTA nvarchar(500)  NULL,
    DURACION_MS    int            NULL,
    RUN_ID         nvarchar(36)   NULL,
    LOG            nvarchar(MAX)  NULL        -- conversacion SMTP (>> cliente, << servidor), credenciales ocultas
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.FE_CORREO_LOG') AND name = 'IX_FE_CORREO_LOG_DOC')
    CREATE NONCLUSTERED INDEX IX_FE_CORREO_LOG_DOC ON dbo.FE_CORREO_LOG (NUMERO_DOC, TIPO_DOC, FECHA_HORA DESC);
GO
