<?php
declare(strict_types=1);
/*
 * Reenviar correo del comprobante al cliente (botón "Reenviar correo" del detalle).
 * Mismo patrón que POS/vistas/modulos/reenviar_factura.php y que el reintento a Hacienda: NO manda SMTP desde la web;
 * encola poniendo EMAIL_ENVIADO='NO' SOLO en ese comprobante y el siguiente lote del servicio (ProcesarCorreosPendientes,
 * cada minuto) lo envía. Cada solicitud queda en dbo.FE_CORREO_LOG (RESULTADO='SOLICITUD', quién/cuándo/IP), en dbo.BITACORA
 * y en acciones.log.
 *
 * Condiciones (las mismas que usa ProcesarCorreosPendientes + las de seguridad del panel):
 *  - Aceptado por Hacienda (ACEPTADO='S', ESTADO no rechazado), con clave de 50 dígitos, XML_PATH/PDF_PATH informados,
 *    XML firmado en disco (el servicio no lo reconstruye) y respuesta de Hacienda (disco o BD);
 *  - el receptor existe UNA sola vez en dbo.clientes (cedula = NIT_RECEPTOR; con duplicados el JOIN enviaría dos correos)
 *    y su correo (varios separados por ;) es válido;
 *  - el servicio de envío (timer) está activo.
 * Límites: 60 s por comprobante desde el último intento o solicitud en FE_CORREO_LOG; como máximo 10 correos pendientes
 * en total (EMAIL_ENVIADO='NO'); como máximo 5 solicitudes manuales por minuto en total. Idempotente: si ya está en cola
 * responde "ya en cola" sin encolar nada más.
 */

const PH_REENVIO_COOLDOWN_SEG = 60;
const PH_REENVIO_MAX_COLA = 10;
const PH_REENVIO_MAX_MINUTO = 5;

/**
 * $r: ESTADO, ACEPTADO, EMAIL_ENVIADO, NIT_RECEPTOR, SELLO_SAT, XML_PATH, PDF_PATH, FECHATIMBRADO, TIENE_RESP.
 * Devuelve [puede, motivo, espera_seg, codigo]. codigo: ok | reintento_inmediato | en_cola | espera | no_elegible | sin_tabla | servicio.
 */
function ph_correo_reenvio_regla(string $tipo, string $num, array $r): array
{
    $estado = strtolower(trim((string)($r['ESTADO'] ?? '')));
    $clave = trim((string)($r['SELLO_SAT'] ?? ''));
    if (trim((string)($r['ACEPTADO'] ?? '')) !== 'S' || str_starts_with($estado, 'rechaz'))
        return [false, 'Solo se reenvía el correo de comprobantes aceptados por Hacienda', 0, 'no_elegible'];
    if (!preg_match('/^\d{50}$/', $clave)) return [false, 'El comprobante no tiene clave válida', 0, 'no_elegible'];
    if (trim((string)($r['XML_PATH'] ?? '')) === '' || trim((string)($r['PDF_PATH'] ?? '')) === '')
        return [false, 'Faltan las rutas XML_PATH/PDF_PATH del comprobante: el servicio no enviaría el correo', 0, 'no_elegible'];
    if (ph_dedata_file($r['XML_PATH'], $r['FECHATIMBRADO'] ?? null, $clave . '.xml') === null)
        return [false, 'El XML firmado de este comprobante no está en este servidor (carpeta DEData del ' . (ph_ymd($r['FECHATIMBRADO'] ?? '') ?: 'día del comprobante') . ' sin sincronizar): el servicio de correo no puede adjuntarlo', 0, 'no_elegible'];
    if (empty($r['TIENE_RESP']) && ph_dedata_file($r['XML_PATH'], $r['FECHATIMBRADO'] ?? null, 'RSP_' . $clave . '.xml') === null)
        return [false, 'No hay respuesta de Hacienda (XML) para adjuntar', 0, 'no_elegible'];
    try {
        $st = ph_db()->prepare('SELECT RTRIM(correo) FROM dbo.clientes WHERE cedula = ?');
        $st->execute([(string)($r['NIT_RECEPTOR'] ?? '')]);
        $correos = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [false, 'No se pudo consultar el correo del cliente', 0, 'no_elegible'];
    }
    if (count($correos) === 0) return [false, 'El receptor no existe en la tabla de clientes: el servicio no envía el correo', 0, 'no_elegible'];
    if (count($correos) > 1) return [false, 'Hay varios clientes con la misma cédula: el servicio enviaría el correo repetido; corrija los clientes duplicados', 0, 'no_elegible'];
    $lista = array_filter(array_map('trim', explode(';', (string)$correos[0])), fn($x) => $x !== '');
    if (!$lista) return [false, 'El cliente no tiene correo registrado', 0, 'no_elegible'];
    foreach ($lista as $c) if (!filter_var($c, FILTER_VALIDATE_EMAIL)) return [false, "El correo del cliente no es válido: $c", 0, 'no_elegible'];
    if (!ph_servicio_activo()) return [false, 'El servicio de envío está detenido: inícielo para poder reenviar', 0, 'servicio'];
    try {
        $st = ph_db()->prepare('SELECT TOP 1 DATEDIFF(SECOND, FECHA_HORA, SYSDATETIME()) seg, RTRIM(RESULTADO) res FROM dbo.FE_CORREO_LOG WHERE NUMERO_DOC = ? AND TIPO_DOC = ? ORDER BY FECHA_HORA DESC, ID DESC');
        $st->execute([$num, $tipo]);
        $u = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return [false, 'Falta aplicar la migración 0007 (bitácora SMTP)', 0, 'sin_tabla'];
    }
    $pendiente = trim((string)($r['EMAIL_ENVIADO'] ?? '')) === 'NO';
    if ($pendiente && !($u && $u['res'] === 'ERROR'))
        return [false, 'Ya está en la cola de correo: el servicio lo envía en el próximo lote', 0, 'en_cola'];
    if ($u && (int)$u['seg'] < PH_REENVIO_COOLDOWN_SEG) {
        $e = PH_REENVIO_COOLDOWN_SEG - max(0, (int)$u['seg']);
        return [false, "Espere $e s: hay un intento o solicitud reciente de este comprobante", $e, 'espera'];
    }
    if ($pendiente) return [true, 'El último envío falló: se puede pedir un reintento inmediato', 0, 'reintento_inmediato'];
    return [true, 'Se puede reenviar el correo al cliente', 0, 'ok'];
}

/** POST tipo, numero [, validar=1]. Idempotente y con límites; nunca envía SMTP desde la web. */
function api_reenviar_correo(): array
{
    $tipo = (string)($_POST['tipo'] ?? ''); $num = trim((string)($_POST['numero'] ?? ''));
    if (!in_array($tipo, ['FE', 'NC', 'ND', 'TE', 'FEC', 'FEE'], true) || !preg_match('/^[A-Za-z0-9\-]{1,30}$/', $num)) return ['ok' => false, 'error' => 'Documento inválido'];
    $sel = "SELECT RTRIM(ESTADO) ESTADO, ACEPTADO, RTRIM(EMAIL_ENVIADO) EMAIL_ENVIADO, RTRIM(NIT_RECEPTOR) NIT_RECEPTOR, RTRIM(SELLO_SAT) SELLO_SAT, XML_PATH, PDF_PATH, RTRIM(FECHATIMBRADO) FECHATIMBRADO,
        CASE WHEN XML_RESPUESTA IS NULL OR XML_RESPUESTA = '' THEN 0 ELSE 1 END TIENE_RESP FROM dbo.DOC_ELECTRONICO_PROCESADO WHERE TIPO_DOC = ? AND NUMERO_DOC = ?";
    $st = ph_db()->prepare($sel);
    $st->execute([$tipo, $num]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['ok' => false, 'error' => "No existe $tipo $num en DOC_ELECTRONICO_PROCESADO"];
    [$puede, $motivo, $espera, $cod] = ph_correo_reenvio_regla($tipo, $num, $r);
    if (($_POST['validar'] ?? '') === '1') return ['ok' => true, 'validacion' => true, 'puede' => $puede, 'motivo' => $motivo, 'espera_seg' => $espera, 'codigo' => $cod];
    if (!$puede) {
        if ($cod === 'en_cola') return ['ok' => true, 'ya_en_cola' => true, 'mensaje' => "$tipo $num ya estaba en la cola de correo"];
        return ['ok' => false, 'error' => $motivo, 'espera_seg' => $espera, 'codigo' => $cod];
    }
    $db = ph_db();
    // Límites globales (protegen la cola de ProcesarCorreosPendientes)
    $pend = (int)$db->query("SELECT COUNT(*) FROM dbo.DOC_ELECTRONICO_PROCESADO WHERE EMAIL_ENVIADO = 'NO'")->fetchColumn();
    if ($pend >= PH_REENVIO_MAX_COLA) return ['ok' => false, 'codigo' => 'cola_llena', 'error' => "La cola de correo está llena ($pend pendientes, máximo " . PH_REENVIO_MAX_COLA . '): espere a que el servicio la procese'];
    $min = (int)$db->query("SELECT COUNT(*) FROM dbo.FE_CORREO_LOG WHERE RESULTADO = 'SOLICITUD' AND FECHA_HORA >= DATEADD(SECOND, -60, SYSDATETIME())")->fetchColumn();
    if ($min >= PH_REENVIO_MAX_MINUTO) return ['ok' => false, 'codigo' => 'limite', 'espera_seg' => 30, 'error' => 'Demasiadas solicitudes de reenvío en el último minuto (máximo ' . PH_REENVIO_MAX_MINUTO . '): intente en unos segundos'];
    $propia = !$db->inTransaction();   // (las pruebas la envuelven en su propia transacción y la deshacen)
    if ($propia) $db->beginTransaction();
    try {
        if ($cod === 'ok') {
            // Condicionado al estado actual: dos clics a la vez solo encolan una vez. Solo este comprobante.
            $u = $db->prepare("UPDATE dbo.DOC_ELECTRONICO_PROCESADO SET EMAIL_ENVIADO = 'NO'
                WHERE TIPO_DOC = ? AND NUMERO_DOC = ? AND ACEPTADO = 'S' AND (EMAIL_ENVIADO IS NULL OR RTRIM(EMAIL_ENVIADO) IN ('', 'SI'))");
            $u->execute([$tipo, $num]);
            if ($u->rowCount() !== 1) { if ($propia) $db->rollBack(); return ['ok' => true, 'ya_en_cola' => true, 'mensaje' => "$tipo $num ya estaba en la cola de correo"]; }
        }
        $dest = $db->prepare('SELECT RTRIM(correo) FROM dbo.clientes WHERE cedula = ?');
        $dest->execute([$r['NIT_RECEPTOR']]);
        $quien = ph_user() ?: '-';
        $db->prepare("INSERT INTO dbo.FE_CORREO_LOG (TIPO_DOC, NUMERO_DOC, SELLO_SAT, DESTINATARIOS, RESULTADO, LOG)
            VALUES (?, ?, ?, ?, 'SOLICITUD', ?)")
            ->execute([$tipo, $num, $r['SELLO_SAT'], mb_substr((string)$dest->fetchColumn(), 0, 500),
                'Reenvío de correo solicitado en el panel por ' . $quien . ' (IP ' . ph_ip() . ') el ' . date('Y-m-d H:i:s') . ($cod === 'reintento_inmediato' ? ' (reintento inmediato: ya estaba pendiente tras un error)' : ' (EMAIL_ENVIADO SI -> NO)')]);
        if ($propia) $db->commit();
    } catch (Throwable $e) {
        if ($propia && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    ph_accion("reenvío de correo solicitado $tipo $num: " . ($cod === 'ok' ? 'EMAIL_ENVIADO -> NO' : 'reintento inmediato'), 'Info', $num, $tipo);
    return ['ok' => true, 'mensaje' => "$tipo $num en cola de correo; lo envía el próximo lote del servicio (menos de 1 minuto)"];
}
