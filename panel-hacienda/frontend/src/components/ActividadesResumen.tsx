import { useEffect, useState } from 'react';
import { api } from '../lib/api';
import { cn } from '../lib/utils';

type Motivo = { motivo: string; etiqueta: string; politica: string; cantidad: number; excluido: boolean; listos: number; proximo: string | null };
type Ultima = { estado: string; inicio: string; fin: string | null; duracion_s: number; seleccionados: number; procesados: number; resultados: Record<string, number>; actualizados: number; api_llamadas: number; reintentos_http: number; error?: string };
type Resumen = {
  ok: boolean; migracion?: boolean; error?: string;
  total: number; con_actividad: number; excluidos: number; validos: number; pendientes_validos: number;
  porcentaje_real: number; porcentaje_bruto: number; sin_actividad: number;
  reintento: { listos_ahora: number; programados: number; proximo: string | null };
  motivos: Motivo[]; ultima: Ultima | null;
};

const n = (v: number) => v.toLocaleString('es-CR');
const pct = (v: number) => v.toLocaleString('es-CR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
const ESTADO: Record<string, string> = {
  en_curso: 'en curso', completa: 'completa', parcial_tiempo: 'cortada por tiempo (sigue en la próxima)', abortada_api: 'cortada: Hacienda no respondía bien',
  interrumpida: 'interrumpida', error: 'con error',
};
const dur = (s: number) => (s >= 60 ? `${Math.floor(s / 60)} min ${s % 60} s` : `${s} s`);

/** Cobertura real de actividades comerciales (solo admin: la acción no está en el RBAC). */
export default function ActividadesResumen({ corriendo }: { corriendo: boolean }) {
  const [r, setR] = useState<Resumen | null>(null);
  const [error, setError] = useState('');
  useEffect(() => {
    let vivo = true;
    const leer = () => api('actividades_resumen').then(j => {
      if (!vivo) return;
      if (j.ok) { setR(j); setError(''); } else setError(j.error || 'No se pudo leer el resumen');
    }).catch(() => { if (vivo) setError('No se pudo leer el resumen'); });
    leer();
    const id = window.setInterval(leer, corriendo ? 5000 : 30000);
    return () => { vivo = false; window.clearInterval(id); };
  }, [corriendo]);
  if (error) return <div className="rounded-lg border p-3 text-sm text-danger">{error}</div>;
  if (!r) return <div className="rounded-lg border p-3 text-sm text-muted-foreground">Cargando cobertura…</div>;
  if (r.migracion === false) return <div className="rounded-lg border p-3 text-sm text-danger">{r.error}</div>;
  const u = r.ultima;
  const kpi = (k: string, v: React.ReactNode, ayuda?: string) => <div className="min-w-0" title={ayuda}><div className="text-xs text-muted-foreground">{k}</div><div className="mt-0.5 text-sm font-semibold">{v}</div></div>;
  return <div className="space-y-3 rounded-lg border p-3">
    <div className="flex flex-wrap items-end gap-x-6 gap-y-2">
      <div>
        <div className="text-xs text-muted-foreground">Cobertura real</div>
        <div className="text-3xl font-bold leading-none text-primary">{pct(r.porcentaje_real)} %</div>
      </div>
      <div className="min-w-[12rem] flex-1">
        <div className="h-2.5 overflow-hidden rounded-full bg-muted" role="progressbar" aria-valuenow={r.porcentaje_real} aria-valuemin={0} aria-valuemax={100} aria-label="Cobertura real de actividades comerciales">
          <div className="h-full rounded-full bg-primary" style={{ width: `${Math.min(100, r.porcentaje_real)}%` }} />
        </div>
        <div className="mt-1 text-xs text-muted-foreground">{n(r.con_actividad)} con actividad de {n(r.validos)} clientes válidos. Se excluyen {n(r.excluidos)} que Hacienda no puede resolver (desinscritos, no inscritos, no encontrados, DIMEX/NITE, identificación inválida y genéricos). Sobre todos los clientes ({n(r.total)}): {pct(r.porcentaje_bruto)} %.</div>
      </div>
    </div>
    <div className="grid gap-x-6 gap-y-3 sm:grid-cols-3 xl:grid-cols-6">
      {kpi('Con actividad', n(r.con_actividad))}
      {kpi('Clientes válidos', n(r.validos), 'Total menos los excluidos')}
      {kpi('Excluidos del %', n(r.excluidos), 'Nunca tendrán actividad mientras no cambie su situación en Hacienda')}
      {kpi('Pendientes válidos', n(r.pendientes_validos), 'Sin actividad y no excluidos')}
      {kpi('Por consultar ya', n(r.reintento.listos_ahora), 'Se consultan en la próxima corrida (nunca intentados o reintento vencido)')}
      {kpi('Reintentos programados', <>{n(r.reintento.programados)}{r.reintento.proximo ? <span className="ml-1 text-xs font-normal text-muted-foreground">desde {r.reintento.proximo}</span> : null}</>, 'Esperan su fecha de reintento')}
    </div>
    <details className="text-sm">
      <summary className="cursor-pointer select-none text-xs font-medium text-muted-foreground hover:text-foreground">Desglose de los {n(r.sin_actividad)} clientes sin actividad, por motivo</summary>
      <div className="mt-2 overflow-x-auto">
        <table className="w-full text-left text-xs">
          <thead className="text-muted-foreground"><tr><th className="py-1 pr-3 font-medium">Motivo</th><th className="py-1 pr-3 text-right font-medium">Clientes</th><th className="py-1 pr-3 font-medium">En el %</th><th className="py-1 pr-3 text-right font-medium">Por consultar ya</th><th className="py-1 pr-3 font-medium">Próximo intento</th><th className="py-1 font-medium">Política</th></tr></thead>
          <tbody>{r.motivos.map(m => <tr key={m.motivo} className="border-t">
            <td className="py-1 pr-3">{m.etiqueta}</td>
            <td className="py-1 pr-3 text-right tabular-nums">{n(m.cantidad)}</td>
            <td className="py-1 pr-3"><span className={cn('rounded-full px-2 py-0.5', m.excluido ? 'bg-muted text-muted-foreground' : 'bg-info/10 text-info')}>{m.excluido ? 'excluido' : 'cuenta'}</span></td>
            <td className="py-1 pr-3 text-right tabular-nums">{n(m.listos)}</td>
            <td className="py-1 pr-3 whitespace-nowrap">{m.proximo || '—'}</td>
            <td className="py-1 text-muted-foreground">{m.politica}</td>
          </tr>)}</tbody>
        </table>
      </div>
    </details>
    {u && <div className="text-xs text-muted-foreground">
      Última corrida: <b className="text-foreground">{ESTADO[u.estado] ?? u.estado}</b> · inicio {u.inicio}{u.fin ? ` · duró ${dur(u.duracion_s)}` : ` · ${dur(u.duracion_s)} hasta ahora`} · {n(u.procesados)} de {n(u.seleccionados)} procesados · {n(u.actualizados)} actualizados · {n(u.api_llamadas)} consultas a Hacienda ({n(u.reintentos_http)} reintentos)
      {Object.keys(u.resultados || {}).length > 0 && <> · {Object.entries(u.resultados).map(([k, v]) => `${k}: ${v}`).join(', ')}</>}
      {u.error && <span className="text-danger"> · {u.error}</span>}
    </div>}
  </div>;
}
