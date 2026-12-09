<?php
declare(strict_types=1);
/*
 * Bancos > Transferencias SINPE MOVIL: configuracion, deteccion y extraccion (compartido por api.php y sinpe-sync.php).
 *  - Reglas y datos IMAP en dbo.SINPE_CONFIG (clave/valor). Los valores por defecto salen de sinpe_defaults().
 *  - La contrasena IMAP se guarda cifrada (sodium secretbox, clave /etc/lospaticas/smtp.key, igual que la del SMTP del panel)
 *    y NUNCA se devuelve por la API ni se escribe en logs.
 *  - Lectura IMAP: reutiliza BzImap (buzon/buzon-lib.php), que es SOLO LECTURA (EXAMINE + BODY.PEEK). PHP no tiene ext imap.
 */
require_once dirname(__DIR__) . '/buzon/buzon-lib.php';
require_once dirname(__DIR__) . '/correo/correo-lib.php';

const SINPE_ESTADO = '/var/lib/lospaticas/panel/sinpe-estado.json';
const SINPE_LOG = '/var/lib/lospaticas/panel/sinpe-sync.log';
const SINPE_UNIT = 'paticas-sinpe';
/** Campos que extrae cada regla (nombre del campo => etiqueta). */
const SINPE_CAMPOS = ['referencia' => 'Referencia', 'telefono' => 'Teléfono', 'monto' => 'Monto', 'moneda' => 'Moneda', 'concepto' => 'Concepto',
    'fecha' => 'Fecha de aplicación', 'hora' => 'Hora de aplicación', 'cliente' => 'Cliente'];
/** Sin estos tres la transferencia queda en estado "revisar". */
const SINPE_OBLIGATORIOS = ['referencia', 'monto', 'fecha'];
const SINPE_CLAVES_REGLAS = ['filtro_remitentes', 'filtro_asunto', 'palabra_clave', 'regex_referencia', 'regex_telefono', 'regex_monto', 'regex_moneda',
    'regex_concepto', 'regex_fecha', 'regex_hora', 'regex_cliente', 'formato_fecha', 'separador_miles', 'separador_decimal'];
const SINPE_CLAVES_IMAP = ['imap_host', 'imap_port', 'imap_ssl', 'imap_usuario', 'imap_carpeta', 'dias_inicial', 'max_por_corrida'];

function sinpe_defaults(): array
{
    return [
        'filtro_remitentes' => 'notificaciones@baccredomatic.cr',
        'filtro_asunto' => 'Notificaci[oó]n\s+Transacci[oó]n\s+SINPE\s+M[oó]vil',
        'palabra_clave' => 'SINPE MOVIL',
        'regex_referencia' => 'n[uú]mero\s+de\s+referencia\s+(\d+)',
        'regex_telefono' => 'n[uú]mero\s+de\s+tel[eé]fono\s+([\d*]+)',
        'regex_monto' => 'por\s+un\s+monto\s+de\s+([\d.,]+)',
        'regex_moneda' => 'por\s+un\s+monto\s+de\s+[\d.,]+\s+(Colones|D[oó]lares|CRC|USD)',
        'regex_concepto' => 'por\s+concepto\s+(.+?)\s*,?\s+la\s+cual\s+se\s+aplic',
        'regex_fecha' => 'se\s+aplic[oó]\s+correctamente\s+el\s+(\d{1,2}/\d{1,2}/\d{4})',
        'regex_hora' => '\d{4}\s+a\s+las\s+(\d{1,2}:\d{2}(?::\d{2})?)',
        'regex_cliente' => 'Estimado\s+Cliente\s+(.+?)\s*:',
        'formato_fecha' => 'dd/MM/yyyy',
        'separador_miles' => ',',
        'separador_decimal' => '.',
        'imap_host' => 'mail.lospaticas.com',
        'imap_port' => '993',
        'imap_ssl' => '1',
        'imap_usuario' => '',
        'imap_carpeta' => 'INBOX',
        'dias_inicial' => '30',
        'max_por_corrida' => '300',
    ];
}

/* ------------------------------------------------------------------ configuracion ------------------------------------------------------------------ */

function sinpe_tablas_ok(PDO $db): bool
{
    foreach (['SINPE_CONFIG', 'SINPE_TRANSFERENCIAS', 'SINPE_BUZON_ESTADO'] as $t) if ($db->query("SELECT OBJECT_ID('dbo.$t', 'U')")->fetchColumn() === null) return false;
    return true;
}

/** Valores guardados en BD (crudos, sin la contrasena en claro). */
function sinpe_cfg_bd(PDO $db): array
{
    $o = [];
    foreach ($db->query('SELECT CLAVE, VALOR, CONVERT(varchar(19), ACTUALIZADO, 120) ACT, ACTUALIZADO_POR POR FROM dbo.SINPE_CONFIG')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $o[$r['CLAVE']] = (string)$r['VALOR'];
        if ($r['CLAVE'] !== 'imap_password') { $o['_act'] = max($o['_act'] ?? '', $r['ACT']); }
    }
    return $o;
}

/** Configuracion efectiva (defaults + BD), sin contrasena. */
function sinpe_cfg(PDO $db): array
{
    $bd = sinpe_cfg_bd($db); $d = sinpe_defaults(); $c = [];
    foreach ($d as $k => $v) $c[$k] = array_key_exists($k, $bd) ? $bd[$k] : $v;
    return $c;
}

function sinpe_password(PDO $db): string
{
    $v = $db->query("SELECT VALOR FROM dbo.SINPE_CONFIG WHERE CLAVE = 'imap_password'")->fetchColumn();
    return is_string($v) && $v !== '' ? lp_smtp_descifrar($v) : '';
}

function sinpe_password_guardada(PDO $db): bool
{
    $v = $db->query("SELECT VALOR FROM dbo.SINPE_CONFIG WHERE CLAVE = 'imap_password'")->fetchColumn();
    return is_string($v) && $v !== '';
}

function sinpe_cfg_publica(PDO $db): array
{
    $bd = sinpe_cfg_bd($db);
    $c = sinpe_cfg($db);
    return ['valores' => $c, 'defaults' => sinpe_defaults(), 'password_configurada' => sinpe_password_guardada($db),
        'actualizado' => $bd['_act'] ?? null, 'personalizado' => array_keys(array_filter($c, fn($v, $k) => $v !== sinpe_defaults()[$k], ARRAY_FILTER_USE_BOTH))];
}

function sinpe_set(PDO $db, string $clave, string $valor, string $usuario): void
{
    $u = $db->prepare('UPDATE dbo.SINPE_CONFIG SET VALOR = ?, ACTUALIZADO = SYSDATETIME(), ACTUALIZADO_POR = ? WHERE CLAVE = ?');
    $u->execute([$valor, mb_substr($usuario, 0, 60), $clave]);
    if ($u->rowCount() === 0) $db->prepare('INSERT INTO dbo.SINPE_CONFIG (CLAVE, VALOR, ACTUALIZADO_POR) VALUES (?, ?, ?)')->execute([$clave, $valor, mb_substr($usuario, 0, 60)]);
}

/* ------------------------------------------------------------------ validacion ------------------------------------------------------------------ */

/** Regex del usuario (sin delimitadores) -> patron PCRE completo (insensible a mayusculas, UTF-8). */
function sinpe_re(string $p): string { return '~' . preg_replace('/(?<!\\\\)~/', '\~', $p) . '~iu'; }

/** [ok, error, grupos] */
function sinpe_re_valida(string $p): array
{
    $m = []; $aviso = '';
    set_error_handler(function ($no, $msg) use (&$aviso) { $aviso = preg_replace('/^preg_match\(\): /', '', $msg); return true; });
    try { $r = preg_match(sinpe_re($p . '|'), '', $m, PREG_UNMATCHED_AS_NULL); } finally { restore_error_handler(); }
    if ($r === false) return [false, 'expresión regular inválida (' . ($aviso !== '' ? $aviso : preg_last_error_msg()) . ')', 0];
    return [true, '', count($m) - 1];
}

/** Formato tipo dd/MM/yyyy -> [regex con grupos d,m,y] o null. */
function sinpe_formato_fecha_re(string $f): ?string
{
    if ($f === '' || strlen($f) > 30) return null;
    $cnt = ['y' => 0, 'M' => 0, 'd' => 0];
    $re = preg_replace_callback('/yyyy|yy|MM|M|dd|d|[^yMd]+/', function ($m) use (&$cnt) {
        switch ($m[0]) {
            case 'yyyy': $cnt['y']++; return '(?P<y>\d{4})';
            case 'yy': $cnt['y']++; return '(?P<y>\d{2})';
            case 'MM': case 'M': $cnt['M']++; return '(?P<M>\d{1,2})';
            case 'dd': case 'd': $cnt['d']++; return '(?P<d>\d{1,2})';
            default: return preg_quote($m[0], '~');
        }
    }, $f);
    return $cnt === ['y' => 1, 'M' => 1, 'd' => 1] ? '~^' . $re . '$~' : null;
}

/** Valida y normaliza lo recibido del formulario sobre la config actual. Devuelve [config_completa(sin password), errores[campo=>msg]]. */
function sinpe_validar(array $in, array $actual): array
{
    $c = $actual; $e = [];
    foreach (array_merge(SINPE_CLAVES_REGLAS, SINPE_CLAVES_IMAP) as $k) if (array_key_exists($k, $in)) $c[$k] = trim((string)$in[$k]);
    foreach (['separador_miles', 'separador_decimal'] as $k) if (array_key_exists($k, $in)) $c[$k] = (string)$in[$k];   // el separador puede ser un espacio
    foreach ($c as $k => $v) if (strlen($v) > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v)) $e[$k] = 'Valor demasiado largo o con caracteres no válidos';

    $rem = array_filter(preg_split('/[\s,;]+/', $c['filtro_remitentes']));
    foreach ($rem as $r) if (!preg_match('/^(@?[a-z0-9._-]+\.[a-z]{2,}|[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,})$/i', $r)) $e['filtro_remitentes'] = "Remitente no válido: $r (use correo, @dominio o dominio, separados por coma)";
    $c['filtro_remitentes'] = implode(', ', $rem);

    if ($c['filtro_asunto'] !== '') { [$ok, $m] = sinpe_re_valida($c['filtro_asunto']); if (!$ok) $e['filtro_asunto'] = $m; }
    if ($c['palabra_clave'] === '') $e['palabra_clave'] = 'La palabra clave obligatoria no puede quedar vacía (es lo que limita la detección a SINPE MOVIL)';

    foreach (SINPE_CAMPOS as $campo => $_) {
        $k = "regex_$campo";
        if ($c[$k] === '') { if (in_array($campo, SINPE_OBLIGATORIOS, true)) $e[$k] = 'Obligatoria'; continue; }
        [$ok, $m, $g] = sinpe_re_valida($c[$k]);
        if (!$ok) $e[$k] = $m; elseif ($g < 1) $e[$k] = 'Debe tener un grupo de captura ( ) con el valor a extraer';
    }
    if (sinpe_formato_fecha_re($c['formato_fecha']) === null) $e['formato_fecha'] = 'Formato inválido: use dd, MM y yyyy (o yy) una vez cada uno, p. ej. dd/MM/yyyy';
    if (!in_array($c['separador_miles'], [',', '.', ' ', "'", ''], true)) $e['separador_miles'] = 'Use coma, punto, espacio, apóstrofo o vacío';
    if (!in_array($c['separador_decimal'], ['.', ','], true)) $e['separador_decimal'] = 'Use punto o coma';
    if (!isset($e['separador_miles']) && !isset($e['separador_decimal']) && $c['separador_miles'] === $c['separador_decimal']) $e['separador_miles'] = 'El separador de miles y el decimal deben ser distintos';

    $h = $c['imap_host'];
    if ($h !== '' && !(filter_var($h, FILTER_VALIDATE_IP) || preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $h))) $e['imap_host'] = 'Servidor inválido';
    if (!ctype_digit($c['imap_port']) || (int)$c['imap_port'] < 1 || (int)$c['imap_port'] > 65535) $e['imap_port'] = 'Puerto inválido';
    if (!in_array($c['imap_ssl'], ['0', '1'], true)) $c['imap_ssl'] = '1';
    if ($c['imap_ssl'] !== '1') $e['imap_ssl'] = 'El lector solo soporta SSL/TLS (IMAPS); no se admite conexión sin cifrar';
    if (strlen($c['imap_usuario']) > 254 || preg_match('/\s/', $c['imap_usuario'])) $e['imap_usuario'] = 'Usuario inválido';
    if ($c['imap_carpeta'] === '' || mb_strlen($c['imap_carpeta']) > 200) $e['imap_carpeta'] = 'Carpeta inválida';
    if (!ctype_digit($c['dias_inicial']) || (int)$c['dias_inicial'] > 3650) $e['dias_inicial'] = 'Entre 0 y 3650 días';
    if (!ctype_digit($c['max_por_corrida']) || (int)$c['max_por_corrida'] < 10 || (int)$c['max_por_corrida'] > 5000) $e['max_por_corrida'] = 'Entre 10 y 5000';
    if (isset($in['imap_password']) && strlen((string)$in['imap_password']) > 256) $e['imap_password'] = 'Contraseña demasiado larga';
    return [$c, $e];
}

/** Guarda la config validada (y la contrasena si viene). $borrarPass elimina la guardada. */
function sinpe_guardar_cfg(PDO $db, array $c, string $usuario, ?string $password, bool $borrarPass = false): void
{
    $db->beginTransaction();
    try {
        foreach (array_merge(SINPE_CLAVES_REGLAS, SINPE_CLAVES_IMAP) as $k) sinpe_set($db, $k, (string)$c[$k], $usuario);
        if ($borrarPass) $db->exec("DELETE FROM dbo.SINPE_CONFIG WHERE CLAVE = 'imap_password'");
        elseif ($password !== null && $password !== '') sinpe_set($db, 'imap_password', lp_smtp_cifrar($password), $usuario);
        $db->commit();
    } catch (Throwable $t) { if ($db->inTransaction()) $db->rollBack(); throw $t; }
}

/** Restaura las REGLAS (filtros, regex, formatos) a los valores por defecto. No toca el buzón IMAP ni la contraseña. */
function sinpe_restaurar_reglas(PDO $db, string $usuario): void
{
    $d = sinpe_defaults();
    $db->beginTransaction();
    try { foreach (SINPE_CLAVES_REGLAS as $k) sinpe_set($db, $k, $d[$k], $usuario); $db->commit(); }
    catch (Throwable $t) { if ($db->inTransaction()) $db->rollBack(); throw $t; }
}

/* ------------------------------------------------------------------ texto del correo ------------------------------------------------------------------ */

function sinpe_utf8(string $s): string { return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252'); }

function sinpe_html_a_texto(string $h): string
{
    $h = sinpe_utf8($h);
    $h = preg_replace('~<(script|style|head)\b[^>]*>.*?</\1>~is', ' ', $h);
    $h = preg_replace('~<br\s*/?>|</(p|div|tr|li|h[1-6]|table)>~i', "\n", $h);
    $h = preg_replace('~</t[dh]>~i', ' ', $h);
    $h = html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace("~[ \t\x{00A0}]+~u", ' ', preg_replace("~\r\n?~", "\n", $h)));
}

function sinpe_es_html(string $t): bool { return (bool)preg_match('~<\s*(html|body|table|div|p|br|span|td)\b~i', $t); }

/** Mensaje RFC822 -> remitente, asunto, message-id, texto principal y alterno (plano/HTML ya convertido). */
function sinpe_correo(string $raw): array
{
    $sep = strpos($raw, "\r\n\r\n"); $sep2 = strpos($raw, "\n\n");
    if ($sep === false || ($sep2 !== false && $sep2 < $sep)) $sep = $sep2;
    $hd = bz_headers($sep === false ? $raw : substr($raw, 0, $sep));
    $plano = ''; $html = '';
    foreach (bz_mime($raw) as $h) {
        if ($h['disp'] === 'attachment' || $h['nombre'] !== '') continue;
        if ($h['ctype'] === 'text/plain') $plano .= sinpe_utf8($h['datos']) . "\n";
        elseif ($h['ctype'] === 'text/html') $html .= sinpe_html_a_texto($h['datos']) . "\n";
    }
    $plano = trim($plano); $html = trim($html);
    if ($plano !== '' && sinpe_es_html($plano)) { $html = $html !== '' ? $html : sinpe_html_a_texto($plano); $plano = ''; }
    $from = bz_hdr_decode($hd['from'][0] ?? '');
    return ['remitente' => $from, 'asunto' => bz_hdr_decode($hd['subject'][0] ?? ''), 'message_id' => trim($hd['message-id'][0] ?? '', " <>\t"),
        'texto' => $plano !== '' ? $plano : $html, 'alterno' => $plano !== '' && $html !== '' ? $html : ''];
}

function sinpe_norm(string $t): string { return trim((string)preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $t)); }

/** Minusculas y sin tildes, para comparar la palabra clave. */
function sinpe_plano(string $t): string { return strtr(mb_strtolower(sinpe_norm($t)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']); }

function sinpe_email_de(string $from): string
{
    return preg_match('/<([^>]+)>/', $from, $m) ? strtolower(trim($m[1])) : strtolower(trim($from, " \t\"'"));
}

/* ------------------------------------------------------------------ deteccion ------------------------------------------------------------------ */

/** @return array{ok:bool, remitente:?bool, asunto:?bool, palabra:?bool, motivo:string} (null = no evaluado) */
function sinpe_filtros(array $c, string $from, ?string $asunto, ?string $texto): array
{
    $r = ['ok' => true, 'remitente' => null, 'asunto' => null, 'palabra' => null, 'motivo' => ''];
    if ($from !== '') {
        $lista = array_filter(preg_split('/[\s,;]+/', strtolower($c['filtro_remitentes'])));
        if ($lista) {
            $em = sinpe_email_de($from); $r['remitente'] = false;
            foreach ($lista as $x) {
                if ($x === $em || (str_starts_with($x, '@') && str_ends_with($em, $x)) || (!str_contains($x, '@') && str_ends_with($em, '@' . $x))) { $r['remitente'] = true; break; }
            }
            if (!$r['remitente']) { $r['ok'] = false; $r['motivo'] = "remitente $em no está en la lista permitida"; return $r; }
        } else $r['remitente'] = true;
    }
    if ($asunto !== null) {
        if ($c['filtro_asunto'] === '') $r['asunto'] = true;
        else { $r['asunto'] = @preg_match(sinpe_re($c['filtro_asunto']), sinpe_norm($asunto)) === 1; if (!$r['asunto']) { $r['ok'] = false; $r['motivo'] = 'el asunto no coincide con el patrón'; return $r; } }
    }
    if ($texto !== null) {
        $kw = sinpe_plano($c['palabra_clave']);
        $r['palabra'] = $kw !== '' && str_contains(sinpe_plano(($asunto ?? '') . ' ' . $texto), $kw);
        if (!$r['palabra']) { $r['ok'] = false; $r['motivo'] = "no contiene la palabra clave «{$c['palabra_clave']}»"; }
    }
    return $r;
}

/* ------------------------------------------------------------------ extraccion ------------------------------------------------------------------ */

function sinpe_monto(string $v, string $miles, string $dec): ?float
{
    $v = trim($v, " .,");
    if ($v === '' || !preg_match('/^[\d.,\' ]+$/', $v)) return null;
    if ($miles !== '') $v = str_replace($miles, '', $v);
    if ($dec !== '.') $v = str_replace($dec, '.', $v);
    return preg_match('/^\d+(\.\d+)?$/', $v) ? round((float)$v, 2) : null;
}

function sinpe_moneda(string $v): string
{
    $p = sinpe_plano($v);
    if (preg_match('/^(colon|colones|crc|₡)/u', $p)) return 'CRC';
    if (preg_match('/^(dolar|dolares|usd|\$)/u', $p)) return 'USD';
    return mb_strtoupper(mb_substr(trim($v), 0, 10));
}

function sinpe_fecha(string $v, string $formato): ?string
{
    $re = sinpe_formato_fecha_re($formato);
    if ($re === null || !preg_match($re, trim($v), $m)) return null;
    $y = (int)$m['y']; if ($y < 100) $y += 2000;
    return checkdate((int)$m['M'], (int)$m['d'], $y) ? sprintf('%04d-%02d-%02d', $y, (int)$m['M'], (int)$m['d']) : null;
}

function sinpe_hora(string $v): ?string
{
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([ap])?\.?\s*m?\.?$/i', trim($v), $m)) return null;
    $h = (int)$m[1]; $mi = (int)$m[2]; $s = (int)($m[3] ?? 0);
    if (!empty($m[4])) { $pm = strtolower($m[4]) === 'p'; if ($h < 1 || $h > 12) return null; $h = $h % 12 + ($pm ? 12 : 0); }
    return $h > 23 || $mi > 59 || $s > 59 ? null : sprintf('%02d:%02d:%02d', $h, $mi, $s);
}

/**
 * Aplica las reglas al texto. Devuelve campos normalizados, el valor crudo de cada regex y los campos faltantes.
 * @return array{campos:array, crudo:array, errores:array, faltantes:string[], estado:string}
 */
function sinpe_extraer(array $c, string $texto): array
{
    $t = sinpe_norm($texto); $crudo = []; $err = [];
    foreach (SINPE_CAMPOS as $campo => $_) {
        $crudo[$campo] = null; $rx = $c["regex_$campo"] ?? '';
        if ($rx === '') continue;
        $r = @preg_match(sinpe_re($rx), $t, $m);
        if ($r === false) { $err[$campo] = 'regex inválida (' . preg_last_error_msg() . ')'; continue; }
        if ($r === 1) $crudo[$campo] = trim((string)($m[1] ?? $m[0]));
    }
    $k = [];
    $k['referencia'] = $crudo['referencia'] !== null && $crudo['referencia'] !== '' ? mb_substr($crudo['referencia'], 0, 60) : null;
    $k['telefono'] = $crudo['telefono'] ? mb_substr($crudo['telefono'], 0, 30) : null;
    $k['monto'] = $crudo['monto'] !== null ? sinpe_monto($crudo['monto'], $c['separador_miles'], $c['separador_decimal']) : null;
    $k['moneda'] = $crudo['moneda'] ? sinpe_moneda($crudo['moneda']) : null;
    $k['concepto'] = $crudo['concepto'] ? mb_substr($crudo['concepto'], 0, 300) : null;
    $k['cliente'] = $crudo['cliente'] ? mb_substr(trim($crudo['cliente'], " :"), 0, 200) : null;
    $k['fecha'] = $crudo['fecha'] !== null ? sinpe_fecha($crudo['fecha'], $c['formato_fecha']) : null;
    $k['hora'] = $crudo['hora'] !== null ? sinpe_hora($crudo['hora']) : null;
    if ($crudo['monto'] !== null && $k['monto'] === null) $err['monto'] = 'se encontró «' . $crudo['monto'] . '» pero no es un monto válido con los separadores configurados';
    if ($crudo['fecha'] !== null && $k['fecha'] === null) $err['fecha'] = 'se encontró «' . $crudo['fecha'] . '» pero no coincide con el formato ' . $c['formato_fecha'];
    if ($crudo['hora'] !== null && $k['hora'] === null) $err['hora'] = 'se encontró «' . $crudo['hora'] . '» pero no es una hora válida';
    $k['fecha_aplicacion'] = $k['fecha'] ? $k['fecha'] . ' ' . ($k['hora'] ?? '00:00:00') : null;
    $falt = array_values(array_filter(array_keys(SINPE_CAMPOS), fn($f) => $k[$f] === null && ($c["regex_$f"] ?? '') !== ''));
    foreach (SINPE_OBLIGATORIOS as $f) if ($k[$f] === null && !in_array($f, $falt, true)) $falt[] = $f;
    $oblig = array_intersect($falt, SINPE_OBLIGATORIOS);
    return ['campos' => $k, 'crudo' => $crudo, 'errores' => $err, 'faltantes' => $falt, 'estado' => $oblig ? 'revisar' : 'ok'];
}

/** Extrae del texto principal y, si faltan obligatorios, reintenta con el alterno (HTML<->plano). */
function sinpe_extraer_mejor(array $c, string $texto, string $alterno = ''): array
{
    $x = sinpe_extraer($c, $texto);
    if ($x['estado'] !== 'ok' && $alterno !== '') {
        $y = sinpe_extraer($c, $alterno);
        if (count($y['faltantes']) < count($x['faltantes'])) { $y['texto_usado'] = $alterno; return $y; }
    }
    return $x;
}

/** "Probar regla": texto pegado (plano o HTML) -> filtros + extraccion campo por campo. $reglas puede traer valores sin guardar. */
function sinpe_probar(array $c, string $texto, string $remitente = '', string $asunto = ''): array
{
    $texto = mb_substr($texto, 0, 100000);
    $t = sinpe_es_html($texto) ? sinpe_html_a_texto($texto) : $texto;
    $f = sinpe_filtros($c, $remitente, $asunto !== '' ? $asunto : null, $t);
    $x = sinpe_extraer($c, $t);
    $campos = [];
    foreach (SINPE_CAMPOS as $campo => $et) {
        $campos[] = ['campo' => $campo, 'etiqueta' => $et, 'regex' => $c["regex_$campo"] ?? '', 'crudo' => $x['crudo'][$campo], 'valor' => $x['campos'][$campo],
            'ok' => $x['campos'][$campo] !== null, 'error' => $x['errores'][$campo] ?? null, 'obligatorio' => in_array($campo, SINPE_OBLIGATORIOS, true)];
    }
    return ['detectado' => $f['ok'], 'filtros' => $f, 'campos' => $campos, 'fecha_aplicacion' => $x['campos']['fecha_aplicacion'], 'faltantes' => $x['faltantes'],
        'estado' => $x['estado'], 'texto' => sinpe_norm($t)];
}

/* ------------------------------------------------------------------ persistencia ------------------------------------------------------------------ */

/**
 * Inserta una transferencia. Devuelve 'guardado' | 'duplicado'. $m: datos extraidos + origen (cuenta, carpeta, uidvalidity, uid, message_id, remitente, asunto, fecha_correo, texto, prueba).
 */
function sinpe_guardar(PDO $db, array $x, array $m): string
{
    $k = $x['campos'];
    if ($k['referencia'] !== null) {
        $q = $db->prepare('SELECT COUNT(*) FROM dbo.SINPE_TRANSFERENCIAS WHERE REFERENCIA = ?'); $q->execute([$k['referencia']]);
        if ((int)$q->fetchColumn() > 0) return 'duplicado';
    }
    if (isset($m['uid'])) {
        $q = $db->prepare('SELECT COUNT(*) FROM dbo.SINPE_TRANSFERENCIAS WHERE CUENTA = ? AND CARPETA = ? AND UIDVALIDITY = ? AND UID = ?'); $q->execute([$m['cuenta'], $m['carpeta'], $m['uidvalidity'], $m['uid']]);
        if ((int)$q->fetchColumn() > 0) return 'duplicado';
    }
    $ins = $db->prepare('INSERT INTO dbo.SINPE_TRANSFERENCIAS (REFERENCIA, TELEFONO, MONTO, MONEDA, CONCEPTO, CLIENTE, FECHA_APLICACION, FECHA_CORREO, REMITENTE, ASUNTO, CUENTA, CARPETA, UIDVALIDITY, UID, MESSAGE_ID, ESTADO, FALTANTES, TEXTO_ORIGINAL, ES_PRUEBA)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    try {
        $ins->execute([$k['referencia'], $k['telefono'], $k['monto'], $k['moneda'], $k['concepto'], $k['cliente'], $k['fecha_aplicacion'], $m['fecha_correo'] ?? null,
            mb_substr($m['remitente'] ?? '', 0, 400), mb_substr($m['asunto'] ?? '', 0, 500), $m['cuenta'] ?? null, $m['carpeta'] ?? null, $m['uidvalidity'] ?? null, $m['uid'] ?? null,
            mb_substr($m['message_id'] ?? '', 0, 400) ?: null, $x['estado'], $x['faltantes'] ? implode(',', $x['faltantes']) : null, mb_substr((string)($m['texto'] ?? ''), 0, 20000), !empty($m['prueba']) ? 1 : 0]);
    } catch (PDOException $e) {
        if (in_array((string)$e->getCode(), ['23000'], true) || str_contains($e->getMessage(), 'duplicate key')) return 'duplicado';   // carrera con otro proceso
        throw $e;
    }
    return 'guardado';
}
