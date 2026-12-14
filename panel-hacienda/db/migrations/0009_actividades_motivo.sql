-- 0009: Actividades comerciales > clasificacion de fallos en dbo.ClientesNoEncontrados.
-- Aditiva e idempotente (solo AGREGA columnas nullable o con default y un indice; no modifica ni borra datos existentes).
-- Rollback: db/rollback/0009_actividades_motivo_rollback.sql
--   Motivo             desinscrito | no_inscrito | sin_actividad_P | no_encontrado_404 | identificacion_invalida | dimex_nite | generico | error_temporal | otro | resuelto
--   HttpStatus         ultimo estado HTTP de Hacienda (NULL si no se llamo a la API; 0 = sin respuesta/timeout)
--   Detalle            texto corto del ultimo intento (sin datos personales)
--   Intentos           total de consultas hechas a esa identificacion desde esta migracion
--   FallosTemporales   fallos temporales seguidos (base del backoff creciente); vuelve a 0 con un resultado definitivo
--   ProximoIntento     hora Costa Rica; NULL = nunca clasificada (se consulta en la siguiente corrida)
--   IdentificacionNorm identificacion normalizada que se envio a Hacienda (CLIENTES.cedula no se modifica)
-- FechaIntento (ya existia) = fecha del ultimo intento.
-- objetos: dbo.ClientesNoEncontrados, dbo.ClientesNoEncontrados.IX_ClientesNoEncontrados_Proximo
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'Motivo') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD Motivo varchar(30) NULL;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'HttpStatus') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD HttpStatus int NULL;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'Detalle') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD Detalle nvarchar(200) NULL;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'Intentos') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD Intentos int NOT NULL CONSTRAINT DF_CNE_Intentos DEFAULT (0);
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'FallosTemporales') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD FallosTemporales int NOT NULL CONSTRAINT DF_CNE_FallosTemp DEFAULT (0);
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'ProximoIntento') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD ProximoIntento datetime NULL;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'IdentificacionNorm') IS NULL
    ALTER TABLE dbo.ClientesNoEncontrados ADD IdentificacionNorm varchar(20) NULL;
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.ClientesNoEncontrados') AND name = 'IX_ClientesNoEncontrados_Proximo')
    CREATE NONCLUSTERED INDEX IX_ClientesNoEncontrados_Proximo ON dbo.ClientesNoEncontrados (ProximoIntento) INCLUDE (Motivo);
GO
