import { useCallback, useEffect, useRef, useState } from 'react';
import { ChevronDown, ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight, Landmark, RefreshCw, Search, X, AlertTriangle, Copy, Download } from 'lucide-react';
import { api, apiUrl } from '../lib/api';
import { cn, fmtMoneda, fmtNum } from '../lib/utils';
import { Button, Card, CardBody, Drawer, Empty, Input, Label, Pill, Select, Spinner, Switch, Tabs, useToast } from '../components/ui';
import SinpeEstado from '../components/SinpeEstado';

type Fila = { id: number; referencia: string | null; telefono: string | null; monto: number | null; moneda: string | null; concepto: string; cliente: string; aplicada: string | null;
  correo: string | null; remitente: string; estado: string; faltantes: string | null; prueba: boolean };
type Pestana = 'transferencias' | 'cierres' | 'bitacora';
const vacio = { q: '', desde: '', hasta: '', monto_min: '', monto_max: '', revisar: '' };
const NOMBRE_CAMPO: Record<string, string> = { referencia: 'referencia', telefono: 'teléfono', monto: 'monto', moneda: 'moneda', concepto: 'concepto', fecha: 'fecha', hora: 'hora', cliente: 'cliente' };
const COLUMNAS = ['Aplicación', 'Referencia', 'Teléfono', 'Monto', 'Moneda', 'Concepto', 'Cliente', 'Correo recibido', 'Remitente'];

/** Fecha ISO (aaaa-mm-dd) -> dd/mm/aaaa y día de la semana corto. */
const fechaCorta = (f: string | null) => f ? `${f.slice(8, 10)}/${f.slice(5, 7)}/${f.slice(0, 4)}` : 'Sin fecha';
const diaSemana = (f: string | null) => f ? new Date(`${f}T12:00:00`).toLocaleDateString('es-CR', { weekday: 'long' }) : '';

function Paginador({ page, pags, total, size, ir, setSize }: { page: number; pags: number; total?: number; size: number; ir: (p: number) => void; setSize: (s: number) => void }) {
  const desde = total ? (page - 1) * size + 1 : 0, hasta = total ? Math.min(page * size, total) : 0;
  return <div className="sticky bottom-0 z-10 flex flex-wrap items-center gap-x-4 gap-y-2 border-t bg-card px-4 py-2.5 text-xs text-muted-foreground" role="navigation" aria-label="Paginación">
    <span className="whitespace-nowrap">{total != null ? (total ? `Mostrando ${fmtNum(desde)}–${fmtNum(hasta)} de ${fmtNum(total)} transferencias` : '0 transferencias') : ''}</span>
    <label className="flex items-center gap-2 whitespace-nowrap">Filas por página
      <Select className="h-8 w-auto py-0 text-xs" value={size} onChange={e => setSize(Number(e.target.value))}>{[25, 50, 100].map(n => <option key={n} value={n}>{n}</option>)}</Select></label>
    <div className="ml-auto flex items-center gap-1">
      <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => ir(1)} title="Primera página" aria-label="Primera página"><ChevronsLeft className="h-3.5 w-3.5" /></Button>
      <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => ir(page - 1)} title="Página anterior" aria-label="Página anterior"><ChevronLeft className="h-3.5 w-3.5" /><span className="hidden sm:inline">Anterior</span></Button>
      <span className="whitespace-nowrap px-2 font-medium tabular-nums text-foreground">Página {fmtNum(page)} de {fmtNum(pags)}</span>
      <Button size="sm" variant="outline" disabled={page >= pags} onClick={() => ir(page + 1)} title="Página siguiente" aria-label="Página siguiente"><span className="hidden sm:inline">Siguiente</span><ChevronRight className="h-3.5 w-3.5" /></Button>
      <Button size="sm" variant="outline" disabled={page >= pags} onClick={() => ir(pags)} title="Última página" aria-label="Última página"><ChevronsRight className="h-3.5 w-3.5" /></Button>
    </div>
  </div>;
}

function TablaFilas({ data, setSel, vacio: msg }: { data: any; setSel: (id: number) => void; vacio: string }) {
  return <div className="w-full overflow-x-auto scrollbar-thin"><table className="w-full min-w-[64rem] text-sm">
    <thead className="bg-muted/50 text-left text-xs uppercase tracking-wide text-muted-foreground"><tr>
      {COLUMNAS.map((h, i) => <th key={h} className={cn('whitespace-nowrap px-4 py-3 font-medium', i === 3 && 'text-right')}>{h}</th>)}</tr></thead>
    <tbody className="divide-y">{!data ? <tr><td colSpan={9} className="p-10 text-center"><Spinner /></td></tr> : !data.ok ? <tr><td colSpan={9}><Empty>{data.error || 'No disponible'}</Empty></td></tr> : !data.rows.length ? <tr><td colSpan={9}><Empty>{msg}</Empty></td></tr> :
      (data.rows as Fila[]).map(r => <tr key={r.id} className="cursor-pointer hover:bg-muted/40" onClick={() => setSel(r.id)}>
        <td className="whitespace-nowrap px-4 py-3 tabular-nums">{r.aplicada?.slice(0, 16) || '—'}{r.estado === 'revisar' && <Pill className="ml-2 bg-warning/15 text-warning">revisar</Pill>}{r.prueba && <Pill className="ml-2 bg-primary/10 text-primary">prueba</Pill>}</td>
        <td className="whitespace-nowrap px-4 py-3 font-mono text-xs">{r.referencia || '—'}</td>
        <td className="whitespace-nowrap px-4 py-3 font-mono text-xs">{r.telefono || '—'}</td>
        <td className="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums">{fmtMoneda(r.monto, r.moneda)}</td>
        <td className="px-4 py-3 text-xs text-muted-foreground">{r.moneda || '—'}</td>
        <td className="px-4 py-3"><div className="max-w-[16rem] truncate" title={r.concepto}>{r.concepto || '—'}</div></td>
        <td className="px-4 py-3"><div className="max-w-[14rem] truncate" title={r.cliente}>{r.cliente || '—'}</div></td>
        <td className="whitespace-nowrap px-4 py-3 tabular-nums text-muted-foreground">{r.correo?.slice(0, 16) || '—'}</td>
        <td className="px-4 py-3"><div className="max-w-[14rem] truncate text-xs text-muted-foreground" title={r.remitente}>{r.remitente || '—'}</div></td></tr>)}</tbody>
  </table></div>;
}

function Detalle({ id, onClose }: { id: number | null; onClose: () => void }) {
  const toast = useToast();
  const ultimo = useRef(id); if (id) ultimo.current = id;
  const [d, setD] = useState<any>(null);
  useEffect(() => { if (!id) return; setD(null); api('sinpe_transferencia', { id }).then(j => { if (j.ok) setD(j.transferencia); else { toast('error', j.error); onClose(); } }); }, [id]); // eslint-disable-line
  const C = ({ k, v, mono }: { k: string; v: React.ReactNode; mono?: boolean }) => <div><div className="text-xs text-muted-foreground">{k}</div><div className={cn('mt-0.5 break-all text-sm', mono && 'font-mono text-xs')}>{v || '—'}</div></div>;
  return <Drawer open={!!id} onClose={onClose}
    title={<div className="flex min-w-0 items-center gap-3"><Landmark className="h-5 w-5 text-primary" /><div className="min-w-0">
      <div className="truncate font-semibold">{d ? fmtMoneda(d.monto, d.moneda) : 'Transferencia SINPE MOVIL'}</div>
      {d && <div className="truncate font-mono text-xs text-muted-foreground">{d.referencia || 'sin referencia'}</div>}</div>
      {d?.estado === 'revisar' && <Pill className="bg-warning/15 text-warning">Revisar</Pill>}{d?.prueba && <Pill className="bg-primary/10 text-primary">PRUEBA</Pill>}</div>}
    footer={d?.referencia && <Button size="sm" variant="outline" onClick={() => navigator.clipboard?.writeText(d.referencia).then(() => toast('ok', 'Referencia copiada'))}><Copy className="h-3.5 w-3.5" />Copiar referencia</Button>}>
    {!d ? <div className="flex justify-center py-20"><Spinner /></div> : <div className="space-y-5">
      {d.estado === 'revisar' && <div className="flex items-start gap-2 rounded-lg border border-warning/40 bg-warning/10 p-3 text-sm"><AlertTriangle className="mt-0.5 h-4 w-4 text-warning" />
        <div>Las reglas no pudieron extraer: <b>{(d.faltantes || '').split(',').filter(Boolean).map((x: string) => NOMBRE_CAMPO[x] ?? x).join(', ')}</b>. Ajuste las reglas en Bancos &gt; Configuración con el texto de abajo.</div></div>}
      <div className="grid gap-4 sm:grid-cols-3">
        <C k="Aplicación" v={d.aplicada} /><C k="Referencia" v={d.referencia} mono /><C k="Teléfono (parcial)" v={d.telefono} />
        <C k="Monto" v={fmtMoneda(d.monto, d.moneda)} /><C k="Moneda" v={d.moneda} /><C k="Concepto" v={d.concepto} />
        <C k="Cliente destinatario" v={d.cliente} /><C k="Correo recibido" v={d.correo} /><C k="UID" v={d.uid != null ? `${d.uid} (validity ${d.uidvalidity})` : null} mono />
        <C k="Asunto" v={d.asunto} /><C k="Buzón / carpeta" v={d.cuenta ? `${d.cuenta} · ${d.carpeta}` : null} /><C k="Remitente" v={d.remitente} />
        <div className="sm:col-span-3"><C k="Message-ID" v={d.message_id} mono /></div>
      </div>
      <div><div className="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Texto original del correo</div>
        <pre className="max-h-[28rem] overflow-auto whitespace-pre-wrap break-words rounded-lg border bg-muted/40 p-3 text-xs scrollbar-thin">{d.texto_original || '—'}</pre></div>
    </div>}
  </Drawer>;
}

/* ---------------- Pestaña Transferencias ---------------- */
function Transferencias({ setSel }: { setSel: (id: number) => void }) {
  const [f, setF] = useState(vacio);
  const [data, setData] = useState<any>(null);
  const [page, setPage] = useState(1);
  const [size, setSize] = useState(25);
  const fRef = useRef(f); fRef.current = f;
  const pRef = useRef(page); pRef.current = page;
  const sRef = useRef(size); sRef.current = size;
  const cargar = useCallback(async (p = 1, filtros = fRef.current, tam = sRef.current) => {
    setPage(p);
    const j = await api('sinpe_transferencias', { q: filtros.q, desde: filtros.desde, hasta: filtros.hasta, monto_min: filtros.monto_min, monto_max: filtros.monto_max, estado: filtros.revisar, page: p, size: tam }).catch(() => ({ ok: false, error: 'No se pudo consultar' }));
    setData(j);
  }, []);
  useEffect(() => { cargar(1); }, [cargar]);
  useEffect(() => { const t = setInterval(() => !document.hidden && cargar(pRef.current), 60000); return () => clearInterval(t); }, [cargar]);
  const set = (k: keyof typeof vacio) => (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: e.target.value });
  const pags = data?.ok ? Math.max(1, Math.ceil(data.total / data.size)) : 1;
  const limpiar = () => { setF(vacio); cargar(1, vacio); };
  const cambiarTam = (n: number) => { setSize(n); cargar(1, fRef.current, n); };
  return <div className="space-y-4">
    <Card><CardBody className="p-4">
      <form className="flex flex-wrap items-end gap-3" onSubmit={e => { e.preventDefault(); cargar(1); }}>
        <div className="min-w-0 flex-[2_1_16rem]"><Label>Buscar</Label><div className="relative"><Search className="absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
          <Input className="pl-9" value={f.q} onChange={set('q')} placeholder="Referencia, teléfono, monto, concepto, cliente…" /></div></div>
        <div className="min-w-0 flex-[1_1_9.5rem]"><Label>Aplicada desde</Label><Input type="date" value={f.desde} onChange={set('desde')} /></div>
        <div className="min-w-0 flex-[1_1_9.5rem]"><Label>Aplicada hasta</Label><Input type="date" value={f.hasta} onChange={set('hasta')} /></div>
        <div className="min-w-0 flex-[1_1_7rem]"><Label>Monto mínimo</Label><Input inputMode="decimal" value={f.monto_min} onChange={set('monto_min')} placeholder="0" /></div>
        <div className="min-w-0 flex-[1_1_7rem]"><Label>Monto máximo</Label><Input inputMode="decimal" value={f.monto_max} onChange={set('monto_max')} /></div>
        <div className="flex h-9 items-center"><Switch checked={f.revisar === 'revisar'} onChange={v => setF({ ...f, revisar: v ? 'revisar' : '' })} label="A revisar" /></div>
        <div className="flex flex-wrap items-center gap-2"><Button type="submit"><Search className="h-3.5 w-3.5" />Filtrar</Button><Button type="button" variant="outline" onClick={limpiar}><X className="h-3.5 w-3.5" />Limpiar</Button>
          <Button type="button" variant="ghost" size="icon" title="Recargar" onClick={() => cargar(page)}><RefreshCw className="h-4 w-4" /></Button></div>
      </form>
    </CardBody></Card>
    <Card>
      <TablaFilas data={data} setSel={setSel} vacio="No hay transferencias SINPE MOVIL con esos filtros." />
      <Paginador page={page} pags={pags} total={data?.ok ? data.total : undefined} size={size} ir={p => cargar(p)} setSize={cambiarTam} />
    </Card>
  </div>;
}

/* ---------------- Pestaña Cierres (agrupado por día de aplicación) ---------------- */
type Dia = { fecha: string | null; cantidad: number; revisar: number; totales: Record<string, number> };

function DiaFila({ d, monedas, abierto, alternar, setSel }: { d: Dia; monedas: string[]; abierto: boolean; alternar: () => void; setSel: (id: number) => void }) {
  const [det, setDet] = useState<any>(null);
  useEffect(() => {
    if (!abierto || !d.fecha) return;
    setDet(null);
    api('sinpe_transferencias', { desde: d.fecha, hasta: d.fecha, size: 100, page: 1 }).then(setDet).catch(() => setDet({ ok: false, error: 'No se pudo consultar' }));
  }, [abierto, d.fecha]);
  return <>
    <tr className="cursor-pointer hover:bg-muted/40" onClick={alternar}>
      <td className="px-3 py-3"><ChevronDown className={cn('h-4 w-4 text-muted-foreground transition-transform', abierto && 'rotate-180')} /></td>
      <td className="whitespace-nowrap px-4 py-3"><span className="font-medium tabular-nums">{fechaCorta(d.fecha)}</span><span className="ml-2 text-xs capitalize text-muted-foreground">{diaSemana(d.fecha)}</span></td>
      <td className="px-4 py-3 text-right tabular-nums">{fmtNum(d.cantidad)}{d.revisar > 0 && <Pill className="ml-2 bg-warning/15 text-warning">{d.revisar} a revisar</Pill>}</td>
      {monedas.map(m => <td key={m} className="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums">{d.totales[m] != null ? fmtMoneda(d.totales[m], m) : '—'}</td>)}
    </tr>
    {abierto && <tr><td colSpan={3 + monedas.length} className="bg-muted/20 p-0">
      <div className="border-y"><TablaFilas data={det} setSel={setSel} vacio="Sin transferencias ese día." /></div>
      {det?.ok && det.total > det.rows.length && <div className="px-4 py-2 text-xs text-muted-foreground">Se muestran {det.rows.length} de {det.total}; use la pestaña Transferencias con el filtro de fechas para verlas todas.</div>}
    </td></tr>}
  </>;
}

function Cierres({ setSel }: { setSel: (id: number) => void }) {
  const [rango, setRango] = useState({ desde: '', hasta: '' });
  const [data, setData] = useState<any>(null);
  const [abierto, setAbierto] = useState<string | null>(null);
  const rRef = useRef(rango); rRef.current = rango;
  const cargar = useCallback(async (r = rRef.current) => {
    const j = await api('sinpe_cierres', { desde: r.desde, hasta: r.hasta }).catch(() => ({ ok: false, error: 'No se pudo consultar' }));
    setData(j);
  }, []);
  useEffect(() => { cargar(); }, [cargar]);
  const monedas: string[] = data?.ok && data.monedas.length ? data.monedas : ['CRC'];
  const limpiar = () => { const r = { desde: '', hasta: '' }; setRango(r); cargar(r); };
  return <div className="space-y-4">
    <Card><CardBody className="p-4">
      <form className="flex flex-wrap items-end gap-3" onSubmit={e => { e.preventDefault(); cargar(); }}>
        <div className="min-w-0 flex-[1_1_9.5rem]"><Label>Desde</Label><Input type="date" value={rango.desde} onChange={e => setRango({ ...rango, desde: e.target.value })} /></div>
        <div className="min-w-0 flex-[1_1_9.5rem]"><Label>Hasta</Label><Input type="date" value={rango.hasta} onChange={e => setRango({ ...rango, hasta: e.target.value })} /></div>
        <div className="flex flex-wrap items-center gap-2"><Button type="submit"><Search className="h-3.5 w-3.5" />Filtrar</Button><Button type="button" variant="outline" onClick={limpiar}><X className="h-3.5 w-3.5" />Limpiar</Button>
          <a href={apiUrl('sinpe_cierres', { desde: rango.desde, hasta: rango.hasta, csv: 1 })} download><Button type="button" variant="outline"><Download className="h-3.5 w-3.5" />Exportar CSV</Button></a></div>
      </form>
    </CardBody></Card>
    {data?.ok && <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
      <Card className="p-4"><div className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Total del rango</div>
        <div className="mt-1 text-2xl font-semibold tabular-nums">{monedas.map(m => <div key={m}>{fmtMoneda(data.general.totales[m] ?? 0, m)}</div>)}</div></Card>
      <Card className="p-4"><div className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Transferencias</div><div className="mt-1 text-2xl font-semibold tabular-nums">{fmtNum(data.general.cantidad)}</div></Card>
      <Card className="p-4"><div className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Días con movimientos</div><div className="mt-1 text-2xl font-semibold tabular-nums">{fmtNum(data.dias.length)}</div></Card>
    </div>}
    <Card>
      <div className="w-full overflow-x-auto scrollbar-thin"><table className="w-full min-w-[32rem] text-sm">
        <thead className="bg-muted/50 text-left text-xs uppercase tracking-wide text-muted-foreground"><tr>
          <th className="w-8 px-3 py-3" /><th className="px-4 py-3 font-medium">Fecha (aplicación)</th><th className="px-4 py-3 text-right font-medium">Cantidad</th>
          {monedas.map(m => <th key={m} className="whitespace-nowrap px-4 py-3 text-right font-medium">Total {m}</th>)}</tr></thead>
        <tbody className="divide-y">{!data ? <tr><td colSpan={3 + monedas.length} className="p-10 text-center"><Spinner /></td></tr> : !data.ok ? <tr><td colSpan={3 + monedas.length}><Empty>{data.error || 'No disponible'}</Empty></td></tr> : !data.dias.length ? <tr><td colSpan={3 + monedas.length}><Empty>No hay cierres con ese rango.</Empty></td></tr> :
          (data.dias as Dia[]).map(d => <DiaFila key={d.fecha ?? 'sin'} d={d} monedas={monedas} abierto={abierto === (d.fecha ?? 'sin')} alternar={() => setAbierto(abierto === (d.fecha ?? 'sin') ? null : (d.fecha ?? 'sin'))} setSel={setSel} />)}</tbody>
        {data?.ok && data.dias.length > 0 && <tfoot className="border-t-2 bg-muted/40 font-semibold"><tr>
          <td /><td className="px-4 py-3">Total general</td><td className="px-4 py-3 text-right tabular-nums">{fmtNum(data.general.cantidad)}</td>
          {monedas.map(m => <td key={m} className="whitespace-nowrap px-4 py-3 text-right tabular-nums">{fmtMoneda(data.general.totales[m] ?? 0, m)}</td>)}</tr></tfoot>}
      </table></div>
    </Card>
    <p className="text-xs text-muted-foreground">Cada día se agrupa por la fecha de aplicación que informa el banco. Haga clic en un día para ver sus transferencias.</p>
  </div>;
}

/* ---------------- Pestaña Bitácora (solo admin) ---------------- */
function Bitacora() {
  const [e, setE] = useState<any>(null);
  const cargar = useCallback(() => api('sinpe_estado').then(j => setE(j)).catch(() => setE({ ok: false, error: 'No se pudo consultar' })), []);
  useEffect(() => { cargar(); }, [cargar]);
  const log: string[] = e?.log ?? [];
  return <Card>
    <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3"><div className="text-sm font-semibold">Bitácora del lector SINPE MOVIL {e?.ok && <span className="font-normal text-muted-foreground">({log.length} líneas recientes)</span>}</div>
      <Button size="sm" variant="outline" onClick={cargar}><RefreshCw className="h-3.5 w-3.5" />Actualizar</Button></div>
    {!e ? <div className="flex justify-center py-10"><Spinner /></div> : !e.ok ? <Empty>{e.error || 'No disponible'}</Empty> : !log.length ? <Empty>Sin registros todavía.</Empty> :
      <pre className="max-h-[36rem] overflow-auto whitespace-pre-wrap break-words bg-[hsl(222_40%_6%)] p-4 font-mono text-[11px] text-slate-200 scrollbar-thin">{log.join('\n')}</pre>}
  </Card>;
}

export default function BancosTransferencias({ verEstado = false }: { verEstado?: boolean }) {
  const [tab, setTab] = useState<Pestana>('transferencias');
  const [sel, setSel] = useState<number | null>(null);
  const items: { id: Pestana; label: string }[] = [{ id: 'transferencias', label: 'Transferencias' }, { id: 'cierres', label: 'Cierres' }, ...(verEstado ? [{ id: 'bitacora' as Pestana, label: 'Bitácora' }] : [])];
  const tabActual: Pestana = items.some(i => i.id === tab) ? tab : 'transferencias';
  return <div className="min-w-0 space-y-4">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div className="max-w-full overflow-x-auto"><Tabs value={tabActual} onChange={setTab} items={items} /></div>
      {verEstado && <SinpeEstado />}
    </div>
    {tabActual === 'transferencias' && <Transferencias setSel={setSel} />}
    {tabActual === 'cierres' && <Cierres setSel={setSel} />}
    {tabActual === 'bitacora' && verEstado && <Bitacora />}
    <Detalle id={sel} onClose={() => setSel(null)} />
  </div>;
}
