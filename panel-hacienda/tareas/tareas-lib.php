<?php
declare(strict_types=1);
/** Tareas programadas del corte (caja/mensajeria/prefacturas en .106 y respaldo en .100). */

function ph_tareas_defs(): array
{
    return [
        ['id' => 'caja_correo', 'nombre' => 'Cierre de caja (correo)', 'descripcion' => 'panel-hacienda/correo/caja-cierre.php · formato nuevo (caja_correo_nuevo.php), solo lectura de hfacturas/cxc/egresos/bancos; envía por el SMTP de Configuración → Correo a los destinatarios configurados', 'hora' => '17:15', 'servidor' => 'pat-php-app01 (.106)'],
        ['id' => 'mensajeria_update', 'nombre' => 'Actualizar mensajería', 'descripcion' => 'utilitarios/mensajeria_update.php · restablece existencias de códigos 9SM, 9ENCOMIENDA, 9IMPRESIONZL, 9SERVDIGITALZL y 9TM', 'hora' => '17:28', 'servidor' => 'pat-php-app01 (.106)'],
        ['id' => 'prefacturas_update', 'nombre' => 'Limpiar prefacturas', 'descripcion' => 'utilitarios/prefacturas_update.php · DELETE de hprefacturas, hpregeneral y tmp_devol', 'hora' => '17:48', 'servidor' => 'pat-php-app01 (.106)'],
        ['id' => 'actividades_comerciales', 'nombre' => 'Actividades comerciales', 'descripcion' => 'web_paticas_v2/FacturaElectronica/Utils/ActualizadorActividadComercial.php · consulta a Hacienda la actividad principal de los clientes sin ella: solo los nunca intentados o con reintento vencido (los fallos se clasifican en ClientesNoEncontrados; definitivos se reintentan a los 30 días, temporales con espera creciente). Una sola corrida a la vez (flock); tope de 25 min por corrida', 'hora' => 'cada 30 min', 'servidor' => 'pat-php-app01 (.106)'],
        ['id' => 'backup_inventario', 'nombre' => 'Respaldo BD inventario', 'descripcion' => 'BACKUP DATABASE inventario WITH COMPRESSION, CHECKSUM + RESTORE VERIFYONLY (retención 14 días)', 'hora' => '18:00', 'servidor' => 'pat-sql-web01 (.100)'],
        ['id' => 'codigo_respaldo', 'nombre' => 'Respaldo de código', 'descripcion' => 'Cada 6 horas revisa /var/www/lospaticas/sistema. Si hay cambios, hace push a github.com/cquiroscrc/sistema y sube un tar.gz a MEGA /Respaldos/codigo (conserva los 14 más recientes). Si no hay cambios, no envía nada. No toca el repositorio de producción.', 'hora' => 'cada 6 horas', 'servidor' => 'pat-php-app01 (.106)'],
    ];
}

function ph_tareas_parse(string $text): array
{
    $timer = []; $svc = []; $log = []; $sec = 'timer';
    foreach (preg_split('/\r\n|\n/', $text) as $l) {
        if ($l === '---SERVICE---') { $sec = 'svc'; continue; }
        if ($l === '---LOG---') { $sec = 'log'; continue; }
        if ($sec === 'log') { if ($l !== '') $log[] = $l; continue; }
        if ($l !== '' && str_contains($l, '=')) {
            [$k, $v] = explode('=', $l, 2);
            if ($sec === 'timer') $timer[$k] = $v; else $svc[$k] = $v;
        }
    }
    return [ph_fechas_local($timer), ph_fechas_local($svc), $log];
}


const PH_HORARIO_DIAS = [
    'Mon' => 'lunes', 'Tue' => 'martes', 'Wed' => 'miércoles',
    'Thu' => 'jueves', 'Fri' => 'viernes', 'Sat' => 'sábado', 'Sun' => 'domingo',
];

/** Normaliza HH:MM. */
function ph_horario_hora(string $hora): ?string
{
    if (!preg_match('/^([0-9]{1,2}):([0-9]{2})$/', trim($hora), $m)) return null;
    $h = (int)$m[1]; $min = (int)$m[2];
    if ($h > 23 || $min > 59) return null;
    return sprintf('%02d:%02d', $h, $min);
}

/** Arma el token que acepta paticas-tareas-ctl schedule. */
function ph_horario_token(string $tipo, array $p): ?string
{
    $tipo = trim($tipo);
    if ($tipo === 'diaria') {
        $hora = ph_horario_hora((string)($p['hora'] ?? ''));
        return $hora ? "diaria:$hora" : null;
    }
    if ($tipo === 'intervalo') {
        $unidad = (string)($p['unidad'] ?? '');
        if (!in_array($unidad, ['minutos', 'horas'], true)) return null;
        if (!preg_match('/^[0-9]{1,2}$/', (string)($p['cada'] ?? ''))) return null;
        $n = (int)$p['cada'];
        if ($unidad === 'minutos' && ($n < 1 || $n > 59)) return null;
        if ($unidad === 'horas' && ($n < 1 || $n > 23)) return null;
        return "intervalo:$unidad:$n";
    }
    if ($tipo === 'semanal') {
        $dia = (string)($p['dia'] ?? '');
        $hora = ph_horario_hora((string)($p['hora'] ?? ''));
        if (!isset(PH_HORARIO_DIAS[$dia]) || !$hora) return null;
        return "semanal:$dia:$hora";
    }
    return null;
}

/** Token validado -> OnCalendar. */
function ph_horario_oncalendar(string $token): ?string
{
    if (preg_match('/^diaria:([0-9]{2}):([0-9]{2})$/', $token, $m)) {
        if ((int)$m[1] > 23) return null;
        return "*-*-* {$m[1]}:{$m[2]}:00 America/Costa_Rica";
    }
    if (preg_match('/^intervalo:minutos:([0-9]{1,2})$/', $token, $m)) {
        $n = (int)$m[1];
        if ($n < 1 || $n > 59) return null;
        return "*-*-* *:0/{$n}:00 America/Costa_Rica";
    }
    if (preg_match('/^intervalo:horas:([0-9]{1,2})$/', $token, $m)) {
        $n = (int)$m[1];
        if ($n < 1 || $n > 23) return null;
        return "*-*-* 0/{$n}:20:00 America/Costa_Rica";
    }
    if (preg_match('/^semanal:(Mon|Tue|Wed|Thu|Fri|Sat|Sun):([0-9]{2}):([0-9]{2})$/', $token, $m)) {
        if ((int)$m[2] > 23) return null;
        return "{$m[1]} *-*-* {$m[2]}:{$m[3]}:00 America/Costa_Rica";
    }
    return null;
}

function ph_horario_texto(array $h): string
{
    $tipo = $h['tipo'] ?? '';
    if ($tipo === 'diaria' && !empty($h['hora'])) return 'todos los días a las ' . $h['hora'];
    if ($tipo === 'intervalo' && !empty($h['cada']) && !empty($h['unidad'])) {
        $u = $h['unidad'] === 'horas' ? ((int)$h['cada'] === 1 ? 'hora' : 'horas') : ((int)$h['cada'] === 1 ? 'minuto' : 'minutos');
        return 'cada ' . $h['cada'] . ' ' . $u;
    }
    if ($tipo === 'semanal' && !empty($h['dia']) && !empty($h['hora'])) {
        $dia = PH_HORARIO_DIAS[$h['dia']] ?? $h['dia'];
        return 'los ' . $dia . ' a las ' . $h['hora'];
    }
    return trim((string)($h['oncalendar'] ?? $h['texto'] ?? ''));
}

/** Interpreta TimersCalendar o una expresión OnCalendar. */
function ph_horario_parse(?string $cal): array
{
    $raw = trim((string)$cal);
    $expr = $raw;
    if (preg_match('/OnCalendar=([^;]+)/', $raw, $m)) $expr = trim($m[1]);
    $oncal = $expr;
    $expr = preg_replace('/\s+America\/Costa_Rica$/', '', $expr) ?? $expr;
    $expr = trim($expr);
    $base = ['oncalendar' => $oncal];
    if (preg_match('/^\*-\*-\* ([0-9]{2}):([0-9]{2}):00$/', $expr, $m)) {
        $h = ['tipo' => 'diaria', 'hora' => $m[1] . ':' . $m[2]] + $base;
        $h['texto'] = ph_horario_texto($h);
        return $h;
    }
    if (preg_match('/^(?:\*-\*-\* )?\*:0*\/([0-9]{1,2})(?::00)?$/', $expr, $m)) {
        $h = ['tipo' => 'intervalo', 'cada' => (int)$m[1], 'unidad' => 'minutos'] + $base;
        $h['texto'] = ph_horario_texto($h);
        return $h;
    }
    if (preg_match('/^(?:\*-\*-\* )?0+\/([0-9]{1,2}):([0-9]{2}):00$/', $expr, $m)) {
        if ((int)$m[2] > 59) return ['tipo' => 'otro', 'oncalendar' => $oncal, 'texto' => $oncal !== '' ? $oncal : '—'];
        $h = ['tipo' => 'intervalo', 'cada' => (int)$m[1], 'unidad' => 'horas'] + $base;
        $h['texto'] = ph_horario_texto($h);
        return $h;
    }
    if (preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun) \*-\*-\* ([0-9]{2}):([0-9]{2}):00$/', $expr, $m)) {
        $h = ['tipo' => 'semanal', 'dia' => $m[1], 'hora' => $m[2] . ':' . $m[3]] + $base;
        $h['texto'] = ph_horario_texto($h);
        return $h;
    }
    return ['tipo' => 'otro', 'oncalendar' => $oncal, 'texto' => $oncal !== '' ? $oncal : '—'];
}

/** Próxima corrida según systemd-analyze (sin cambiar nada). */
function ph_horario_preview(string $oncal): ?string
{
    $out = []; $rc = 0;
    exec('/usr/bin/systemd-analyze calendar ' . escapeshellarg($oncal) . ' 2>/dev/null', $out, $rc);
    foreach ($out as $l) {
        if (preg_match('/Next elapse:\s+(.+)/', $l, $m)) return ph_fecha_local(trim($m[1]));
    }
    return null;
}

function ph_tarea_resultado(array $item): string
{
    if (!empty($item['corriendo'])) return 'en_curso';
    $svc = $item['servicio'] ?? [];
    $res = (string)($svc['Result'] ?? '');
    $exit = trim((string)($svc['ExecMainExitTimestamp'] ?? ''));
    $start = trim((string)($svc['ExecMainStartTimestamp'] ?? ''));
    $last = trim((string)(($item['timer']['LastTriggerUSec'] ?? '')));
    $vacio = static fn(string $s): bool => $s === '' || $s === 'n/a' || $s === '0' || $s === '—';
    if ($vacio($exit) && $vacio($start) && $vacio($last)) return 'nunca';
    if ($res === 'success' || $res === 'Success') return 'ok';
    if ($res === '') return $vacio($exit) && $vacio($start) ? 'nunca' : 'ok';
    return 'error';
}

function ph_tarea_ultima(array $item): string
{
    $svc = $item['servicio'] ?? [];
    if (!empty($item['corriendo'])) {
        $s = trim((string)($svc['ExecMainStartTimestamp'] ?? ''));
        if ($s !== '') return $s;
    }
    foreach (['ExecMainExitTimestamp', 'ExecMainStartTimestamp'] as $k) {
        $s = trim((string)($svc[$k] ?? ''));
        if ($s !== '' && $s !== 'n/a' && $s !== '0') return $s;
    }
    $s = trim((string)($item['timer']['LastTriggerUSec'] ?? ''));
    return ($s !== '' && $s !== 'n/a' && $s !== '0') ? $s : '';
}

function ph_tarea_enriquecer(array $item): array
{
    $horario = ph_horario_parse((string)($item['timer']['TimersCalendar'] ?? ''));
    if (($horario['texto'] ?? '') !== '' && $horario['texto'] !== '—') $item['hora'] = $horario['texto'];
    $item['horario'] = $horario;
    $item['resultado'] = ph_tarea_resultado($item);
    $item['ultima'] = ph_tarea_ultima($item);
    $item['proxima'] = (string)($item['timer']['NextElapseUSecRealtime'] ?? '');
    return $item;
}

function api_tareas(): array
{
    $out = [];
    foreach (ph_tareas_defs() as $d) {
        $lines = []; $rc = 0;
        exec('/usr/bin/sudo -n /usr/local/sbin/paticas-tareas-ctl ' . escapeshellarg($d['id']) . ' status 2>&1', $lines, $rc);
        [$timer, $svc, $log] = ph_tareas_parse(implode("\n", $lines));
        if (in_array($d['id'], PH_TAREAS_HTML, true)) $log = ph_log_sin_html($log);
        $enabled = (($timer['UnitFileState'] ?? '') === 'enabled');
        $item = ph_tarea_enriquecer($d + [
            'enabled' => $enabled,
            'corriendo' => (($svc['ActiveState'] ?? '') === 'activating'),
            'timer' => $timer,
            'servicio' => $svc,
            'log' => array_values(array_slice($log, -40)),
        ]);
        if ($rc !== 0 && !$timer) $item['log_error'] = 'No se pudo leer el estado (rc=' . $rc . ')';
        $out[] = $item;
    }
    return ['ok' => true, 'tareas' => $out];
}

function api_tarea(): array
{
    $id = (string)($_POST['id'] ?? '');
    $acc = (string)($_POST['accion'] ?? '');
    $defs = [];
    foreach (ph_tareas_defs() as $d) $defs[$d['id']] = $d;
    $palabras = ['enable' => 'ACTIVAR', 'disable' => 'DESACTIVAR', 'start' => 'EJECUTAR'];
    $verbos = ['enable' => 'HABILITADA', 'disable' => 'DESHABILITADA', 'start' => 'INICIADA'];
    if (!isset($defs[$id], $palabras[$acc])) return ['ok' => false, 'error' => 'Acción o tarea inválida'];
    $word = $palabras[$acc];
    if (($_POST['confirmar'] ?? '') !== $word) {
        ph_accion_log("tarea $id: $acc rechazado (sin palabra de confirmacion)");
        return ['ok' => false, 'error' => "Escriba $word para confirmar"];
    }
    $out = []; $rc = 0;
    exec('/usr/bin/sudo -n /usr/local/sbin/paticas-tareas-ctl ' . escapeshellarg($id) . ' ' . escapeshellarg($acc) . ' 2>&1', $out, $rc);
    $nombre = $defs[$id]['nombre'];
    ph_accion('tarea: ' . $nombre . ' ' . $verbos[$acc] . " (rc=$rc)", $rc === 0 ? 'Info' : 'Error');
    return ['ok' => $rc === 0, 'rc' => $rc, 'salida' => implode("\n", $out)];
}

function ph_horario_params_de_request(): array
{
    return [
        'hora' => (string)($_REQUEST['hora'] ?? ''),
        'cada' => (string)($_REQUEST['cada'] ?? ''),
        'unidad' => (string)($_REQUEST['unidad'] ?? ''),
        'dia' => (string)($_REQUEST['dia'] ?? ''),
    ];
}

function api_tarea_horario_preview(): array
{
    $tipo = (string)($_GET['tipo'] ?? $_POST['tipo'] ?? '');
    $token = ph_horario_token($tipo, ph_horario_params_de_request());
    $oncal = $token ? ph_horario_oncalendar($token) : null;
    if (!$oncal) return ['ok' => false, 'error' => 'Horario inválido'];
    $proxima = ph_horario_preview($oncal);
    $horario = ph_horario_parse($oncal);
    return ['ok' => true, 'token' => $token, 'oncalendar' => $oncal, 'horario' => $horario, 'proxima' => $proxima, 'texto' => $horario['texto']];
}

function api_tarea_horario(): array
{
    $id = (string)($_POST['id'] ?? '');
    $defs = [];
    foreach (ph_tareas_defs() as $d) $defs[$d['id']] = $d;
    if (!isset($defs[$id])) return ['ok' => false, 'error' => 'Tarea inválida'];
    $tipo = (string)($_POST['tipo'] ?? '');
    $token = ph_horario_token($tipo, ph_horario_params_de_request());
    $oncal = $token ? ph_horario_oncalendar($token) : null;
    if (!$oncal) return ['ok' => false, 'error' => 'Horario inválido'];
    $antes = '';
    $lines = []; $rc = 0;
    exec('/usr/bin/sudo -n /usr/local/sbin/paticas-tareas-ctl ' . escapeshellarg($id) . ' status 2>&1', $lines, $rc);
    if ($rc === 0) {
        [$timer] = ph_tareas_parse(implode("\n", $lines));
        $antes = ph_horario_parse((string)($timer['TimersCalendar'] ?? ''))['texto'] ?? '';
    }
    $out = []; $rc = 0;
    exec('/usr/bin/sudo -n /usr/local/sbin/paticas-tareas-ctl ' . escapeshellarg($id) . ' schedule ' . escapeshellarg($token) . ' 2>&1', $out, $rc);
    $horario = ph_horario_parse($oncal);
    $timer = [];
    if ($rc === 0) [$timer] = ph_tareas_parse(implode("\n", $out));
    if ($rc === 0 && !empty($timer['TimersCalendar'])) $horario = ph_horario_parse((string)$timer['TimersCalendar']);
    $proxima = (string)($timer['NextElapseUSecRealtime'] ?? '');
    if ($proxima === '') $proxima = (string)(ph_horario_preview($oncal) ?? '');
    $nombre = $defs[$id]['nombre'];
    $texto = $horario['texto'] ?? $oncal;
    $msg = 'tarea: ' . $nombre . ' horario ' . ($antes !== '' ? $antes . ' → ' : '') . $texto;
    if ($proxima !== '') $msg .= ' (próxima: ' . $proxima . ')';
    $msg .= " (rc=$rc)";
    ph_accion($msg, $rc === 0 ? 'Info' : 'Error');
    if ($rc !== 0) {
        $detalle = trim(implode("\n", $out));
        $detalle = trim((string)preg_replace('/\s+/', ' ', $detalle));
        $err = 'No se pudo cambiar el horario';
        if ($detalle !== '') $err .= ': ' . mb_substr($detalle, 0, 240);
        return ['ok' => false, 'error' => $err, 'salida' => implode("\n", $out), 'rc' => $rc];
    }
    return [
        'ok' => true,
        'horario' => $horario,
        'texto' => $texto,
        'proxima' => $proxima,
        'timer' => $timer,
        'enabled' => (($timer['UnitFileState'] ?? '') === 'enabled'),
        'activa' => (($timer['ActiveState'] ?? '') === 'active'),
    ];
}

/** Resumen compacto para el Dashboard (sin el registro). */
function ph_tareas_resumen(): array
{
    $r = api_tareas();
    $out = [];
    foreach ($r['tareas'] as $t) {
        $out[] = [
            'id' => $t['id'],
            'nombre' => $t['nombre'],
            'enabled' => !empty($t['enabled']),
            'corriendo' => !empty($t['corriendo']),
            'resultado' => $t['resultado'] ?? 'nunca',
            'ultima' => $t['ultima'] ?? '',
            'proxima' => $t['proxima'] ?? '',
            'hora' => $t['hora'] ?? '',
        ];
    }
    return $out;
}

function ph_log_normalizar(string $texto): array
{
    $texto = str_replace("\r", "\n", $texto);
    $bruto = preg_split("/\n/", $texto) ?: [];
    $limpio = [];
    $previo = false;
    $truncado = false;
    foreach ($bruto as $linea) {
        $linea = rtrim((string)$linea);
        if ($linea === '') continue;
        if (strlen($linea) > 500) {
            $linea = substr($linea, 0, 500) . '…';
            $truncado = true;
        }
        $avance = str_contains($linea, 'TRANSFERRING');
        if ($avance && $previo) array_pop($limpio);
        $limpio[] = $linea;
        $previo = $avance;
    }
    if (count($limpio) > 4000) {
        $limpio = array_slice($limpio, -4000);
        $truncado = true;
    }
    return [$limpio, $truncado];
}

/** Texto limpio de la salida HTML de los utilitarios (misma logica que /usr/local/sbin/paticas-solo-texto):
 *  sin <script>, <br> y cierres de bloque como saltos de linea, sin etiquetas, sin lineas vacias. */
function ph_log_sin_html(array $lineas): array
{
    $t = implode("\n", array_map('strval', $lineas));
    $t = preg_replace('/<!--.*?-->/s', '', $t);
    $t = preg_replace('#<script\b.*?</script\s*>#is', "\n", $t);
    $t = preg_replace('#\A.*</script\s*>#is', '', $t);
    $t = preg_replace('#<script\b.*\z#is', '', $t);
    $t = preg_replace('#<br\s*/?>#i', "\n", $t);
    $t = preg_replace('#</(?:h[1-6]|p|div|li|tr|table|title|pre|blockquote|center)\s*>#i', "\n", $t);
    $t = html_entity_decode(strip_tags((string)$t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $out = [];
    foreach (preg_split('/\r\n|\n|\r/', $t) as $l) { $l = trim($l); if ($l !== '') $out[] = $l; }
    return $out;
}

/** Tareas cuya salida es HTML de los utilitarios. */
const PH_TAREAS_HTML = ['caja_correo', 'mensajeria_update', 'prefacturas_update'];

function ph_log_archivo(string $path): array
{
    if (!is_file($path) || !is_readable($path)) return [[], false];
    $fh = fopen($path, 'rb');
    if ($fh === false) return [[], false];
    $tamano = filesize($path);
    $cortado = false;
    if (is_int($tamano) && $tamano > 1500000) {
        fseek($fh, -1500000, SEEK_END);
        fgets($fh);
        $cortado = true;
    }
    $texto = stream_get_contents($fh);
    fclose($fh);
    [$lineas, $truncado] = ph_log_normalizar(is_string($texto) ? $texto : '');
    return [$lineas, $cortado || $truncado];
}

function api_tarea_log(): array
{
    $id = (string)($_GET['id'] ?? '');
    $defs = [];
    foreach (ph_tareas_defs() as $d) $defs[$d['id']] = $d;
    if (!isset($defs[$id])) return ['ok' => false, 'error' => 'Tarea inválida'];
    $locales = [
        'caja_correo' => '/var/log/lospaticas/caja-correo.log',
        'mensajeria_update' => '/var/log/lospaticas/mensajeria-update.log',
        'prefacturas_update' => '/var/log/lospaticas/prefacturas-update.log',
        'actividades_comerciales' => '/var/log/lospaticas/actividades-comerciales.log',
        'codigo_respaldo' => '/var/log/lospaticas/codigo-respaldo.log',
    ];
    if (isset($locales[$id])) {
        [$lineas, $truncado] = ph_log_archivo($locales[$id]);
        if (in_array($id, PH_TAREAS_HTML, true)) $lineas = ph_log_sin_html($lineas);
        return ['ok' => true, 'id' => $id, 'lineas' => $lineas, 'truncado' => $truncado];
    }
    $out = []; $rc = 0;
    exec('/usr/bin/sudo -n /usr/local/sbin/paticas-tareas-ctl ' . escapeshellarg($id) . ' log 2>&1', $out, $rc);
    if ($rc !== 0) return ['ok' => false, 'error' => 'No se pudo leer el registro', 'salida' => implode("\n", $out)];
    [$lineas, $truncado] = ph_log_normalizar(implode("\n", $out));
    return ['ok' => true, 'id' => $id, 'lineas' => $lineas, 'truncado' => $truncado];
}

/* ---------------- Respaldos de inventario: archivos locales (.100) y MEGA ---------------- */
const PH_RESPALDO_RE = '/^inventario_\d{8}_\d{4}\.bak$/';
const PH_CTL = '/usr/local/sbin/paticas-tareas-ctl';

/** Ejecuta paticas-tareas-ctl backup_inventario <accion> [nombre] por sudo; devuelve [rc, stdout, stderr]. */
function ph_backup_ctl(string $accion, string $nombre = ''): array
{
    $cmd = ['/usr/bin/sudo', '-n', PH_CTL, 'backup_inventario', $accion];
    if ($nombre !== '') $cmd[] = $nombre;
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return [127, '', 'no se pudo ejecutar'];
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out, trim($err)];
}

function ph_respaldo_origen(string $o): string
{
    return in_array($o, ['local', 'mega'], true) ? $o : '';
}

/** Lista archivos de un origen: ['ok', 'configurado', 'error', 'archivos' => [[nombre, bytes, fecha]]]. */
function ph_respaldo_listar(string $origen): array
{
    if ($origen === 'mega') {
        [$rc, $out] = ph_backup_ctl('mega-status');
        if (trim($out) !== 'OK') {
            $motivo = preg_replace('/^NO_CONFIGURADO\s*/', '', trim($out)) ?: 'sin respuesta de pat-sql-web01';
            return ['ok' => false, 'configurado' => false, 'error' => 'MEGA no configurado: ' . $motivo, 'archivos' => []];
        }
    }
    [$rc, $out, $err] = ph_backup_ctl($origen === 'mega' ? 'mega-files' : 'files');
    if ($rc !== 0) return ['ok' => false, 'configurado' => true, 'error' => 'No se pudo listar (' . ($err ?: "rc=$rc") . ')', 'archivos' => []];
    $arch = [];
    foreach (preg_split('/\n/', trim($out)) as $l) {
        $c = explode("\t", trim($l));
        if (count($c) !== 3 || !preg_match(PH_RESPALDO_RE, $c[0]) || !ctype_digit($c[1])) continue;
        $ts = (int)floor((float)$c[2]);
        $arch[] = ['nombre' => $c[0], 'bytes' => (int)$c[1], 'fecha' => $ts > 0 ? date('Y-m-d H:i:s', $ts) : ''];
    }
    usort($arch, fn($a, $b) => strcmp($b['nombre'], $a['nombre']));
    return ['ok' => true, 'configurado' => true, 'archivos' => $arch];
}

function api_respaldos(): array
{
    $o = ph_respaldo_origen((string)($_GET['origen'] ?? ''));
    if ($o === '') return ['ok' => false, 'error' => 'Origen inválido'];
    session_write_close();   // MEGA puede tardar; no bloquear otras peticiones
    return ['origen' => $o] + ph_respaldo_listar($o);
}

function api_respaldo_borrar(): array
{
    $o = ph_respaldo_origen((string)($_POST['origen'] ?? ''));
    $n = (string)($_POST['nombre'] ?? '');
    $sinc = ($_POST['sincronizar'] ?? '') === '1';
    if ($o === '' || !preg_match(PH_RESPALDO_RE, $n)) return ['ok' => false, 'error' => 'Archivo inválido'];
    if (($_POST['confirmar'] ?? '') !== 'ELIMINAR') {
        ph_accion_log("respaldo: borrado de $o/$n rechazado (sin palabra de confirmacion)");
        return ['ok' => false, 'error' => 'Escriba ELIMINAR para confirmar'];
    }
    $etq = ['local' => 'local (pat-sql-web01)', 'mega' => 'MEGA'];
    $res = [];
    $orden = [$o];
    if ($sinc) $orden[] = $o === 'local' ? 'mega' : 'local';
    foreach ($orden as $i => $org) {
        if ($i > 0) {
            // Solo si existe un archivo con el mismo nombre en la otra pestaña
            $l = ph_respaldo_listar($org);
            if (!$l['ok']) { $res[] = ['origen' => $org, 'ok' => false, 'mensaje' => $l['error']]; continue; }
            if (!in_array($n, array_column($l['archivos'], 'nombre'), true)) { $res[] = ['origen' => $org, 'ok' => true, 'mensaje' => 'no existía']; continue; }
        }
        [$rc, $out, $err] = ph_backup_ctl($org === 'mega' ? 'mega-delete' : 'delete', $n);
        $ok = $rc === 0;
        ph_accion("respaldo: ELIMINADO $n en " . $etq[$org] . ($sinc ? ' (borrado sincronizado)' : '') . ($ok ? '' : " — fallo rc=$rc " . mb_substr($err, 0, 200)), $ok ? 'Info' : 'Error');
        $res[] = ['origen' => $org, 'ok' => $ok, 'mensaje' => $ok ? 'eliminado' : ($err ?: "rc=$rc")];
        if (!$ok && $i === 0) break;
    }
    ph_espacio_invalidar();
    return ['ok' => $res[0]['ok'], 'resultados' => $res, 'error' => $res[0]['ok'] ? null : 'No se pudo eliminar: ' . $res[0]['mensaje']];
}

/** Descarga en streaming (descargar.php, pool FPM sin limite de tiempo). No carga el archivo en memoria. */
function ph_respaldo_descargar(): never
{
    $o = ph_respaldo_origen((string)($_GET['origen'] ?? ''));
    $n = (string)($_GET['nombre'] ?? '');
    if ($o === '' || !preg_match(PH_RESPALDO_RE, $n)) ph_json(['ok' => false, 'error' => 'Archivo inválido'], 400);
    $l = ph_respaldo_listar($o);
    $tam = null;
    foreach ($l['archivos'] as $a) if ($a['nombre'] === $n) $tam = $a['bytes'];
    if ($tam === null) ph_json(['ok' => false, 'error' => $l['ok'] ? 'El archivo no existe' : $l['error']], 404);
    ph_accion("respaldo: descarga iniciada $n desde " . ($o === 'mega' ? 'MEGA' : 'local') . " ($tam bytes)");
    session_write_close();   // no bloquear otras peticiones del panel durante la descarga
    @set_time_limit(0);
    ignore_user_abort(true);
    while (ob_get_level() > 0) ob_end_clean();
    $cmd = ['/usr/bin/sudo', '-n', PH_CTL, 'backup_inventario', $o === 'mega' ? 'mega-download' : 'download', $n];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) ph_json(['ok' => false, 'error' => 'No se pudo iniciar la descarga'], 500);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $n . '"');
    header('Content-Length: ' . $tam);
    header('X-Accel-Buffering: no');
    $enviado = 0;
    while (!feof($pipes[1])) {
        $b = fread($pipes[1], 1 << 20);
        if ($b === false || $b === '') { if (feof($pipes[1])) break; continue; }
        echo $b; flush();
        $enviado += strlen($b);
        if (connection_aborted()) break;
    }
    $cortada = connection_aborted() || $enviado < $tam;
    if (!feof($pipes[1])) proc_terminate($p);
    fclose($pipes[1]);
    $rc = proc_close($p);
    ph_accion_log("respaldo: descarga $n " . ($cortada ? 'INTERRUMPIDA' : 'completa') . " bytes=$enviado de $tam rc=$rc");
    exit;
}

/* ---------------- Cierre de caja: destinatarios del correo ---------------- */
const PH_CAJA_CFG = PH_DATA . '/caja-destinatarios.json';
// Desactivado: destinatarios solo desde Configuración del panel (Carlos 2026-11-14)
// const PH_CAJA_DEFECTO = ['hhernandezv@lospaticas.com'];
const PH_CAJA_DEFECTO = [];

function ph_caja_destinatarios(): array
{
    $j = is_readable(PH_CAJA_CFG) ? json_decode((string)file_get_contents(PH_CAJA_CFG), true) : null;
    $l = is_array($j) && isset($j['destinatarios']) && is_array($j['destinatarios']) ? array_values(array_filter($j['destinatarios'], 'is_string')) : [];
    return [$l ?: PH_CAJA_DEFECTO, is_array($j) ? $j : []];
}

function api_caja_config(): array
{
    [$l, $j] = ph_caja_destinatarios();
    return ['ok' => true, 'destinatarios' => $l, 'actualizado' => $j['actualizado'] ?? null, 'usuario' => $j['usuario'] ?? null,
        'predeterminado' => PH_CAJA_DEFECTO, 'tarea_habilitada' => trim((string)shell_exec('/usr/bin/systemctl is-enabled paticas-caja-correo.timer 2>/dev/null')) === 'enabled'];
}

function api_caja_config_guardar(): array
{
    $crudo = preg_split('/[\s,;]+/', (string)($_POST['destinatarios'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $lista = []; $malos = [];
    foreach ($crudo as $e) {
        $e = trim($e);
        if (strlen($e) > 254 || !filter_var($e, FILTER_VALIDATE_EMAIL)) { $malos[] = $e; continue; }
        $lista[strtolower($e)] = $e;
    }
    if ($malos) return ['ok' => false, 'error' => 'Correos inválidos: ' . implode(', ', array_slice($malos, 0, 5))];
    if (!$lista) return ['ok' => false, 'error' => 'Indique al menos un destinatario'];
    if (count($lista) > 20) return ['ok' => false, 'error' => 'Máximo 20 destinatarios'];
    [$antes] = ph_caja_destinatarios();
    $nueva = array_values($lista);
    $datos = ['destinatarios' => $nueva, 'actualizado' => date('Y-m-d H:i:s'), 'usuario' => ph_user()];
    if (!is_dir(PH_DATA)) @mkdir(PH_DATA, 0700, true);
    $tmp = PH_CAJA_CFG . '.tmp' . getmypid();
    if (file_put_contents($tmp, json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false || !rename($tmp, PH_CAJA_CFG)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'No se pudo guardar la configuración'];
    }
    @chmod(PH_CAJA_CFG, 0640);
    ph_accion('cierre de caja: destinatarios ' . implode(', ', $antes) . ' -> ' . implode(', ', $nueva));
    return ['ok' => true, 'destinatarios' => $nueva, 'actualizado' => $datos['actualizado'], 'usuario' => $datos['usuario']];
}

/* ---------------- Espacio en disco y respaldos (Resumen) ---------------- */
const PH_ESPACIO_CACHE = PH_DATA . '/espacio-cache.json';
const PH_ESPACIO_TTL_100 = 120;    // df/du de pat-sql-web01 por SSH
const PH_ESPACIO_TTL_MEGA = 600;   // MEGA es lento: 10 min

function ph_df_local(string $ruta): ?array
{
    $o = trim((string)shell_exec('/usr/bin/df -B1 --output=target,size,used,avail ' . escapeshellarg($ruta) . ' 2>/dev/null | tail -1'));
    $c = preg_split('/\s+/', $o);
    if (count($c) !== 4 || !ctype_digit($c[1])) return null;
    return ['montaje' => $c[0], 'total' => (int)$c[1], 'usado' => (int)$c[2], 'libre' => (int)$c[3]];
}

function ph_espacio_100(): array
{
    [$rc, $out, $err] = ph_backup_ctl('espacio');
    if ($rc !== 0) return ['ok' => false, 'error' => $err ?: "rc=$rc"];
    $r = ['ok' => true];
    foreach (preg_split('/\n/', trim($out)) as $l) {
        $c = explode("\t", trim($l));
        if ($c[0] === 'DISK' && count($c) === 5) $r['disco'] = ['montaje' => $c[1], 'total' => (int)$c[2], 'usado' => (int)$c[3], 'libre' => (int)$c[4]];
        if ($c[0] === 'BACKUP' && count($c) === 3) $r['respaldos'] = ['archivos' => (int)$c[1], 'bytes' => (int)$c[2]];
        if ($c[0] === 'CARPETA' && count($c) === 2) $r['carpeta_bytes'] = (int)$c[1];
    }
    return $r;
}

function ph_espacio_mega(): array
{
    $l = ph_respaldo_listar('mega');
    if (!$l['ok']) return ['ok' => false, 'configurado' => $l['configurado'], 'error' => $l['error']];
    $r = ['ok' => true, 'configurado' => true, 'archivos' => count($l['archivos']), 'bytes' => array_sum(array_column($l['archivos'], 'bytes'))];
    [$rc, $out] = ph_backup_ctl('mega-espacio');
    if (preg_match('/USED STORAGE:\s*(\d+)\s+[\d.]+%\s+of\s+(\d+)/', $out, $m)) {
        $r['usado'] = (int)$m[1]; $r['total'] = (int)$m[2]; $r['libre'] = max(0, (int)$m[2] - (int)$m[1]);
    }
    if (preg_match('/file versions:\s*(\d+)/', $out, $m)) $r['versiones'] = (int)$m[1];
    return $r;
}

function api_espacio(): array
{
    session_write_close();
    $cache = is_readable(PH_ESPACIO_CACHE) ? (json_decode((string)file_get_contents(PH_ESPACIO_CACHE), true) ?: []) : [];
    $ahora = time(); $cambio = false;
    foreach (['s100' => [PH_ESPACIO_TTL_100, 'ph_espacio_100'], 'mega' => [PH_ESPACIO_TTL_MEGA, 'ph_espacio_mega']] as $k => [$ttl, $fn]) {
        if (!isset($cache[$k]['t']) || $ahora - (int)$cache[$k]['t'] > $ttl) {
            $cache[$k] = ['t' => $ahora, 'd' => $fn()];
            $cambio = true;
        }
    }
    if ($cambio) {
        $tmp = PH_ESPACIO_CACHE . '.tmp' . getmypid();
        if (file_put_contents($tmp, json_encode($cache), LOCK_EX) !== false) rename($tmp, PH_ESPACIO_CACHE);
    }
    $s100 = $cache['s100']['d']; $mega = $cache['mega']['d'];
    $leido = fn(string $k) => date('Y-m-d H:i:s', (int)$cache[$k]['t']);
    $discos = [];
    $discos[] = ['servidor' => 'pat-sql-web01 (.100)', 'leido' => $leido('s100')] + ($s100['disco'] ?? ['error' => $s100['error'] ?? 'sin datos']);
    $l106 = ph_df_local('/');
    $discos[] = ['servidor' => 'pat-php-app01 (.106)', 'leido' => date('Y-m-d H:i:s')] + ($l106 ?? ['error' => 'sin datos']);
    return ['ok' => true, 'discos' => $discos, 'respaldos' => [
        'local' => ['leido' => $leido('s100'), 'carpeta_bytes' => $s100['carpeta_bytes'] ?? null] + ($s100['respaldos'] ?? ['error' => $s100['error'] ?? 'sin datos']),
        'mega' => ['leido' => $leido('mega')] + $mega,
    ]];
}

/** Tras borrar archivos, invalida la cache del Resumen. */
function ph_espacio_invalidar(): void { @unlink(PH_ESPACIO_CACHE); }
