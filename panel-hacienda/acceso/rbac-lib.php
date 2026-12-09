<?php
declare(strict_types=1);
/*
 * RBAC del panel-hacienda. TODO el mapeo esta en este archivo (un solo lugar):
 *   1) PH_ROL_POR_PERFIL : perfil del POS (dbo.acc_usuarios.acceso, normalizado) -> rol del panel. Perfil que no este aqui = SIN acceso.
 *   2) PH_ROLES          : permisos de cada rol ('*' = todo).
 *   3) PH_PERMISO_ACCION : permiso que exige cada accion de api.php. Toda accion NO listada exige PH_PERMISO_DEFECTO (= solo admin) -> denegado por defecto.
 * Usuarios y claves siguen viniendo de dbo.acc_usuarios (solo lectura). El rol se recalcula en CADA peticion a partir del perfil vigente en la BD.
 * Para cambiar quien ve que: editar solo las constantes de abajo (p. ej. dar 'bancos.config' al cajero) y recargar; el frontend lee los permisos del servidor.
 */

const PH_ROL_POR_PERFIL = [
    'total'   => 'admin',    // POS: "Administrador"
    'parcial' => 'admin',    // PROVISIONAL: el POS lo etiqueta "Especial" pero en su menu ve casi todo (todo menos Planilla); pendiente de confirmar con Carlos
    'caja'    => 'cajero',   // POS: "Caja" (en el POS tiene el menu Bancos)
];

const PH_ROLES = [
    'admin'  => ['etiqueta' => 'Administrador', 'permisos' => ['*']],
    'cajero' => ['etiqueta' => 'Cajero',        'permisos' => ['sesion', 'bancos.ver']],   // agregar 'bancos.config' para que tambien vea Configuracion de Bancos
];

const PH_PERMISO_DEFECTO = 'panel.todo';   // lo tiene solo quien tenga '*'
const PH_PERMISO_ACCION = [
    'ping'                 => 'sesion',        // keepalive: cualquier rol con acceso
    'sinpe_transferencias' => 'bancos.ver',    // Bancos > Transferencias (listado)
    'sinpe_transferencia'  => 'bancos.ver',    // Bancos > Transferencias (detalle)
    'sinpe_cierres'        => 'bancos.ver',    // Bancos > Cierres por dia
    'sinpe_estado'         => 'bancos.config', // estado del lector IMAP (muestra buzon, log, timer)
    'sinpe_config'         => 'bancos.config', // Bancos > Configuracion
    'sinpe_config_guardar'   => 'bancos.config',
    'sinpe_config_restaurar' => 'bancos.config',
    'sinpe_config_probar'    => 'bancos.config',
];

/** Rol del panel para un perfil del POS, o null si ese perfil no tiene acceso. */
function ph_rol_de_perfil(?string $acceso): ?string
{
    $p = ph_perfil_normalizado($acceso);
    if ($p === '') return null;
    foreach (PH_ROL_POR_PERFIL as $perfil => $rol) if ($p === ph_perfil_normalizado($perfil)) return $rol;
    return null;
}

function ph_rol(): ?string { return ph_rol_de_perfil((string)($_SESSION['perfil'] ?? '')); }

/** @return string[] */
function ph_permisos(): array { $r = ph_rol(); return $r !== null ? (PH_ROLES[$r]['permisos'] ?? []) : []; }

function ph_puede(string $permiso): bool { $p = ph_permisos(); return in_array('*', $p, true) || in_array($permiso, $p, true); }

function ph_permiso_de_accion(string $accion): string { return PH_PERMISO_ACCION[$accion] ?? PH_PERMISO_DEFECTO; }

/** Datos del rol para el frontend (sin nada sensible). */
function ph_rbac_info(): array
{
    $r = ph_rol();
    return ['rol' => $r, 'rol_etiqueta' => $r !== null ? (PH_ROLES[$r]['etiqueta'] ?? $r) : null, 'perfil' => (string)($_SESSION['perfil'] ?? ''), 'permisos' => ph_permisos()];
}

/** 403 + registro (acciones.log y BITACORA) si el rol no tiene el permiso que exige la accion. Requiere sesion ya validada. */
function ph_require_permiso(string $accion): void
{
    $perm = ph_permiso_de_accion($accion);
    if (ph_puede($perm)) return;
    ph_accion("acceso DENEGADO: accion=$accion permiso=$perm rol=" . (ph_rol() ?? '-') . ' perfil=' . ((string)($_SESSION['perfil'] ?? '') ?: '-'), 'Warning');
    ph_json(['ok' => false, 'codigo' => 'permiso', 'error' => 'Su rol no tiene permiso para esta acción.', 'csrf' => $_SESSION['csrf'] ?? ''], 403);
}
