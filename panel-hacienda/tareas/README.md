# Tareas programadas

Timers systemd (OnCalendar en America/Costa_Rica). El horario vigente se guarda en un drop-in
`/etc/systemd/system/<unidad>.timer.d/horario.conf` y se cambia desde el panel
(`#/tareas`), sin alterar si el timer está habilitado o no.

| id | horario por defecto | unidad | servidor |
|---|---|---|---|
| caja_correo | diaria 17:15 | paticas-caja-correo.timer | pat-php-app01 |
| mensajeria_update | diaria 17:28 | paticas-mensajeria-update.timer | pat-php-app01 |
| prefacturas_update | diaria 17:48 | paticas-prefacturas-update.timer | pat-php-app01 |
| actividades_comerciales | cada 30 min (solo clientes nuevos o con reintento vencido; ver abajo) | paticas-actividades-comerciales.timer | pat-php-app01 |
| backup_inventario | diaria 18:00 | paticas-backup-inventario.timer | pat-sql-web01 |
| codigo_respaldo | cada 6 horas, minuto 20 | paticas-codigo-respaldo.timer | pat-php-app01 |

Control desde el panel vía `paticas-tareas-ctl` (sudoers exacto, incluida la acción `schedule <token>`).
El respaldo se controla desde .106 con la llave `/etc/lospaticas/ssh/paticas-backup-inventario`
y el comando forzado en .100 (`paticas-backup-ctl`).
`schedule` solo escribe el drop-in y hace `daemon-reload` (si el timer ya está activo, recálcula la próxima ejecución).
No habilita, no deshabilita y no arranca el servicio.
Desde el panel (php-fpm con ProtectSystem=full) el drop-in se escribe con systemd-run, porque /etc es de solo lectura incluso tras sudo.

## Actividades comerciales (`actividades_comerciales`)
Script: `web_paticas_v2/FacturaElectronica/Utils/ActualizadorActividadComercial.php` (+ `ActividadComercialLib.php`). Log: `/var/log/lospaticas/actividades-comerciales.log` (logrotate semanal, 8 copias).
- Selecciona clientes sin actividad (vacía o `000000`) **nunca intentados o con `ProximoIntento` vencido** (tabla `ClientesNoEncontrados`, migración 0009: `Motivo`, `HttpStatus`, `Detalle`, `Intentos`, `FallosTemporales`, `ProximoIntento`, `IdentificacionNorm`; `FechaIntento` = último intento).
- Normaliza la cédula (solo dígitos, ceros de más a la izquierda, largo por TIPO_NIT: 01=9, 02=10, 03=11–12, 04=10) sin tocar `CLIENTES.cedula`; las inválidas no llaman a la API.
- Reintentos: `desinscrito`, `no_inscrito`, `no_encontrado_404`, `identificacion_invalida`, `dimex_nite`, `generico` → 30 días; `sin_actividad_P` y `otro` → 7 días; `error_temporal` (timeout, 403, 429, 5xx) → 30 min, 1 h, 2 h… tope 24 h. Cambiar la cédula en CLIENTES la vuelve a consultar de inmediato (la llave es la cédula).
- Backoff ante 429/403/5xx/timeout: exponencial 2, 4, 8, 16, 32, 60 s (+ jitter, respeta `Retry-After`); ritmo de 1 consulta/s que se alenta si Hacienda limita; tras 5 clientes seguidos con error temporal se corta la corrida.
- Orden: nunca intentados (más nuevos primero), legado sin clasificar, temporales, resto por vencimiento.
- Corte: el script termina solo a los 25 min (retoma en la siguiente corrida); systemd `TimeoutStartSec=40min` es solo el tope duro. (Antes: `TimeoutStartSec=4min` pensado para el timer de 5 min con el script en bucle.)
- Panel (solo admin): `api.php?a=actividades_resumen` → % real = con actividad / clientes válidos; se excluyen del denominador `desinscrito`, `no_inscrito`, `no_encontrado_404`, `dimex_nite`, `identificacion_invalida`, `generico`. Siguen contando `sin_actividad_P`, `otro`, temporales y no consultados.
- Estado de la última corrida: `/var/lib/lospaticas/panel/actividades-ultima-corrida.json`.
- Rollback: `/home/administrator/actividades/rollback.sh` (restaura archivos; el SQL de la migración está en `db/rollback/0009_*`).
