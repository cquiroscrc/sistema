-- Rollback de 0008 (Bancos > SINPE). OJO: borra las transferencias SINPE ya guardadas y la configuracion (incluida la contrasena IMAP cifrada).
-- Ejecutar solo con confirmacion. Tambien hay que quitar la fila de dbo.PANEL_MIGRACIONES para que la migracion pueda volver a aplicarse.
IF OBJECT_ID('dbo.SINPE_BUZON_ESTADO', 'U') IS NOT NULL DROP TABLE dbo.SINPE_BUZON_ESTADO;
IF OBJECT_ID('dbo.SINPE_TRANSFERENCIAS', 'U') IS NOT NULL DROP TABLE dbo.SINPE_TRANSFERENCIAS;
IF OBJECT_ID('dbo.SINPE_CONFIG', 'U') IS NOT NULL DROP TABLE dbo.SINPE_CONFIG;
GO
IF OBJECT_ID('dbo.PANEL_MIGRACIONES', 'U') IS NOT NULL DELETE FROM dbo.PANEL_MIGRACIONES WHERE NOMBRE = '0008_bancos_sinpe.sql';
GO
