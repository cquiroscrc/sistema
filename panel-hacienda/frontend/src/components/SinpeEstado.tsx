import { useCallback, useEffect, useState } from 'react';
import { AlertTriangle, Landmark, RefreshCw } from 'lucide-react';
import { api } from '../lib/api';
import { cn, fmtNum } from '../lib/utils';
import { Button, EstadoBadge } from './ui';

/** Barra compacta (una línea) con el estado del lector IMAP de SINPE MOVIL. Los detalles van en el tooltip. Solo la ve quien tiene 'bancos.config' (admin). */
export default function SinpeEstado({ onCambio }: { onCambio?: () => void }) {
  const [e, setE] = useState<any>(null);
  const cargar = useCallback(() => api('sinpe_estado').then(j => { if (j.ok) setE(j); }).catch(() => {}), []);
  useEffect(() => { cargar(); const t = setInterval(() => !document.hidden && cargar(), 20000); return () => clearInterval(t); }, [cargar]);
  const s = e?.estado ?? {};
  const b = e?.buzon ?? {};
  const timerActivo = e?.timer?.ActiveState === 'active';
  const estadoBadge = e?.en_curso ? 'en curso' : s.estado === 'ok' ? 'correcto' : s.estado || 'nunca';
  const detalle = [
    `Buzón: ${b.usuario || 'sin configurar'} · IMAP ${b.host || '—'}:${b.port || '—'} · carpeta ${b.carpeta || 'INBOX'} · solo lectura`,
    `Timer: ${timerActivo ? 'activo' : 'inactivo'}`,
    `Última corrida: ${s.inicio || '—'}${s.fin ? ` · fin ${s.fin}` : ''}${s.segundos != null ? ` · ${s.segundos} s` : ''}`,
    s.ultima ? `Último resultado: ${fmtNum(s.ultima.revisados)} revisados · ${fmtNum(s.ultima.guardados)} nuevas · ${fmtNum(s.ultima.duplicados)} duplicadas · ${fmtNum(s.ultima.ignorados)} ignorados` : '',
    `Mensaje: ${s.mensaje || 'Sin ejecuciones todavía'}`,
    e && e.tablas === false ? 'Faltan las tablas SINPE_* (migración 0008).' : '',
  ].filter(Boolean).join('\n');
  return <div title={detalle} className="flex min-w-0 max-w-full flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border bg-card px-3 py-1.5 text-xs text-muted-foreground">
    <span className="flex items-center gap-1.5 font-medium text-foreground"><Landmark className="h-3.5 w-3.5 text-primary" />Lector</span>
    <EstadoBadge estado={estadoBadge} />
    <span className="whitespace-nowrap">Última corrida: <b className="font-medium text-foreground">{s.inicio ? String(s.inicio).slice(5, 16) : '—'}</b></span>
    {s.ultima && <span className="whitespace-nowrap">Nuevas: <b className="font-medium text-foreground">{fmtNum(s.ultima.guardados)}</b></span>}
    {e && e.tablas === false && <span className="flex items-center gap-1 text-warning"><AlertTriangle className="h-3.5 w-3.5" />Sin tablas</span>}
    {s.estado === 'error' && <span className={cn('max-w-[16rem] truncate text-danger')} title={s.mensaje}>{s.mensaje}</span>}
    <Button size="sm" variant="ghost" className="h-7 px-2" onClick={() => { cargar(); onCambio?.(); }} title="Actualizar estado"><RefreshCw className="h-3.5 w-3.5" />Actualizar</Button>
  </div>;
}
