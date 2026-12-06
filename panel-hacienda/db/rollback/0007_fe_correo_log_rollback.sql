-- ROLLBACK de 0007 (borra la tabla y su bitácora SMTP). Ejecutar solo si se quiere deshacer el cambio.
-- Después: DELETE FROM dbo.PANEL_MIGRACIONES WHERE NOMBRE = '0007_fe_correo_log.sql'  (para que el panel no la marque aplicada)
IF OBJECT_ID('dbo.FE_CORREO_LOG', 'U') IS NOT NULL DROP TABLE dbo.FE_CORREO_LOG;
