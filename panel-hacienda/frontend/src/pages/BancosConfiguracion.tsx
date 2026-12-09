import { useCallback, useEffect, useMemo, useState } from 'react';
import { CheckCircle2, FlaskConical, KeyRound, RotateCcw, Save, XCircle } from 'lucide-react';
import { api } from '../lib/api';
import { cn } from '../lib/utils';
import { Button, Card, CardBody, CardHeader, CardTitle, Input, Label, Modal, Pill, Select, Spinner, Switch, useToast } from '../components/ui';
import SinpeEstado from '../components/SinpeEstado';

const REGLAS = ['filtro_remitentes', 'filtro_asunto', 'palabra_clave', 'regex_referencia', 'regex_telefono', 'regex_monto', 'regex_moneda', 'regex_concepto', 'regex_fecha', 'regex_hora', 'regex_cliente',
  'formato_fecha', 'separador_miles', 'separador_decimal'];
const IMAP = ['imap_host', 'imap_port', 'imap_ssl', 'imap_usuario', 'imap_carpeta', 'dias_inicial', 'max_por_corrida'];
const CAMPOS: { k: string; et: string; ayuda: string; obligatorio?: boolean }[] = [
  { k: 'regex_referencia', et: 'Referencia', ayuda: 'Número único de la transferencia (no se admiten duplicados)', obligatorio: true },
  { k: 'regex_telefono', et: 'Teléfono (parcial)', ayuda: 'Ej. 6******7' },
  { k: 'regex_monto', et: 'Monto', ayuda: 'Solo el número, con los separadores definidos abajo', obligatorio: true },
  { k: 'regex_moneda', et: 'Moneda', ayuda: 'Colones → CRC, Dólares → USD' },
  { k: 'regex_concepto', et: 'Concepto', ayuda: 'Texto libre del "por concepto …"' },
  { k: 'regex_fecha', et: 'Fecha de aplicación', ayuda: 'Se interpreta con el formato de fecha de abajo', obligatorio: true },
  { k: 'regex_hora', et: 'Hora de aplicación', ayuda: 'HH:mm (24 h o con AM/PM)' },
  { k: 'regex_cliente', et: 'Cliente destinatario', ayuda: 'Nombre en "Estimado Cliente …"' },
];
type Form = Record<string, string>;

function Campo({ et, ayuda, error, children, obligatorio }: { et: string; ayuda?: string; error?: string; children: React.ReactNode; obligatorio?: boolean }) {
  return <div className="min-w-0"><Label>{et}{obligatorio && <span className="text-danger"> *</span>}</Label>{children}
    {error ? <p className="mt-1 text-xs text-danger">{error}</p> : ayuda ? <p className="mt-1 text-xs text-muted-foreground">{ayuda}</p> : null}</div>;
}

export default function BancosConfiguracion() {
  const toast = useToast();
  const [cfg, setCfg] = useState<any>(null);
  const [form, setForm] = useState<Form>({});
  const [pass, setPass] = useState('');
  const [borrarPass, setBorrarPass] = useState(false);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [guardando, setGuardando] = useState(false);
  const [confirmar, setConfirmar] = useState(false);
  const [texto, setTexto] = useState(''); const [rem, setRem] = useState(''); const [asunto, setAsunto] = useState('');
  const [prueba, setPrueba] = useState<any>(null); const [probando, setProbando] = useState(false);

  const aplicar = useCallback((j: any) => { setCfg(j); setForm(j.valores); setPass(''); setBorrarPass(false); setErrores({}); }, []);
  const cargar = useCallback(() => api('sinpe_config').then(j => { if (j.ok) aplicar(j); else setCfg({ error: j.error }); }).catch(() => setCfg({ error: 'No se pudo cargar' })), [aplicar]);
  useEffect(() => { cargar(); }, [cargar]);

  const sucio = useMemo(() => !!cfg?.valores && (Object.keys(cfg.valores).some(k => cfg.valores[k] !== form[k]) || pass !== '' || borrarPass), [cfg, form, pass, borrarPass]);
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setForm({ ...form, [k]: e.target.value });
  const distinto = (k: string) => cfg?.defaults && form[k] !== cfg.defaults[k];

  const guardar = async () => {
    setGuardando(true);
    try {
      const body: Record<string, string> = {};
      [...REGLAS, ...IMAP].forEach(k => { body[k] = form[k] ?? ''; });
      if (pass !== '') body.imap_password = pass;
      if (borrarPass) body.borrar_password = '1';
      const j = await api('sinpe_config_guardar', {}, body);
      if (j.ok) { aplicar(j); toast('ok', j.mensaje || 'Guardado'); } else { setErrores(j.errores ?? {}); toast('error', j.error || 'No se pudo guardar'); }
    } finally { setGuardando(false); }
  };
  const restaurar = async () => {
    setConfirmar(false); setGuardando(true);
    try { const j = await api('sinpe_config_restaurar', {}, {}); if (j.ok) { aplicar(j); toast('ok', j.mensaje); } else toast('error', j.error || 'No se pudo restaurar'); }
    finally { setGuardando(false); }
  };
  const probar = async () => {
    setProbando(true); setPrueba(null);
    try {
      const body: Record<string, string> = { texto, remitente: rem, asunto };
      REGLAS.forEach(k => { body[k] = form[k] ?? ''; });
      const j = await api('sinpe_config_probar', {}, body);
      if (j.ok) { setPrueba(j); setErrores({}); } else { setErrores(j.errores ?? {}); toast('error', j.error || 'No se pudo probar'); }
    } finally { setProbando(false); }
  };

  if (!cfg) return <div className="flex justify-center py-20"><Spinner /></div>;
  if (cfg.error) return <Card><CardBody className="text-sm text-danger">{cfg.error}</CardBody></Card>;
  const E = (k: string) => errores[k];
  const mono = 'font-mono text-xs';

  return <div className="space-y-4">
    <SinpeEstado onCambio={cargar} />

    <Card>
      <CardHeader>
        <div><CardTitle>Configuración de Bancos · SINPE MOVIL</CardTitle>
          <p className="text-xs text-muted-foreground">Solo se detectan correos con la palabra clave y el remitente/asunto permitidos; todo lo demás se ignora. El lector nunca borra, mueve ni marca correos.</p></div>
        <div className="flex flex-wrap items-center gap-2">
          {sucio && <Pill className="bg-warning/15 text-warning">Cambios sin guardar</Pill>}
          <Button size="sm" variant="outline" onClick={() => setConfirmar(true)} disabled={guardando}><RotateCcw className="h-3.5 w-3.5" />Restaurar valores por defecto</Button>
          <Button size="sm" variant="ghost" onClick={() => aplicar(cfg)} disabled={!sucio || guardando}>Descartar</Button>
          <Button size="sm" onClick={guardar} loading={guardando} disabled={!sucio}><Save className="h-3.5 w-3.5" />Guardar</Button>
        </div>
      </CardHeader>
    </Card>

    <Card>
      <CardHeader><CardTitle>Buzón de correo (IMAP, solo lectura)</CardTitle>
        <span className="text-xs text-muted-foreground">Contraseña: {cfg.password_configurada ? <b className="text-success">configurada: sí</b> : <b className="text-warning">configurada: no</b>}</span></CardHeader>
      <CardBody className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Campo et="Servidor" error={E('imap_host')}><Input value={form.imap_host ?? ''} onChange={set('imap_host')} placeholder="mail.lospaticas.com" /></Campo>
        <Campo et="Puerto" error={E('imap_port')}><Input inputMode="numeric" value={form.imap_port ?? ''} onChange={set('imap_port')} /></Campo>
        <Campo et="Seguridad" ayuda="Solo SSL/TLS (IMAPS); no se admite conexión sin cifrar" error={E('imap_ssl')}><div className="flex h-9 items-center"><Switch checked={form.imap_ssl === '1'} onChange={v => setForm({ ...form, imap_ssl: v ? '1' : '0' })} label="SSL/TLS" /></div></Campo>
        <Campo et="Carpeta" error={E('imap_carpeta')}><Input value={form.imap_carpeta ?? ''} onChange={set('imap_carpeta')} placeholder="INBOX" /></Campo>
        <Campo et="Usuario" error={E('imap_usuario')} ayuda="Buzón que recibe las notificaciones del banco"><Input autoComplete="off" value={form.imap_usuario ?? ''} onChange={set('imap_usuario')} placeholder="usuario@lospaticas.com" /></Campo>
        <Campo et="Contraseña" error={E('imap_password')} ayuda={cfg.password_configurada ? 'Dejar vacío para conservar la guardada. Nunca se muestra.' : 'Se guarda cifrada; nunca se muestra.'}>
          <div className="relative"><KeyRound className="absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
            <Input className="pl-9" type="password" autoComplete="new-password" value={pass} onChange={e => { setPass(e.target.value); setBorrarPass(false); }} placeholder={cfg.password_configurada ? '•••••••• (configurada)' : 'sin configurar'} /></div>
          {cfg.password_configurada && <label className="mt-1.5 flex cursor-pointer items-center gap-2 text-xs text-muted-foreground"><input type="checkbox" checked={borrarPass} onChange={e => { setBorrarPass(e.target.checked); if (e.target.checked) setPass(''); }} />Eliminar la contraseña guardada</label>}
        </Campo>
        <Campo et="Primera corrida: días hacia atrás" error={E('dias_inicial')} ayuda="0 = solo correos nuevos desde que se active"><Input inputMode="numeric" value={form.dias_inicial ?? ''} onChange={set('dias_inicial')} /></Campo>
        <Campo et="Máx. correos por corrida" error={E('max_por_corrida')}><Input inputMode="numeric" value={form.max_por_corrida ?? ''} onChange={set('max_por_corrida')} /></Campo>
      </CardBody>
    </Card>

    <Card>
      <CardHeader><CardTitle>Filtros de detección</CardTitle><span className="text-xs text-muted-foreground">Un correo se acepta solo si cumple los tres</span></CardHeader>
      <CardBody className="grid gap-4 lg:grid-cols-3">
        <Campo et="Remitentes permitidos" error={E('filtro_remitentes')} ayuda="Correo, @dominio o dominio; separe con coma. Vacío = cualquiera"><Input className={mono} value={form.filtro_remitentes ?? ''} onChange={set('filtro_remitentes')} /></Campo>
        <Campo et="Asunto (expresión regular)" error={E('filtro_asunto')} ayuda="Vacío = cualquier asunto"><Input className={mono} value={form.filtro_asunto ?? ''} onChange={set('filtro_asunto')} /></Campo>
        <Campo et="Palabra clave obligatoria" obligatorio error={E('palabra_clave')} ayuda="En el asunto o el cuerpo; sin distinguir mayúsculas ni tildes"><Input value={form.palabra_clave ?? ''} onChange={set('palabra_clave')} /></Campo>
      </CardBody>
    </Card>

    <Card>
      <CardHeader><CardTitle>Reglas de extracción</CardTitle><span className="text-xs text-muted-foreground">Expresión regular (PCRE, sin distinguir mayúsculas) con un grupo ( ) que captura el valor. El texto se compacta antes (espacios y saltos de línea = un espacio).</span></CardHeader>
      <CardBody className="space-y-4">
        <div className="grid gap-4 lg:grid-cols-2">{CAMPOS.map(c => <Campo key={c.k} et={c.et} obligatorio={c.obligatorio} ayuda={c.ayuda} error={E(c.k)}>
          <Input className={cn(mono, distinto(c.k) && 'border-primary/60')} value={form[c.k] ?? ''} onChange={set(c.k)} spellCheck={false} /></Campo>)}</div>
        <div className="grid gap-4 border-t pt-4 sm:grid-cols-3">
          <Campo et="Formato de fecha" error={E('formato_fecha')} ayuda="dd, MM, yyyy (o yy) y separadores"><Input className={mono} value={form.formato_fecha ?? ''} onChange={set('formato_fecha')} /></Campo>
          <Campo et="Separador de miles" error={E('separador_miles')}><Select value={form.separador_miles ?? ''} onChange={set('separador_miles')}><option value=",">Coma ( , )</option><option value=".">Punto ( . )</option><option value=" ">Espacio</option><option value="'">Apóstrofo ( ' )</option><option value="">Ninguno</option></Select></Campo>
          <Campo et="Separador decimal" error={E('separador_decimal')}><Select value={form.separador_decimal ?? '.'} onChange={set('separador_decimal')}><option value=".">Punto ( . )</option><option value=",">Coma ( , )</option></Select></Campo>
        </div>
      </CardBody>
    </Card>

    <Card>
      <CardHeader><div><CardTitle>Probar regla</CardTitle><p className="text-xs text-muted-foreground">Pegue el texto (o el HTML) de un correo. Se prueba con las reglas que ve arriba, aunque no estén guardadas. No lee ningún buzón ni guarda nada.</p></div>
        <Button size="sm" onClick={probar} loading={probando} disabled={!texto.trim()}><FlaskConical className="h-3.5 w-3.5" />Probar</Button></CardHeader>
      <CardBody className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Campo et="Remitente (opcional)" ayuda="Para comprobar el filtro de remitentes"><Input value={rem} onChange={e => setRem(e.target.value)} placeholder="BAC - SINPE <notificaciones@baccredomatic.cr>" /></Campo>
          <Campo et="Asunto (opcional)" ayuda="Para comprobar el filtro de asunto"><Input value={asunto} onChange={e => setAsunto(e.target.value)} placeholder="Notificacion Transaccion SINPE Movil" /></Campo>
        </div>
        <textarea value={texto} onChange={e => setTexto(e.target.value)} rows={7} spellCheck={false} placeholder="Hola Estimado Cliente … BAC le comunica que recibió una transferencia SINPE MOVIL con el número de referencia …"
          className="w-full rounded-md border bg-background px-3 py-2 font-mono text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
        {prueba && <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2 text-sm">
            {prueba.detectado ? <Pill className="bg-success/15 text-success">Se detectaría como SINPE MOVIL</Pill> : <Pill className="bg-danger/15 text-danger">Se ignoraría: {prueba.filtros.motivo}</Pill>}
            {prueba.estado === 'ok' ? <Pill className="bg-success/15 text-success">Datos completos</Pill> : <Pill className="bg-warning/15 text-warning">A revisar: faltan {prueba.faltantes.join(', ')}</Pill>}
            {prueba.fecha_aplicacion && <span className="text-xs text-muted-foreground">Aplicación: <b className="tabular-nums text-foreground">{prueba.fecha_aplicacion}</b></span>}
          </div>
          <div className="overflow-x-auto rounded-lg border"><table className="w-full text-sm">
            <thead className="bg-muted/50 text-left text-xs uppercase tracking-wide text-muted-foreground"><tr><th className="px-3 py-2 font-medium" /><th className="px-3 py-2 font-medium">Campo</th><th className="px-3 py-2 font-medium">Texto encontrado</th><th className="px-3 py-2 font-medium">Valor extraído</th></tr></thead>
            <tbody className="divide-y">{prueba.campos.map((c: any) => <tr key={c.campo}>
              <td className="px-3 py-2">{c.ok ? <CheckCircle2 className="h-4 w-4 text-success" /> : <XCircle className={cn('h-4 w-4', c.obligatorio ? 'text-danger' : 'text-muted-foreground')} />}</td>
              <td className="px-3 py-2 font-medium">{c.etiqueta}</td>
              <td className="px-3 py-2 font-mono text-xs">{c.crudo ?? <span className="text-muted-foreground">{c.regex ? 'sin coincidencia' : '(sin regla)'}</span>}{c.error && <div className="text-danger">{c.error}</div>}</td>
              <td className="px-3 py-2 font-mono text-xs">{c.valor != null ? String(c.valor) : '—'}</td></tr>)}</tbody>
          </table></div>
        </div>}
      </CardBody>
    </Card>

    <Modal open={confirmar} onClose={() => setConfirmar(false)} title="Restaurar valores por defecto" tone="warning"
      footer={<><Button variant="outline" onClick={() => setConfirmar(false)}>Cancelar</Button><Button onClick={restaurar}><RotateCcw className="h-3.5 w-3.5" />Restaurar</Button></>}>
      <p className="text-sm">Se vuelven a poner los <b>filtros, expresiones regulares y formatos</b> originales (basados en el correo de ejemplo de BAC). El buzón IMAP, la contraseña y los demás ajustes <b>no se tocan</b>. Los cambios sin guardar de esta pantalla se pierden.</p>
    </Modal>
  </div>;
}
