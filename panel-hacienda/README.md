# Panel Hacienda y corte del envío de comprobantes (api44)

## Componentes en pat-php-app01 (172.16.12.106)
- Código: `/var/www/lospaticas/sistema/fe/API/api44` (git). El envío es CLI: `php8.5 fe/API/api44/contrib/admin/admin.php`
  (en Windows lo ejecutaba una tarea programada cada ~1 minuto: hay una sesión de BITACORA cada ~63 s).
- Datos (fuera de git, solo www-data): `api44/files/` (certificados .p12, plantillas), `api44/logs/sender.log`, `fe/API/api/errors/_errors.log`.
- Certificado de producción: `api44/files/certificado/310109035837.p12` (abre con el PIN de producción guardado en la BD; vence 2027-10-20).
- XML/PDF generados: `/var/lib/lospaticas/fe/DEData`.
- systemd: `paticas-hacienda-sender.service` (oneshot, usuario www-data, flock) + `paticas-hacienda-sender.timer` (cada 60 s).
  Creados **deshabilitados y detenidos**. Ya no depende de ningún archivo de bloqueo: el estado lo define únicamente
  el usuario con **Iniciar / Detener** en el panel (o `systemctl enable|disable --now` como root).
- Variables de entorno opcionales: `/etc/lospaticas/api44.env` (root 600, solo nombres).
- SQL de rutas Linux para el corte: `/etc/lospaticas/corte-hacienda.sql` (NO ejecutado).
- Panel: `https://sistema.lospaticas.com/panel-hacienda/` (login con los usuarios del sistema, ver abajo).
  www-data solo puede `systemctl enable --now|disable --now paticas-hacienda-sender.timer` y `paticas-dedata-sync`
  (`/etc/sudoers.d/paticas-hacienda-panel`, argumentos exactos).

## Acceso (login)
- Usuarios de `inventario.dbo.acc_usuarios` (la BD de `/etc/lospaticas/db.php`), con la misma lógica que el login del POS
  (`/POS/ingreso` → `ControladorUsuarios::ctrIngresoUsuario`): usuario solo `[a-zA-Z0-9]`, búsqueda `WHERE usuario = ?`
  (primera fila), usuario y contraseña comparados exactos (texto plano, sin recortar, distingue mayúsculas) y `estado = 1`.
  Para quitar el acceso a alguien: `estado = 0` o cambiar su contraseña en el POS.
- Solo entran perfiles `total` y `parcial` (columna `acceso` = `$_SESSION['perfil']` del POS); ambos se consideran
  administradores. `PH_PERFILES_PERMITIDOS` en `lib.php` (comparación sin mayúsculas ni espacios). Otro perfil recibe
  «Tu perfil no tiene acceso al panel» sin indicar si la contraseña era correcta, y una sesión ya abierta se cierra
  en la siguiente petición.
- Sesión PHP `PANELHACIENDA`: cookie Secure + HttpOnly + SameSite=Strict (path `/panel-hacienda/`), `session_regenerate_id` al entrar,
  cierre por inactividad 30 min y máximo 12 h, CSRF en todo POST (login incluido).
  Las sesiones se guardan en `/var/lib/lospaticas/panel/sessions` (www-data 700), no en `/var/lib/php/sessions`, porque el cron
  `phpsessionclean` de Ubuntu borra ese directorio a los 24 min y dejaba inválido el token de un login abierto un rato.
  Si el token CSRF vence, la interfaz pide uno nuevo y reintenta una vez automáticamente.
- Bloqueo: 5 fallos por usuario o por IP (IP real vía Cloudflare) → 15 min (`/var/lib/lospaticas/panel/login-fallos.json`).
- Auditoría: login correcto/fallido/bloqueado, logout y cada acción quedan en `/var/lib/lospaticas/panel/acciones.log`
  y en `dbo.BITACORA` (`SESSION_ID='panel-hacienda'`) con usuario e IP. Sin sesión, `api.php` responde 401 (salvo `sesion`/`login`).

## Interfaz (React)
- Código fuente: `panel-hacienda/frontend/` (Vite + React 18 + TypeScript + Tailwind, componentes estilo shadcn, lucide, recharts).
  nginx no sirve esa carpeta.
- **El build se versiona**: `panel-hacienda/index.html` y `panel-hacienda/assets/` son la salida de `npm run build`
  (así el servidor no necesita Node). Para cambiar la interfaz: `cd panel-hacienda/frontend && npm ci && npm run build`
  y luego copiar `dist/*` a `panel-hacienda/` (borrando los `assets/index-*` anteriores) y hacer commit de ambos.
- Backend JSON: `api.php` + `lib.php`.

## Reintentar
Solo documentos con `ESTADO='error'`, `ENVIADO<>'S'`, `ACEPTADO<>'S'`: se marca `ESTADO='reintentar'` y el siguiente lote de
`ProcesarPendientesEnvio` lo vuelve a tomar (la consulta excluye solo 'rechazado' y 'error'). Es un cambio real en la BD y solo se
permite con el servicio **iniciado** (con el servicio detenido el botón está deshabilitado y la API lo rechaza).
Los rechazados por Hacienda no se reintentan (requieren documento nuevo / nota de crédito).

## Corte (un solo servidor enviando)
1. En 172.16.12.3: deshabilitar la tarea programada que ejecuta `admin.php` y esperar que termine la corrida en curso
   (BITACORA sin filas nuevas ≥ 2 min; `SELECT EN_PROCESO FROM PROCESO` = 'NO').
2. Respaldo final de `inventario` en .3 → restaurar en 172.16.12.100 (o apuntar `/etc/lospaticas/db.php` a la BD definitiva).
3. Ejecutar `/etc/lospaticas/corte-hacienda.sql` en esa BD (rutas del certificado, XML/PDF y plantillas a Linux).
4. Copiar históricos si se requieren: `C:\Backups\DEData` → `/var/lib/lospaticas/fe/DEData` (www-data).
5. Panel → Servicio → **Iniciar** (escribir INICIAR): habilita y arranca el timer (persiste tras reinicios).
6. Vigilar el panel (Registro en vivo / Comprobantes). Volver atrás: **Detener** en el panel
   (`systemctl disable --now paticas-hacienda-sender.timer`) y rehabilitar la tarea en Windows.
Nunca deben estar activos a la vez la tarea de Windows y el timer de .106.

## DEData (XML/PDF)
- Destino en .106: `/var/lib/lospaticas/fe/DEData` (www-data, 700/600) = `XML_PATH`/`PDF_PATH` de `corte-hacienda.sql`.
- Sincronización incremental (sin --delete): `/usr/local/sbin/paticas-dedata-sync` (flock, log `/var/log/paticas-dedata-sync.log`,
  config `/etc/lospaticas/dedata-sync.conf`). Con la cuenta cquiros: `.\rw.ps1 172.16.12.106 gk\dedata.sh` donde el script hace
  `WP="$WP" /usr/local/sbin/paticas-dedata-sync`. El botón del panel usa `/etc/lospaticas/smb-dedata.cred` (root 600) si existe.
- Los PDF también están en la BD (columna `DOC_ELECTRONICO_PROCESADO.PDF`); el panel usa el archivo de DEData si existe y si no la BD.

## Rutas (pestaña "Rutas y DEData")
Vista previa actual/nuevo, Aplicar (escribir APLICAR) en transacción con respaldo JSON en `/var/lib/lospaticas/panel/`,
Revertir (escribir REVERTIR), historial en `/var/lib/lospaticas/panel/acciones.log` y en BITACORA. No toca el servicio ni el archivo de corte.
Tras la restauración final de la BD en el corte hay que aplicarlo de nuevo.

## Buzón FE (comprobantes recibidos por correo)
- Cuentas: `facturaelectronica@lospaticas.com` y `info@lospaticas.com` en `mail.lospaticas.com:993` (IMAPS, certificado verificado).
  Credenciales SOLO en `/etc/lospaticas/buzon-fe.env` y `/etc/lospaticas/buzon-fe-info.env` (root 600; `IMAP_PASS` o `IMAP_PASS_B64`).
  `BUZON_CUENTA=facturaelectronica|info` (systemd Environment / EnvironmentFile). Si la clave está vacía,
  la corrida termina bien con estado **"sin credenciales"** (se ve en el panel).
- **Solo lectura**: EXAMINE + `BODY.PEEK` (no marca leídos, no mueve, no borra; el cliente bloquea STORE/COPY/MOVE/EXPUNGE/APPEND/DELETE/SELECT).
  No se envía ningún correo ni se manda nada a Hacienda.
- Timers escalonados cada 5 min: `paticas-buzon-fe.timer` (facturaelectronica) y `paticas-buzon-fe-info.timer` (info, OnBootSec=5min30s).
  Cada uno con flock propio + flock compartido de ingestión. "Sincronizar ahora" del panel arranca el service de la cuenta (sudoers).
- Script: `panel-hacienda/buzon/buzon-sync.php` (`--listar`, `--schema`, `--eml=`, `--importar-eml=`, `--max=N`).
  Estado/log por cuenta: `buzon-estado.json` / `buzon-sync.log` y `buzon-info-estado.json` / `buzon-info-sync.log`.
- Archivos en `/var/lib/lospaticas/fe/buzon/<aaaa>/<mm>/<clave>/` (compartidos; documentos por CLAVE global).
- Deduplicación: (cuenta, carpeta, UIDVALIDITY, UID) + Message-ID **por cuenta**; documentos por CLAVE (upsert) y
  procedencia multi-buzón en `FE_BUZON_DOC_CUENTAS` (migración 0003).
- Se omiten por defecto los comprobantes emitidos por Los Paticas (`BUZON_IGNORAR_EMISORES=3101090358,310109035837`).
- Tablas `FE_BUZON_CORREOS`, `FE_BUZON_DOCUMENTOS`, `FE_BUZON_ARCHIVOS`, `FE_BUZON_DOC_CUENTAS`.
  Si faltan, la sincronización no falla: termina con estado **"sin tablas"** y el panel lo indica.
- Pendiente / siguiente paso posible: enviar el MensajeReceptor (aceptación/rechazo) a Hacienda. **No implementado.**

## Migraciones de BD (objetos propios del panel en `inventario`)
- `panel-hacienda/db/migrations/NNNN_nombre.sql`, en orden e **idempotentes** (`IF OBJECT_ID(...) IS NULL`, `IF NOT EXISTS`; nunca DROP de datos):
  - `0001_panel_migraciones.sql` — `dbo.PANEL_MIGRACIONES` (control: nombre, SHA-256, fecha, duración, usuario, host).
  - `0002_fe_buzon_tablas.sql` — `FE_BUZON_CORREOS`, `FE_BUZON_DOCUMENTOS`, `FE_BUZON_ARCHIVOS` con PK/UNIQUE/DEFAULT e índices.
  - `0003_buzon_multicuenta.sql` — `FE_BUZON_DOC_CUENTAS` (procedencia por buzón; filas previas = facturaelectronica).
  - El panel no crea otros objetos en la BD (bloqueo de login, sesiones y bitácora del panel están en `/var/lib/lospaticas/panel`;
    la auditoría usa la tabla existente `dbo.BITACORA`). La corrección de rutas **no** es una migración: es la acción "Rutas" del panel.
- Runner: `sudo -u www-data php8.5 /var/www/lospaticas/sistema/panel-hacienda/db/migrar.php --estado | --aplicar`
  (usa `/etc/lospaticas/db.php`; una transacción por archivo; verifica los objetos de la línea `-- objetos:`; bitácora en
  `/var/lib/lospaticas/panel/migraciones.log`; `--estado` sale con código 2 si hay pendientes).
- El panel revisa las pendientes (caché de 2 min) y muestra **"Hay N migraciones pendientes"** con el botón **Aplicar migraciones**
  (escribir `MIGRAR`, CSRF, queda en la bitácora).
- Nueva migración: agregar `0003_...sql` idempotente con su línea `-- objetos:`; no editar las ya aplicadas (el panel las marca como modificadas).

## Después de la restauración final de `inventario` (en este orden)
1. Migraciones: `sudo -u www-data php8.5 /var/www/lospaticas/sistema/panel-hacienda/db/migrar.php --aplicar` (o el botón del panel).
2. Rutas: pestaña "Rutas y DEData" → Aplicar rutas.
3. Buzón FE: `sudo rm -f /var/lib/lospaticas/panel/buzon-estado.json && sudo systemctl start paticas-buzon-fe.service`
   (vuelve a escanear todo el INBOX; los archivos ya guardados se reutilizan por SHA-256; ~13 corridas de 5 min, unos 65 min, o una manual con `--max=5000`).

## Resumen: actualización automática
- Un único GET `a=resumen` devuelve indicadores, gráfico y últimos rechazos de forma coherente.
- Cada 60 segundos al terminar la lectura anterior; no se superponen las solicitudes del Resumen.
- Pausa con pestaña oculta y refresca al regresar. En error conserva datos y hora de la última lectura correcta.
- Interruptor "Actualizar cada 60 s": activado por defecto; preferencia `ph-resumen-auto` en localStorage.
- Hora de última actualización en `America/Costa_Rica`. Ninguna acción de envío en el polling; 401 usa el login normal.

## Buzón FE: dos cuentas
- Cuentas con nombre: `facturaelectronica` e `info` (direcciones @lospaticas.com). Mismo servidor IMAPS y certificado verificado.
- Secretos separados (root:root 600, nunca git): `/etc/lospaticas/buzon-fe.env` y `/etc/lospaticas/buzon-fe-info.env`.
  `BUZON_CUENTA=info` selecciona estado/bitácora propios `buzon-info-estado.json` / `buzon-info-sync.log`.
- `paticas-buzon-fe.timer`: minutos 00/05/...; `paticas-buzon-fe-info.timer`: 02:30/07:30/... (cada 5 minutos).
- Cada servicio usa su propio lock; además ambos usan `paticas-buzon-ingest.lock` para no escribir una clave/archivo a la vez.
- UID/UIDVALIDITY/carpeta y Message-ID se deduplican **por cuenta**. Los documentos siguen siendo únicos por clave global.
- Migración `0003_buzon_multicuenta.sql`: `FE_BUZON_DOC_CUENTAS` (clave, cuenta, primer correo de esa cuenta), rellenada
  desde los correos/archivos existentes. Conserva procedencia aunque dos buzones reciban exactamente el mismo adjunto.
- Panel: dos estados/botones, columna y filtro Buzón en documentos y correos, procedencia en el detalle.
- Ejemplos sin secretos y unidades en `buzon/info.env.example` y `buzon/systemd/`.
- Backfill info: unidad transitoria `paticas-buzon-info-backfill`, ejecuta `/usr/local/sbin/paticas-buzon-info-backfill`
  con EnvironmentFile, en lotes de 200, sin depender de SSH. Si hay error de login, se detiene y no insiste.
- La lectura sigue siendo EXAMINE/BODY.PEEK; nunca marca/mueve/borra/envía. Solo INBOX; Sent/Trash/Junk quedan excluidos.

## Tareas programadas
Pestaña del panel (`#/tareas`) para ver y habilitar/deshabilitar cuatro timers:
`caja_correo` 17:15, `mensajeria_update` 17:28, `prefacturas_update` 17:48 (en este servidor)
y `backup_inventario` 18:00 (en pat-sql-web01 / 172.16.12.100, controlado por SSH con comando forzado).
Activar/Desactivar exige escribir ACTIVAR o DESACTIVAR, usa CSRF y deja rastro en `acciones.log` y `BITACORA`.
No hay botón de ejecutar ahora. Las tres tareas de utilitarios se instalan deshabilitadas hasta el corte; el respaldo de inventario queda habilitado a las 18:00 (ver `/etc/lospaticas/CORTE-HACIENDA.md`).
Unidades y el wrapper `paticas-tareas-ctl` están en `tareas/systemd/`.


## Correo al cliente: bitácora SMTP por comprobante (2026-12-05)
- Envío: `fe/API/api44/contrib/admin/admin.php` → `ProcesarCorreosPendientes` (Swift Mailer; solo procesa `EMAIL_ENVIADO='NO'`).
  Cada intento (OK o ERROR, incluso por excepción) se guarda en `dbo.FE_CORREO_LOG` (migración `0007_fe_correo_log.sql`) con fecha,
  destinatarios, asunto, resultado, destinatarios rechazados, error, servidor, código/respuesta SMTP clave (la de fin de DATA, o el primer error),
  duración y la **conversación SMTP completa** (`Swift_Plugins_Loggers_ArrayLogger`, líneas `>>` cliente / `<<` servidor).
  Las credenciales (AUTH LOGIN/PLAIN/CRAM) se ocultan antes de guardar; el log se recorta a 60 000 caracteres. El registro nunca rompe el envío
  (`fe/API/api44/contrib/admin/correo-log-lib.php`, todo en try/catch con `error_log`).
- Panel: `api.php?a=doc` devuelve `correo` (estado enviado/falló/pendiente/sin correo, último intento, hasta 30 intentos con su log;
  `comprobantes/correo-log-lib.php`). En el detalle del comprobante: card **Correo al cliente** en Resumen y pestaña **Correo (N)**.
- Rollback: `db/rollback/0007_fe_correo_log_rollback.sql` (borra la tabla). No hay retención automática de FE_CORREO_LOG.

### Reenviar correo (botón del detalle, junto a "Reintentar")
- `POST api.php?a=reenviar_correo` (tipo, numero [, validar=1]; misma autenticación/CSRF que el reintento a Hacienda). Código: `comprobantes/correo-reenvio-lib.php`.
  No manda SMTP desde la web (mismo patrón que `POS/vistas/modulos/reenviar_factura.php`): pone `EMAIL_ENVIADO='NO'` solo en ese comprobante
  y el siguiente lote de `ProcesarCorreosPendientes` (cada minuto) lo envía. Solo aceptados por Hacienda, con clave, XML_PATH/PDF_PATH, XML firmado en disco,
  respuesta de Hacienda, receptor único en `clientes` con correo válido y servicio activo.
- Límites: 60 s por comprobante (desde el último intento o solicitud en `FE_CORREO_LOG`), máx. 10 correos pendientes en total, máx. 5 solicitudes por minuto en total.
  Idempotente: si ya está en cola responde "ya en cola". El UPDATE está condicionado al estado actual (dos clics simultáneos encolan una vez).
- Cada solicitud queda en `FE_CORREO_LOG` (`RESULTADO='SOLICITUD'`, usuario, IP, fecha), en `dbo.BITACORA` y en `acciones.log`.
- Si el correo ya está pendiente tras un error de envío, el botón pide un "reintento inmediato" (registra la SOLICITUD y reinicia el conteo de fallos).
- Servicio de envío: tras 5 intentos ERROR seguidos de un comprobante (desde el último OK/SOLICITUD) se reintenta como máximo cada 30 min
  (`correo_log_en_espera` en `fe/API/api44/contrib/admin/correo-log-lib.php`) para no reintentar cada minuto un correo que siempre falla.
- Rollback del botón: `/home/administrator/correo-log/ROLLBACK-reenviar-correo.sh`.

## Bancos › Transferencias SINPE MOVIL (migración 0008)

Detecta **solo** los correos de notificación de SINPE MOVIL (ejemplo: `BAC - SINPE <notificaciones@baccredomatic.cr>`, asunto «Notificacion Transaccion SINPE Movil») y los muestra ordenados.

- **Menú**: Bancos › *Transferencias* (`#/bancos/transferencias`: grid con búsqueda libre, rango de fechas de aplicación, rango de monto, "a revisar", paginado, detalle con el texto original) y Bancos › *Configuración* (`#/bancos/configuracion`).
- **Datos**: tablas `SINPE_CONFIG` (reglas y buzón; contraseña IMAP cifrada con `/etc/lospaticas/smtp.key`, jamás se devuelve por la API: solo "configurada sí/no"), `SINPE_TRANSFERENCIAS` (referencia única) y `SINPE_BUZON_ESTADO` (último UID leído). Migración `db/migrations/0008_bancos_sinpe.sql`; rollback `db/rollback/0008_bancos_sinpe_rollback.sql` (borra los datos).
- **Reglas** (filtros de remitente/asunto, palabra clave obligatoria «SINPE MOVIL», una regex por campo, formato de fecha, separadores) editables en Configuración, con valores por defecto, *Restaurar valores por defecto* (solo reglas; no toca buzón ni contraseña) y *Probar regla* (pega texto o HTML; no lee buzones ni guarda). Las regex se validan al guardar (deben compilar y tener un grupo de captura). Lógica: `sinpe/sinpe-lib.php`.
- **Lector**: `sinpe/sinpe-sync.php` (PHP no tiene ext imap; usa `BzImap` de `buzon/buzon-lib.php`: IMAPS, EXAMINE + BODY.PEEK, **nunca borra, mueve ni marca correos**). Avanza por UID (`SINPE_BUZON_ESTADO`), evita duplicados por referencia y por UID, registra en `/var/lib/lospaticas/panel/sinpe-sync.log` y `sinpe-estado.json`. `--eml=archivo` prueba un .eml local sin escribir.
- **Servicio**: `paticas-sinpe.service` + `paticas-sinpe.timer` (cada 3 min, `flock`). Se instalan **deshabilitados**. Activar cuando el buzón esté configurado: `sudo systemctl enable --now paticas-sinpe.timer`; desactivar: `sudo systemctl disable --now paticas-sinpe.timer`. Unidades de referencia en `sinpe/systemd/`.
- **API** (`api.php`, requiere sesión; los POST llevan CSRF): `sinpe_estado`, `sinpe_transferencias`, `sinpe_transferencia`, `sinpe_config`, `sinpe_config_guardar`, `sinpe_config_restaurar`, `sinpe_config_probar` (código en `sinpe/api-sinpe.php`).

## Roles (RBAC) del panel

Usuarios y claves siguen siendo los del POS (`dbo.acc_usuarios`, solo lectura). El **rol** se calcula en cada petición a partir del perfil (`acceso`) vigente en la BD. **Todo el mapeo está en `acceso/rbac-lib.php`**:

| Perfil POS (etiqueta POS) | Rol del panel | Acceso |
|---|---|---|
| `total` (Administrador) | admin | todo |
| `parcial` (Especial) | admin — **provisional**, pendiente de confirmar | todo |
| `caja` (Caja) | cajero | solo Bancos › Transferencias |
| resto (ventas, mensajería, bodega, especial, eventos…) | — | sin acceso (como antes) |

- `PH_ROL_POR_PERFIL`: perfil → rol. `PH_ROLES`: permisos por rol (`*` = todo). `PH_PERMISO_ACCION`: permiso de cada acción de `api.php`; **toda acción no listada exige `panel.todo` (solo admin)**.
- Cambiar quién ve qué: editar solo ese archivo (p. ej. agregar `'bancos.config'` a los permisos de `cajero` para que vea Bancos › Configuración). El frontend recibe los permisos del servidor (`sesion`/`login`: `rol`, `rol_etiqueta`, `permisos`).
- Backend: `api.php` llama `ph_require_permiso($a)` tras validar sesión; `descargar.php` también. Sin permiso → HTTP 403 `{codigo:"permiso"}` y se registra "acceso DENEGADO" en `acciones.log` y `dbo.BITACORA`.
- Frontend: menú y rutas filtrados por permisos; el cajero aterriza en Bancos › Transferencias; el rol se muestra bajo el usuario.

### Bancos › Transferencias: pestañas y cierres (2026-12-08)
- La pantalla tiene pestañas: **Transferencias** (grid), **Cierres** (agrupado por fecha de aplicación: fecha, cantidad, total por moneda, total general del rango, expandir un día para ver sus transferencias, exportar CSV) y **Bitácora** (bitácora del lector; solo admin). El cajero ve Transferencias y Cierres.
- Estado del lector: barra compacta de una línea (solo admin), detalles en tooltip.
- Paginación visible y fija abajo de la tabla: anterior/siguiente, primera/última, "Página X de Y", "Mostrando a–b de N", filas por página 25/50/100.
- Filtros en una fila que se acomoda (flex-wrap) sin salirse; las tablas tienen scroll horizontal propio.
- Endpoint nuevo `sinpe_cierres` (GET; `desde`, `hasta`, `csv=1`). Permiso `bancos.ver` (el que ya tienen admin y cajero).
