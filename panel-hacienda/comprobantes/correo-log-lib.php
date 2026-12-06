<?php
declare(strict_types=1);
/**
 * Bitácora SMTP de un comprobante para el panel (lectura de dbo.FE_CORREO_LOG, migración 0007).
 * Si la tabla no existe devuelve tabla=false y el panel sigue funcionando.
 */
function ph_correo_log(PDO $db, string $tipo, string $num, string $emailEnviado = '', int $max = 30): array
{
    $base = ['tabla' => true, 'estado' => 'sin_correo', 'total' => 0, 'envios' => 0, 'ultimo' => null, 'intentos' => []];
    $mask = function (?string $s): string {
        $s = (string)$s;
        if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        return function_exists('ph_mask') ? ph_mask($s) : $s;
    };
    try {
        $st = $db->prepare("SELECT TOP $max ID, CONVERT(varchar(19), FECHA_HORA, 120) fecha, RTRIM(RESULTADO) resultado, DESTINATARIOS destinatarios, ASUNTO asunto,
                ENVIADOS enviados, FALLIDOS fallidos, ERROR_MSG error, SMTP_SERVIDOR servidor, SMTP_CODIGO codigo, SMTP_RESPUESTA respuesta, DURACION_MS ms, LOG log
            FROM dbo.FE_CORREO_LOG WHERE NUMERO_DOC = ? AND TIPO_DOC = ? ORDER BY FECHA_HORA DESC, ID DESC");
        $st->execute([$num, $tipo]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $c = $db->prepare("SELECT COUNT(*) t, SUM(CASE WHEN RTRIM(RESULTADO) = 'SOLICITUD' THEN 0 ELSE 1 END) e FROM dbo.FE_CORREO_LOG WHERE NUMERO_DOC = ? AND TIPO_DOC = ?");
        $c->execute([$num, $tipo]);
        $cc = $c->fetch(PDO::FETCH_ASSOC);
        $base['total'] = (int)$cc['t']; $base['envios'] = (int)$cc['e'];
    } catch (Throwable $e) {
        $base['tabla'] = false;
        $base['estado'] = $emailEnviado === 'SI' ? 'enviado' : ($emailEnviado === 'NO' ? 'pendiente' : 'sin_correo');
        return $base;
    }
    foreach ($rows as &$r) {
        foreach (['destinatarios', 'asunto', 'fallidos', 'error', 'servidor', 'codigo', 'respuesta', 'log'] as $k) $r[$k] = $r[$k] === null ? '' : $mask($r[$k]);
        $r['id'] = (int)$r['ID']; unset($r['ID']);
        $r['enviados'] = $r['enviados'] === null ? null : (int)$r['enviados'];
        $r['ms'] = $r['ms'] === null ? null : (int)$r['ms'];
    }
    unset($r);
    $base['intentos'] = $rows;
    // 'ultimo' = último intento SMTP real (las filas SOLICITUD son pedidos de reenvío desde el panel)
    $ult = null;
    foreach ($rows as $x) if ($x['resultado'] !== 'SOLICITUD') { $ult = $x; break; }
    $base['ultimo'] = $ult ? array_diff_key($ult, ['log' => 1]) : null;
    $r0 = $rows[0]['resultado'] ?? '';
    if ($emailEnviado === 'SI') $base['estado'] = 'enviado';
    elseif ($emailEnviado === 'NO') $base['estado'] = $r0 === 'SOLICITUD' ? 'en_cola' : ($r0 === 'ERROR' ? 'fallo' : 'pendiente');
    else $base['estado'] = $ult ? ($ult['resultado'] === 'OK' ? 'enviado' : 'fallo') : 'sin_correo';
    return $base;
}
