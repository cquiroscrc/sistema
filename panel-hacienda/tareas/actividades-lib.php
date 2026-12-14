<?php
declare(strict_types=1);
/**
 * Resumen de la tarea "Actividades comerciales" para el panel (solo admin: la accion no esta en el RBAC => admin).
 * % real = clientes con actividad / clientes validos, donde "validos" = todos menos los que Hacienda no puede resolver
 * (motivos PH_ACT_EXCLUIDOS). Politica de reintentos: ver Utils/ActividadComercialLib.php.
 */

const PH_ACT_EXCLUIDOS = ['desinscrito', 'no_inscrito', 'no_encontrado_404', 'dimex_nite', 'identificacion_invalida', 'generico'];
const PH_ACT_ESTADO_FILE = '/var/lib/lospaticas/panel/actividades-ultima-corrida.json';

function ph_act_motivos(): array
{
    return [
        '_nunca'                  => ['Nunca consultados', 'Se consultan en la próxima corrida'],
        '_sin_clasificar'         => ['Intento anterior sin clasificar', 'Se consultan en la próxima corrida'],
        'error_temporal'          => ['Error temporal (timeout, 403, 429, 5xx)', 'Reintento con espera creciente: 30 min, 1 h, 2 h… tope 24 h'],
        'sin_actividad_P'         => ['Inscrito sin actividad principal', 'Reintento a los 7 días'],
        'otro'                    => ['Otro', 'Reintento a los 7 días'],
        'desinscrito'             => ['Desinscrito en Hacienda', 'Reintento a los 30 días'],
        'no_inscrito'             => ['No inscrito en Hacienda', 'Reintento a los 30 días'],
        'no_encontrado_404'       => ['No encontrado en Hacienda (404)', 'Reintento a los 30 días (si se corrige la cédula se consulta de inmediato)'],
        'dimex_nite'              => ['DIMEX / NITE sin actividad', 'Reintento a los 30 días'],
        'identificacion_invalida' => ['Identificación inválida (no se consulta)', 'Reintento a los 30 días (si se corrige la cédula se consulta de inmediato)'],
        'generico'                => ['Cliente genérico / contado', 'Reintento a los 30 días'],
        'resuelto'                => ['Marcado resuelto sin actividad en CLIENTES', 'Se consulta en la próxima corrida'],
    ];
}

function api_actividades_resumen(): array
{
    $db = ph_db();
    $col = (int)$db->query("SELECT CASE WHEN COL_LENGTH('dbo.ClientesNoEncontrados','Motivo') IS NULL THEN 0 ELSE 1 END")->fetchColumn();
    if ($col !== 1) return ['ok' => true, 'migracion' => false, 'error' => 'Falta aplicar la migración 0009 (clasificación de fallos).'];
    $ahora = (new DateTimeImmutable('now', new DateTimeZone('America/Costa_Rica')))->format('Y-m-d H:i:s');

    $t = $db->query("SELECT COUNT(*) AS total, SUM(CASE WHEN LEN(ISNULL(actividad_comercial,''))>0 AND actividad_comercial<>'000000' THEN 1 ELSE 0 END) AS con FROM dbo.CLIENTES")->fetch(PDO::FETCH_ASSOC);
    $total = (int)$t['total']; $con = (int)$t['con'];

    $st = $db->prepare("SELECT motivo, COUNT(*) AS cantidad,
            SUM(CASE WHEN listo = 1 THEN 1 ELSE 0 END) AS listos,
            CONVERT(varchar(19), MIN(CASE WHEN prox > ? THEN prox END), 120) AS proximo
        FROM (
            SELECT CASE WHEN n.Identificacion IS NULL THEN '_nunca' WHEN n.Motivo IS NULL THEN '_sin_clasificar' ELSE n.Motivo END AS motivo,
                   CASE WHEN n.Identificacion IS NULL OR n.ProximoIntento IS NULL OR n.ProximoIntento <= ? THEN 1 ELSE 0 END AS listo,
                   n.ProximoIntento AS prox
            FROM dbo.CLIENTES c LEFT JOIN dbo.ClientesNoEncontrados n ON n.Identificacion = c.cedula
            WHERE LEN(ISNULL(c.actividad_comercial,'')) = 0 OR c.actividad_comercial = '000000'
        ) x GROUP BY motivo");
    $st->execute([$ahora, $ahora]);
    $et = ph_act_motivos();
    $motivos = []; $excl = 0; $listos = 0; $prog = 0; $prox = null; $pend = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = (string)$r['motivo']; $n = (int)$r['cantidad']; $l = (int)$r['listos'];
        $esExcl = in_array($m, PH_ACT_EXCLUIDOS, true);
        if ($esExcl) $excl += $n;
        $pend += $n; $listos += $l; $prog += $n - $l;
        if ($r['proximo'] !== null && ($prox === null || $r['proximo'] < $prox)) $prox = (string)$r['proximo'];
        $motivos[] = [
            'motivo' => $m, 'etiqueta' => $et[$m][0] ?? $m, 'politica' => $et[$m][1] ?? '',
            'cantidad' => $n, 'excluido' => $esExcl, 'listos' => $l, 'proximo' => $r['proximo'],
        ];
    }
    usort($motivos, fn($a, $b) => $b['cantidad'] <=> $a['cantidad']);
    $validos = max(1, $total - $excl);
    $ultima = null;
    if (is_readable(PH_ACT_ESTADO_FILE)) {
        $j = json_decode((string)@file_get_contents(PH_ACT_ESTADO_FILE), true);
        if (is_array($j)) $ultima = $j;
    }
    return [
        'ok' => true, 'migracion' => true, 'ahora' => $ahora,
        'total' => $total, 'con_actividad' => $con, 'excluidos' => $excl, 'validos' => $total - $excl,
        'pendientes_validos' => max(0, $total - $excl - $con),
        'porcentaje_real' => round($con * 100 / $validos, 1),
        'porcentaje_bruto' => $total > 0 ? round($con * 100 / $total, 1) : 0.0,
        'sin_actividad' => $pend,
        'reintento' => ['listos_ahora' => $listos, 'programados' => $prog, 'proximo' => $prox],
        'motivos' => $motivos,
        'excluidos_motivos' => PH_ACT_EXCLUIDOS,
        'ultima' => $ultima,
    ];
}
