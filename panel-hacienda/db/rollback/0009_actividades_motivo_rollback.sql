-- Rollback de 0009 (Actividades comerciales > clasificacion de fallos). OJO: se pierden Motivo, Intentos, ProximoIntento, etc.
-- (las columnas FechaIntento e Identificacion originales no se tocan). Ejecutar solo con confirmacion.
-- Antes de ejecutarlo hay que volver el script ActualizadorActividadComercial.php a la version anterior (no usa estas columnas, pero la nueva si).
-- Tambien hay que quitar la fila de dbo.PANEL_MIGRACIONES para que la migracion pueda volver a aplicarse.
IF EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.ClientesNoEncontrados') AND name = 'IX_ClientesNoEncontrados_Proximo')
    DROP INDEX IX_ClientesNoEncontrados_Proximo ON dbo.ClientesNoEncontrados;
GO
IF OBJECT_ID('dbo.DF_CNE_Intentos', 'D') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP CONSTRAINT DF_CNE_Intentos;
GO
IF OBJECT_ID('dbo.DF_CNE_FallosTemp', 'D') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP CONSTRAINT DF_CNE_FallosTemp;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'Motivo') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN Motivo;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'HttpStatus') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN HttpStatus;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'Detalle') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN Detalle;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'Intentos') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN Intentos;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'FallosTemporales') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN FallosTemporales;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'ProximoIntento') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN ProximoIntento;
GO
IF COL_LENGTH('dbo.ClientesNoEncontrados', 'IdentificacionNorm') IS NOT NULL ALTER TABLE dbo.ClientesNoEncontrados DROP COLUMN IdentificacionNorm;
GO
IF OBJECT_ID('dbo.PANEL_MIGRACIONES', 'U') IS NOT NULL DELETE FROM dbo.PANEL_MIGRACIONES WHERE NOMBRE = '0009_actividades_motivo.sql';
GO
