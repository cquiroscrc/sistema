<?php
declare(strict_types=1);
/* ---------------- Bancos > Transferencias / Configuracion (SINPE MOVIL) ---------------- */
require_once __DIR__ . '/sinpe-lib.php';

function sinpe_sin_tablas(): array
{
    return ['ok' => false, 'codigo' => 'sin_tablas', 'error' => 'Faltan las tablas SINPE_* en la BD. Aplique la migración 0008 (Configuración > Migraciones o db/migrar.php --aplicar).'];
}

function api_sinpe_estado(): array
{
    $db = ph_db();
    $tablas = sinpe_tablas_ok($db);
    $e = is_readable(SINPE_ESTADO) ? (json_decode((string)file_get_contents(SINPE_ESTADO), true) ?: []) : [];
    $log = is_readable(SINPE_LOG) ? array_slice(file(SINPE_LOG, FILE_IGNORE_NEW_LINES) ?: [], -30) : [];
    $enCurso = false;
    if ($fh = @fopen('/run/lock/paticas-sinpe.lock', 'r')) { $enCurso = !flock($fh, LOCK_SH | LOCK_NB); if (!$enCurso) flock($fh, LOCK_UN); fclose($fh); }
    $t = ph_systemctl_show(SINPE_UNIT . '.timer', ['ActiveState', 'UnitFileState', 'NextElapseUSecRealtime', 'LastTriggerUSec']);
    $tot = ['total' => 0, 'revisar' => 0, 'ultima' => null];
    if ($tablas) {
        $r = $db->query("SELECT COUNT(*) T, SUM(CASE WHEN ESTADO = 'revisar' THEN 1 ELSE 0 END) R, CONVERT(varchar(19), MAX(FECHA_APLICACION), 120) U FROM dbo.SINPE_TRANSFERENCIAS")->fetch(PDO::FETCH_ASSOC);
        $tot = ['total' => (int)$r['T'], 'revisar' => (int)$r['R'], 'ultima' => $r['U']];
    }
    $cfg = $tablas ? sinpe_cfg($db) : sinpe_defaults();
    return ['ok' => true, 'tablas' => $tablas, 'estado' => $e + ['estado' => 'nunca'], 'en_curso' => $enCurso, 'timer' => $t, 'totales' => $tot,
        'buzon' => ['host' => $cfg['imap_host'], 'port' => (int)$cfg['imap_port'], 'usuario' => $cfg['imap_usuario'], 'carpeta' => $cfg['imap_carpeta'],
                    'password_configurada' => $tablas && sinpe_password_guardada($db)],
        'log' => array_map('ph_mask', array_reverse($log))];
}

function api_sinpe_transferencias(): array
{
    $db = ph_db();
    if (!sinpe_tablas_ok($db)) return sinpe_sin_tablas();
    $p = []; $w = ['1 = 1'];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $lk = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q) . '%';
        $w[] = '(REFERENCIA LIKE ? OR TELEFONO LIKE ? OR CONCEPTO LIKE ? OR CLIENTE LIKE ? OR REMITENTE LIKE ? OR ASUNTO LIKE ? OR MONEDA LIKE ? OR CONVERT(varchar(30), MONTO) LIKE ? OR CONVERT(varchar(19), FECHA_APLICACION, 120) LIKE ?)';
        array_push($p, $lk, $lk, $lk, $lk, $lk, $lk, $lk, $lk, $lk);
    }
    foreach (['desde' => ['>=', 'FECHA_APLICACION >= CAST(? AS date)'], 'hasta' => ['<', 'FECHA_APLICACION < DATEADD(day, 1, CAST(? AS date))']] as $k => [$_, $sql]) {
        $v = (string)($_GET[$k] ?? '');
        if ($v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { $w[] = $sql; $p[] = $v; }
    }
    foreach (['monto_min' => 'MONTO >= ?', 'monto_max' => 'MONTO <= ?'] as $k => $sql) {
        $v = str_replace(',', '.', trim((string)($_GET[$k] ?? '')));
        if ($v !== '' && is_numeric($v)) { $w[] = $sql; $p[] = (float)$v; }
    }
    if (($_GET['estado'] ?? '') === 'revisar') $w[] = "ESTADO = 'revisar'";
    $w = implode(' AND ', $w);
    $size = min(100, max(10, (int)($_GET['size'] ?? 25))); $page = max(1, (int)($_GET['page'] ?? 1)); $off = ($page - 1) * $size;
    $st = $db->prepare("SELECT COUNT(*), ISNULL(SUM(MONTO), 0) FROM dbo.SINPE_TRANSFERENCIAS WHERE $w"); $st->execute($p); [$total, $suma] = $st->fetch(PDO::FETCH_NUM);
    $st = $db->prepare("SELECT ID, REFERENCIA, TELEFONO, MONTO, MONEDA, CONCEPTO, CLIENTE, CONVERT(varchar(19), FECHA_APLICACION, 120) APLICADA, CONVERT(varchar(19), FECHA_CORREO, 120) CORREO,
        REMITENTE, ESTADO, FALTANTES, ES_PRUEBA FROM dbo.SINPE_TRANSFERENCIAS WHERE $w ORDER BY FECHA_APLICACION DESC, ID DESC OFFSET $off ROWS FETCH NEXT $size ROWS ONLY");
    $st->execute($p);
    $rows = array_map(fn($r) => ['id' => (int)$r['ID'], 'referencia' => $r['REFERENCIA'], 'telefono' => $r['TELEFONO'], 'monto' => $r['MONTO'] === null ? null : (float)$r['MONTO'], 'moneda' => $r['MONEDA'],
        'concepto' => ph_utf8($r['CONCEPTO']), 'cliente' => ph_utf8($r['CLIENTE']), 'aplicada' => $r['APLICADA'], 'correo' => $r['CORREO'], 'remitente' => ph_utf8($r['REMITENTE']),
        'estado' => $r['ESTADO'], 'faltantes' => $r['FALTANTES'], 'prueba' => (bool)$r['ES_PRUEBA']], $st->fetchAll(PDO::FETCH_ASSOC));
    return ['ok' => true, 'total' => (int)$total, 'suma' => (float)$suma, 'page' => $page, 'size' => $size, 'rows' => $rows];
}

function api_sinpe_transferencia(): array
{
    $db = ph_db();
    if (!sinpe_tablas_ok($db)) return sinpe_sin_tablas();
    $st = $db->prepare('SELECT ID, REFERENCIA, TELEFONO, MONTO, MONEDA, CONCEPTO, CLIENTE, CONVERT(varchar(19), FECHA_APLICACION, 120) APLICADA, CONVERT(varchar(19), FECHA_CORREO, 120) CORREO,
        REMITENTE, ASUNTO, CUENTA, CARPETA, UIDVALIDITY, UID, MESSAGE_ID, ESTADO, FALTANTES, TEXTO_ORIGINAL, ES_PRUEBA, CONVERT(varchar(19), FECHA_REGISTRO, 120) REGISTRO
        FROM dbo.SINPE_TRANSFERENCIAS WHERE ID = ?');
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['ok' => false, 'error' => 'Transferencia no encontrada'];
    $o = ['id' => (int)$r['ID']];
    foreach (['REFERENCIA', 'TELEFONO', 'MONEDA', 'APLICADA', 'CORREO', 'ESTADO', 'FALTANTES', 'CUENTA', 'CARPETA', 'UIDVALIDITY', 'UID', 'MESSAGE_ID', 'REGISTRO'] as $k) $o[strtolower($k)] = $r[$k];
    foreach (['CONCEPTO', 'CLIENTE', 'REMITENTE', 'ASUNTO', 'TEXTO_ORIGINAL'] as $k) $o[strtolower($k)] = ph_utf8($r[$k]);
    $o['monto'] = $r['MONTO'] === null ? null : (float)$r['MONTO']; $o['prueba'] = (bool)$r['ES_PRUEBA'];
    return ['ok' => true, 'transferencia' => $o];
}

function api_sinpe_config(): array
{
    $db = ph_db();
    if (!sinpe_tablas_ok($db)) return sinpe_sin_tablas();
    return ['ok' => true] + sinpe_cfg_publica($db);
}

/** Campos recibidos por POST que forman parte de la configuracion. */
function sinpe_post_cfg(): array
{
    $in = [];
    foreach (array_merge(SINPE_CLAVES_REGLAS, SINPE_CLAVES_IMAP) as $k) if (isset($_POST[$k])) $in[$k] = (string)$_POST[$k];
    return $in;
}

function api_sinpe_config_guardar(): array
{
    $db = ph_db();
    if (!sinpe_tablas_ok($db)) return sinpe_sin_tablas();
    $antes = sinpe_cfg($db);
    [$c, $e] = sinpe_validar(sinpe_post_cfg() + ['imap_password' => (string)($_POST['imap_password'] ?? '')], $antes);
    if ($e) { ph_accion_log('sinpe: configuracion no guardada (' . implode(', ', array_keys($e)) . ')'); return ['ok' => false, 'error' => 'Hay campos inválidos: ' . implode(' · ', $e), 'errores' => $e]; }
    $pass = (string)($_POST['imap_password'] ?? ''); $borrar = ($_POST['borrar_password'] ?? '') === '1';
    sinpe_guardar_cfg($db, $c, ph_user(), $pass !== '' ? $pass : null, $borrar);
    $cambios = array_keys(array_filter($c, fn($v, $k) => ($antes[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
    if ($pass !== '') $cambios[] = 'imap_password(actualizada)'; if ($borrar) $cambios[] = 'imap_password(eliminada)';
    ph_accion('sinpe: configuración guardada (cambios: ' . ($cambios ? implode(', ', $cambios) : 'ninguno') . '; buzón ' . ($c['imap_usuario'] ?: '-') . '@' . $c['imap_host'] . ':' . $c['imap_port'] . ')');
    return ['ok' => true, 'mensaje' => 'Configuración guardada'] + sinpe_cfg_publica($db);
}

function api_sinpe_config_restaurar(): array
{
    $db = ph_db();
    if (!sinpe_tablas_ok($db)) return sinpe_sin_tablas();
    sinpe_restaurar_reglas($db, ph_user());
    ph_accion('sinpe: reglas de detección/extracción restauradas a los valores por defecto');
    return ['ok' => true, 'mensaje' => 'Reglas restauradas a los valores por defecto (buzón y contraseña no se tocaron)'] + sinpe_cfg_publica($db);
}

/** "Probar regla": usa la configuracion guardada, con los valores del formulario encima (sin guardarlos). No lee ningun buzon ni escribe nada. */
function api_sinpe_config_probar(): array
{
    session_write_close();
    $db = ph_db();
    $base = sinpe_tablas_ok($db) ? sinpe_cfg($db) : sinpe_defaults();
    [$c, $e] = sinpe_validar(sinpe_post_cfg(), $base);
    $reglasMalas = array_intersect_key($e, array_flip(SINPE_CLAVES_REGLAS));
    if ($reglasMalas) return ['ok' => false, 'error' => 'Corrija las reglas antes de probar: ' . implode(' · ', $reglasMalas), 'errores' => $reglasMalas];
    $texto = (string)($_POST['texto'] ?? '');
    if (trim($texto) === '') return ['ok' => false, 'error' => 'Pegue el texto del correo (o su HTML) para probar'];
    return ['ok' => true] + sinpe_probar($c, $texto, trim((string)($_POST['remitente'] ?? '')), trim((string)($_POST['asunto'] ?? '')));
}

/* ---------------- Bancos > Cierres por dia (agrupado por fecha de aplicacion) ---------------- */

/** Filtro de rango (aplicacion) comun para cierres. Devuelve [where, params]. */
function sinpe_rango_aplicacion(): array
{
    $w = ['1 = 1']; $p = [];
    foreach (['desde' => '>=', 'hasta' => '<'] as $k => $op) {
        $v = (string)($_GET[$k] ?? '');
        if ($v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { $w[] = $op === '>=' ? 'FECHA_APLICACION >= CAST(? AS date)' : 'FECHA_APLICACION < DATEADD(day, 1, CAST(? AS date))'; $p[] = $v; }
    }
    return [implode(' AND ', $w), $p];
}

/** Cierres diarios: una fila por dia de aplicacion con cantidad y total por moneda. CSV si csv=1. */
function api_sinpe_cierres()
{
    $db = ph_db();
    if (!sinpe_tablas_ok($db)) return sinpe_sin_tablas();
    [$w, $p] = sinpe_rango_aplicacion();
    $st = $db->prepare("SELECT CONVERT(varchar(10), FECHA_APLICACION, 23) DIA, ISNULL(MONEDA, 'CRC') MONEDA, COUNT(*) N, ISNULL(SUM(MONTO), 0) TOTAL,
        SUM(CASE WHEN ESTADO = 'revisar' THEN 1 ELSE 0 END) REVISAR
        FROM dbo.SINPE_TRANSFERENCIAS WHERE $w GROUP BY CONVERT(varchar(10), FECHA_APLICACION, 23), ISNULL(MONEDA, 'CRC') ORDER BY DIA DESC, MONEDA");
    $st->execute($p);
    $dias = []; $monedas = []; $gen = ['cantidad' => 0, 'totales' => [], 'revisar' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = $r['DIA'] ?? 'sin_fecha'; $m = (string)$r['MONEDA']; $n = (int)$r['N']; $t = (float)$r['TOTAL'];
        if (!isset($dias[$d])) $dias[$d] = ['fecha' => $r['DIA'], 'cantidad' => 0, 'revisar' => 0, 'totales' => []];
        $dias[$d]['cantidad'] += $n; $dias[$d]['revisar'] += (int)$r['REVISAR']; $dias[$d]['totales'][$m] = round(($dias[$d]['totales'][$m] ?? 0) + $t, 2);
        $gen['cantidad'] += $n; $gen['revisar'] += (int)$r['REVISAR']; $gen['totales'][$m] = round(($gen['totales'][$m] ?? 0) + $t, 2);
        $monedas[$m] = true;
    }
    $monedas = array_keys($monedas);
    usort($monedas, fn($a, $b) => ($a === 'CRC' ? 0 : 1) <=> ($b === 'CRC' ? 0 : 1) ?: strcmp($a, $b));
    $rows = array_values($dias);
    if (($_GET['csv'] ?? '') === '1') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="cierres-sinpe-' . date('Ymd-His') . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF");
        fputcsv($o, array_merge(['Fecha', 'Cantidad'], array_map(fn($m) => "Total $m", $monedas)), ';');
        $f = fn(?float $v) => $v === null ? '' : number_format($v, 2, ',', '');
        foreach ($rows as $r) fputcsv($o, array_merge([$r['fecha'] ?? 'Sin fecha', $r['cantidad']], array_map(fn($m) => $f($r['totales'][$m] ?? null), $monedas)), ';');
        fputcsv($o, array_merge(['Total general', $gen['cantidad']], array_map(fn($m) => $f($gen['totales'][$m] ?? null), $monedas)), ';');
        fclose($o);
        exit;
    }
    return ['ok' => true, 'monedas' => $monedas, 'dias' => $rows, 'general' => $gen, 'desde' => (string)($_GET['desde'] ?? ''), 'hasta' => (string)($_GET['hasta'] ?? '')];
}
