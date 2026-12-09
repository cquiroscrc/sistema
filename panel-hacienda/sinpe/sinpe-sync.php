<?php
declare(strict_types=1);
/*
 * Lector de notificaciones SINPE MOVIL (CLI, usuario www-data; lo ejecuta paticas-sinpe.service desde paticas-sinpe.timer, con flock).
 *   sinpe-sync.php                 corrida normal: IMAP SOLO LECTURA (EXAMINE + BODY.PEEK) -> dbo.SINPE_TRANSFERENCIAS
 *   sinpe-sync.php --eml=archivo   analiza un .eml local con las reglas guardadas (no escribe nada) y muestra el JSON
 *   sinpe-sync.php --max=N         limita los mensajes revisados por corrida (por defecto, la config "max_por_corrida")
 * NUNCA borra, mueve ni marca correos. Avance: ULTIMO_UID por cuenta/carpeta/UIDVALIDITY (dbo.SINPE_BUZON_ESTADO); duplicados se evitan por REFERENCIA unica y por UID.
 * La configuracion (buzon IMAP, filtros, regex) y la contrasena cifrada vienen de dbo.SINPE_CONFIG (pantalla Bancos > Configuracion).
 */
date_default_timezone_set('America/Costa_Rica');
umask(0077);
require __DIR__ . '/sinpe-lib.php';

$opt = getopt('', ['eml:', 'max:']);

function sp_log(string $m): void
{
    if (is_file(SINPE_LOG) && filesize(SINPE_LOG) > 5 * 1048576) @rename(SINPE_LOG, SINPE_LOG . '.1');
    @file_put_contents(SINPE_LOG, date('Y-m-d H:i:s') . " $m\n", FILE_APPEND | LOCK_EX);
    if (PHP_SAPI === 'cli') fwrite(STDERR, "$m\n");
}

function sp_estado(array $e): void
{
    static $base = null;
    if ($base === null) $base = is_file(SINPE_ESTADO) ? (json_decode((string)file_get_contents(SINPE_ESTADO), true) ?: []) : [];
    $base = array_merge($base, $e);
    $tmp = SINPE_ESTADO . '.tmp';
    file_put_contents($tmp, json_encode($base, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    @chmod($tmp, 0640);
    rename($tmp, SINPE_ESTADO);
}

function sp_db(): PDO
{
    static $p = null;
    if (!$p) { $c = require '/etc/lospaticas/db.php'; $p = new PDO($c['pdo_dsn'], $c['user'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
    return $p;
}

/** UID SEARCH (solo lectura) con los criterios dados. @return int[] */
function sp_buscar(BzImap $im, string $criterio): array
{
    $u = [];
    foreach ($im->cmd('UID SEARCH ' . $criterio) as $x) if (preg_match('/^\* SEARCH ?(.*)$/i', $x['t'], $m)) foreach (preg_split('/\s+/', trim($m[1])) as $n) if ($n !== '') $u[] = (int)$n;
    sort($u);
    return $u;
}

/** @return string ignorado | guardado | duplicado | revisar */
function sp_mensaje(PDO $db, BzImap $im, array $c, array $h, string $cuenta, string $carpeta, int $uv, int $uid): string
{
    $hd = bz_headers($h['hdr']);
    $from = bz_hdr_decode($hd['from'][0] ?? ''); $asunto = bz_hdr_decode($hd['subject'][0] ?? '');
    if (!sinpe_filtros($c, $from, $asunto, null)['ok']) return 'ignorado';          // remitente / asunto: sin descargar el cuerpo
    if (($h['size'] ?? 0) > 5 * 1048576) { sp_log("UID $uid ignorado: mensaje muy grande ({$h['size']} bytes)"); return 'ignorado'; }
    $m = sinpe_correo($im->mensaje($uid));
    if (!sinpe_filtros($c, $m['remitente'] ?: $from, $m['asunto'] ?: $asunto, $m['texto'] . ' ' . $m['alterno'])['ok']) return 'ignorado';   // palabra clave obligatoria
    $x = sinpe_extraer_mejor($c, $m['texto'], $m['alterno']);
    $texto = $x['texto_usado'] ?? $m['texto'];
    $r = sinpe_guardar($db, $x, ['cuenta' => $cuenta, 'carpeta' => $carpeta, 'uidvalidity' => $uv, 'uid' => $uid, 'message_id' => $m['message_id'] ?: trim($hd['message-id'][0] ?? '', " <>\t"),
        'remitente' => $m['remitente'] ?: $from, 'asunto' => $m['asunto'] ?: $asunto, 'texto' => $texto,
        'fecha_correo' => !empty($h['internaldate']) ? date('Y-m-d H:i:s', strtotime($h['internaldate'])) : null]);
    if ($r === 'guardado' && $x['estado'] === 'revisar') { sp_log("UID $uid guardado para REVISAR (faltan: " . implode(',', $x['faltantes']) . ')'); return 'revisar'; }
    return $r;
}

try {
    if (isset($opt['eml'])) {
        $c = sinpe_cfg(sp_db());
        $m = sinpe_correo((string)file_get_contents($opt['eml']));
        $f = sinpe_filtros($c, $m['remitente'], $m['asunto'], $m['texto'] . ' ' . $m['alterno']);
        $x = sinpe_extraer_mejor($c, $m['texto'], $m['alterno']);
        echo json_encode(['remitente' => $m['remitente'], 'asunto' => $m['asunto'], 'filtros' => $f, 'extraccion' => $x], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    $db = sp_db();
    $ahora = date('Y-m-d H:i:s');
    if (!sinpe_tablas_ok($db)) {
        $m = 'Faltan las tablas SINPE_* (migración 0008). Aplíquela: botón "Aplicar migraciones" del panel o sudo -u www-data php8.5 panel-hacienda/db/migrar.php --aplicar';
        sp_estado(['estado' => 'sin tablas', 'mensaje' => $m, 'inicio' => $ahora, 'fin' => $ahora]); sp_log('SIN TABLAS'); exit(0);
    }
    $c = sinpe_cfg($db); $pass = sinpe_password($db);
    $pub = ['host' => $c['imap_host'], 'port' => (int)$c['imap_port'], 'usuario' => $c['imap_usuario'], 'carpeta' => $c['imap_carpeta']];
    if ($c['imap_host'] === '' || $c['imap_usuario'] === '' || $pass === '') {
        sp_estado(['estado' => 'sin credenciales', 'mensaje' => 'Falta configurar el buzón (servidor, usuario y contraseña) en Bancos > Configuración', 'inicio' => $ahora, 'fin' => $ahora, 'config' => $pub]);
        sp_log('sin credenciales: no se lee ningún buzón'); exit(0);
    }
    if ($c['imap_ssl'] !== '1') throw new RuntimeException('Solo se admite SSL/TLS (IMAPS)');
    $t0 = microtime(true);
    sp_estado(['estado' => 'en curso', 'mensaje' => 'Conectando…', 'inicio' => $ahora, 'fin' => null, 'config' => $pub]);
    $max = (int)($opt['max'] ?? $c['max_por_corrida']);
    $im = new BzImap($c['imap_host'], (int)$c['imap_port'], true);
    $im->login($c['imap_usuario'], $pass); unset($pass);
    $ex = $im->examine($c['imap_carpeta']);                        // SOLO LECTURA
    $uv = $ex['uidvalidity']; $cuenta = $c['imap_usuario']; $carpeta = $c['imap_carpeta'];
    $q = $db->prepare('SELECT UIDVALIDITY, ULTIMO_UID FROM dbo.SINPE_BUZON_ESTADO WHERE CUENTA = ? AND CARPETA = ?'); $q->execute([$cuenta, $carpeta]);
    $st = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    $ultimo = $st && (int)$st['UIDVALIDITY'] === $uv ? (int)$st['ULTIMO_UID'] : 0;
    if ($st && (int)$st['UIDVALIDITY'] !== $uv) sp_log("UIDVALIDITY cambió ({$st['UIDVALIDITY']} -> $uv): se reinicia desde la ventana inicial; la referencia única evita duplicados");
    $guardarUid = function (int $u) use ($db, $cuenta, $carpeta, $uv): void {
        $a = $db->prepare('UPDATE dbo.SINPE_BUZON_ESTADO SET UIDVALIDITY = ?, ULTIMO_UID = ?, ACTUALIZADO = SYSDATETIME() WHERE CUENTA = ? AND CARPETA = ?');
        $a->execute([$uv, $u, $cuenta, $carpeta]);
        if ($a->rowCount() === 0) $db->prepare('INSERT INTO dbo.SINPE_BUZON_ESTADO (CUENTA, CARPETA, UIDVALIDITY, ULTIMO_UID) VALUES (?, ?, ?, ?)')->execute([$cuenta, $carpeta, $uv, $u]);
    };
    $tot = ['revisados' => 0, 'guardados' => 0, 'duplicados' => 0, 'revisar' => 0, 'ignorados' => 0];
    $dias = (int)$c['dias_inicial'];
    if ($ultimo === 0) {                                           // primera corrida (o cambio de UIDVALIDITY)
        if ($dias === 0) {                                         // 0 = solo correos nuevos desde hoy
            $todos = $ex['exists'] ? sp_buscar($im, 'ALL') : [];
            $guardarUid($todos ? max($todos) : 0);
            sp_log('Primera corrida con dias_inicial=0: se marca el último UID (' . ($todos ? max($todos) : 0) . ') sin leer el histórico');
            $uids = [];
        } else {
            $desde = date('j-M-Y', strtotime("-$dias days"));
            $uids = $ex['exists'] ? sp_buscar($im, "SINCE $desde") : [];
            sp_log("Primera corrida: se revisan los correos desde $desde (" . count($uids) . ' mensajes)');
        }
    } else {
        $uids = array_values(array_filter($ex['exists'] ? sp_buscar($im, 'UID ' . ($ultimo + 1) . ':*') : [], fn($u) => $u > $ultimo));
    }
    $pend = max(0, count($uids) - $max); $uids = array_slice($uids, 0, $max);
    foreach (array_chunk($uids, 50) as $lote) {
        $cab = $im->cabeceras($lote); $fin = 0;
        foreach ($lote as $uid) {
            if (isset($cab[$uid])) {
                $r = sp_mensaje($db, $im, $c, $cab[$uid], $cuenta, $carpeta, $uv, $uid);   // una falla de BD/IMAP corta la corrida SIN avanzar el UID (se reintenta)
                $tot[['ignorado' => 'ignorados', 'guardado' => 'guardados', 'duplicado' => 'duplicados', 'revisar' => 'revisar'][$r]]++;
                if ($r === 'revisar') $tot['guardados']++;
            }
            $tot['revisados']++; $fin = $uid;
            $guardarUid($uid);
        }
        sp_estado(['mensaje' => "{$tot['revisados']} de " . count($uids) . ' revisados', 'progreso' => $tot]);
    }
    $im->logout();
    $seg = round(microtime(true) - $t0, 1);
    sp_log("OK revisados={$tot['revisados']} guardados={$tot['guardados']} (a revisar={$tot['revisar']}) duplicados={$tot['duplicados']} ignorados={$tot['ignorados']} pendientes=$pend segundos=$seg");
    sp_estado(['estado' => 'ok', 'mensaje' => $pend ? "Correcto; quedan $pend mensajes para las próximas corridas" : 'Correcto', 'fin' => date('Y-m-d H:i:s'), 'ultima' => $tot,
        'pendientes' => $pend, 'segundos' => $seg, 'error' => null, 'ultimo_ok' => date('Y-m-d H:i:s'), 'config' => $pub, 'uidvalidity' => $uv]);
} catch (Throwable $e) {
    $msg = preg_replace('/AUTHENTICATE PLAIN \S+/', 'AUTHENTICATE PLAIN ***', $e->getMessage());
    sp_log('ERROR ' . $msg);
    sp_estado(['estado' => 'error', 'mensaje' => $msg, 'error' => $msg, 'fin' => date('Y-m-d H:i:s')]);
    exit(1);
}
