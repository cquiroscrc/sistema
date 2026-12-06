<?php
/**
 * Bitácora SMTP por comprobante (dbo.FE_CORREO_LOG, migración 0007).
 * Guarda, en cada envío del correo al cliente, la conversación completa con el servidor SMTP
 * (Swift_Plugins_Loggers_ArrayLogger), destinatarios, resultado y error.
 * REGLA: nada de aquí puede romper ni retrasar el envío; todo va en try/catch y solo registra con error_log().
 */

const CORREO_LOG_MAX_CHARS = 60000;
const CORREO_LOG_MAX_LINEA = 400;

/** Oculta credenciales (AUTH LOGIN/PLAIN/CRAM/XOAUTH2), recorta líneas largas y limita el tamaño total. */
function correo_log_sanear(string $log): string
{
    $out = [];
    $ocultar = false;
    foreach (preg_split('/\r?\n/', $log) as $l) {
        $l = rtrim($l);
        if ($l === '') {
            continue;
        }
        if (strncmp($l, '>>', 2) === 0) {
            if ($ocultar) {
                $l = '>> [credencial oculta]';
                $ocultar = false;
            } elseif (preg_match('/^>>\s*AUTH\s+(PLAIN|XOAUTH2|CRAM-MD5|LOGIN)\s+\S+/i', $l, $m)) {
                $l = '>> AUTH ' . strtoupper($m[1]) . ' [credencial oculta]';
            }
        } elseif (preg_match('/^<<\s*334\b/', $l)) {
            $ocultar = true;  // la siguiente línea del cliente es usuario/clave/respuesta del desafío
        } else {
            $ocultar = false;
        }
        if (strlen($l) > CORREO_LOG_MAX_LINEA) {
            $l = substr($l, 0, CORREO_LOG_MAX_LINEA) . ' …[recortado]';
        }
        $out[] = $l;
    }
    $txt = implode("\n", $out);
    if (strlen($txt) > CORREO_LOG_MAX_CHARS) {
        $txt = substr($txt, 0, CORREO_LOG_MAX_CHARS) . "\n…[bitácora recortada a " . CORREO_LOG_MAX_CHARS . ' caracteres]';
    }
    return $txt;
}

/** [codigo, texto] de la respuesta clave: la que sigue al fin de DATA (">> ."); si no hubo, la primera >=400; si no, la última. */
function correo_log_respuesta_clave(string $log): array
{
    $tras = false; $primerError = null; $ultima = null;
    foreach (preg_split('/\n/', $log) as $l) {
        if ($l === '>> .' || $l === '.') {   // fin de DATA (Swift lo escribe como ">>" + salto + ".")
            $tras = true;
            continue;
        }
        if (preg_match('/^<<\s*(\d{3})[ -]?(.*)$/', $l, $m)) {
            $r = [$m[1], trim($m[2])];
            if ($tras) {
                return $r;
            }
            if ($primerError === null && (int)$m[1] >= 400) {
                $primerError = $r;
            }
            $ultima = $r;
        }
    }
    return $primerError ?? $ultima ?? ['', ''];
}

/** Contexto del envío (se pasa por referencia y se completa durante el envío). */
function correo_log_ctx(string $tipo, string $numero, string $clave, string $destinatarios, string $host): array
{
    return ['tipo' => $tipo, 'numero' => $numero, 'clave' => $clave, 'dest' => $destinatarios, 'asunto' => '',
            'host' => $host, 'logger' => null, 't0' => microtime(true), 'hecho' => false];
}

/**
 * Registra el intento (una sola vez por contexto). $numSent: destinatarios aceptados (null si hubo excepción).
 * Nunca lanza.
 */
function correo_log_cerrar(array &$ctx, ?int $numSent, array $fallidos = [], ?Throwable $ex = null): void
{
    if (!empty($ctx['hecho'])) {
        return;
    }
    $ctx['hecho'] = true;
    try {
        global $dbConn;
        if (!$dbConn) {
            return;
        }
        $log = '';
        if (!empty($ctx['logger']) && method_exists($ctx['logger'], 'dump')) {
            $log = (string)$ctx['logger']->dump();
        }
        $log = correo_log_sanear($log);
        $err = '';
        if ($ex !== null) {
            $err = get_class($ex) . ': ' . trim(explode("\nLog data:", $ex->getMessage())[0]);  // Swift adjunta el log completo al mensaje
        } elseif (!$numSent) {
            $err = 'El servidor no aceptó ningún destinatario' . ($fallidos ? ': ' . implode(', ', $fallidos) : '');
        } elseif ($fallidos) {
            $err = 'Destinatarios rechazados: ' . implode(', ', $fallidos);
        }
        [$cod, $resp] = correo_log_respuesta_clave($log);
        $ok = ($ex === null && $numSent > 0);
        $cut = fn(string $s, int $n) => mb_substr($s, 0, $n);
        $st = $dbConn->prepare('INSERT INTO dbo.FE_CORREO_LOG
            (TIPO_DOC, NUMERO_DOC, SELLO_SAT, DESTINATARIOS, ASUNTO, RESULTADO, ENVIADOS, FALLIDOS, ERROR_MSG, SMTP_SERVIDOR, SMTP_CODIGO, SMTP_RESPUESTA, DURACION_MS, RUN_ID, LOG)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $cut((string)$ctx['tipo'], 4), $cut((string)$ctx['numero'], 50), $cut((string)$ctx['clave'], 60),
            $cut((string)$ctx['dest'], 500), $cut((string)$ctx['asunto'], 300), $ok ? 'OK' : 'ERROR',
            $numSent, $fallidos ? $cut(implode(', ', $fallidos), 500) : null, $err !== '' ? $cut($err, 1000) : null,
            $cut((string)$ctx['host'], 120), $cod !== '' ? $cod : null, $resp !== '' ? $cut($resp, 500) : null,
            (int)round((microtime(true) - (float)$ctx['t0']) * 1000),
            function_exists('bitacora_run_id') && bitacora_run_id() !== '' ? bitacora_run_id() : null,
            $log,
        ]);
    } catch (Throwable $e) {
        error_log('correo_log_cerrar: ' . $e->getMessage());
    }
}

/**
 * Evita reintentar cada minuto un correo que falla siempre: tras 5 intentos ERROR seguidos (desde el último OK o
 * desde la última SOLICITUD del panel) se reintenta como máximo cada 30 min. Un "Reenviar correo" del panel reinicia la cuenta.
 * Ante cualquier error devuelve false (no frena nada).
 */
function correo_log_en_espera(string $tipo, string $numero): bool
{
    try {
        global $dbConn;
        if (!$dbConn) {
            return false;
        }
        $st = $dbConn->prepare("SELECT COUNT(*) n, DATEDIFF(MINUTE, MAX(FECHA_HORA), SYSDATETIME()) min
            FROM dbo.FE_CORREO_LOG
            WHERE NUMERO_DOC = ? AND TIPO_DOC = ? AND RTRIM(RESULTADO) = 'ERROR'
              AND ID > ISNULL((SELECT MAX(ID) FROM dbo.FE_CORREO_LOG WHERE NUMERO_DOC = ? AND TIPO_DOC = ? AND RTRIM(RESULTADO) IN ('OK', 'SOLICITUD')), 0)");
        $st->execute([$numero, $tipo, $numero, $tipo]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r && (int)$r['n'] >= 5 && $r['min'] !== null && (int)$r['min'] < 30;
    } catch (Throwable $e) {
        return false;
    }
}
