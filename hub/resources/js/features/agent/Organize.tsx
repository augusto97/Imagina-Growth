import { CircleCheckBig, Columns3, ListChecks, NotebookPen, Plus, Settings2, Sparkles, Tags, Trash2, UserPen } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { useContactFields } from '@/features/contacts/fields';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { normalizeOrganize, ORGANIZE_LIMITS, organizeLines, organizeProblems } from './organize';
import { StudioCard } from './Studio';
import type { AgentSettings, OrganizeOp, OrganizeSettings } from './types';

const ContactFieldsDialog = lazy(() => import('@/features/contacts/ContactFieldsDialog'));

/*
 * «Lo que hace» → «Ordenar el chat» (0.24.0, inteligencia.md §6.19): cuando atiende solo, el agente pone etiquetas de
 * tu lista, guarda en la ficha del contacto lo que el cliente escribió, deja una nota para tu equipo y cierra el chat
 * cuando cumplió su objetivo. Desde la 0.46.0 también pasa al lead a la etapa siguiente del embudo cuando el chat lo
 * muestra (lo de cada etapa se escribe en Leads → «Configurar etapa»). Lo comparten todos los agentes; se guarda con el
 * resto de los ajustes (borrador).
 */

export function OrganizePart({ s, set, errors = {} }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void; errors?: Record<string, string> }) {
    const { t } = useTranslation();
    const o = normalizeOrganize(s.organize);
    const update = (patch: Partial<OrganizeSettings>) => set({ organize: { ...o, ...patch } });
    const problems = organizeProblems(o);
    /** El problema de un campo: el del hub (`organize.<ruta>`) o el que vemos aquí. */
    const problemAt = (path: string): string | undefined => {
        const server = errors[`organize.${path}`];
        if (server) return server;
        const p = problems[path];
        return p ? t(`agent.organize.problems.${p.key}`, p.values ?? {}) : undefined;
    };
    const setLabel = (i: number, patch: Partial<OrganizeSettings['labels']['list'][number]>) =>
        update({ labels: { ...o.labels, list: o.labels.list.map((l, j) => (j === i ? { ...l, ...patch } : l)) } });

    return (
        <div className="igr:space-y-5">
            <StudioCard>
                <div className="igr:flex igr:items-start igr:gap-3">
                    <Tags className="igr:mt-0.5 igr:size-5 igr:shrink-0 igr:text-primary" aria-hidden />
                    <div className="igr:min-w-0 igr:space-y-1">
                        <h3 className="igr:text-body igr:font-semibold">{t('agent.organize.title')}</h3>
                        <p className="igr:text-support igr:text-muted-foreground">{t('agent.organize.help')}</p>
                    </div>
                </div>
                {s.default_mode === 'assist' ? <Callout tone="warning">{t('agent.organize.assistOnly')}</Callout> : <p className="igr:text-xs igr:text-muted-foreground">{t('agent.organize.autoOnly')}</p>}
            </StudioCard>

            <StudioCard title={<Heading icon={Tags} text={t('agent.organize.labels.title')} />} description={t('agent.organize.labels.help')}>
                <Switch checked={o.labels.enabled} onCheckedChange={(enabled) => update({ labels: { ...o.labels, enabled, list: enabled && o.labels.list.length === 0 ? [{ name: '', when: '' }] : o.labels.list } })} label={t('agent.organize.labels.enabled')} />
                {o.labels.enabled ? (
                    <div className="igr:space-y-3">
                        {o.labels.list.map((l, i) => {
                            const id = `organize-label-${String(i)}`;
                            return (
                                <div key={i} className="igr:grid igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_auto]">
                                    <div className="igr:min-w-0">
                                        <Label htmlFor={`${id}-name`} className="igr:text-xs">
                                            {t('agent.organize.labels.name')}
                                        </Label>
                                        <Input
                                            id={`${id}-name`}
                                            className="igr:mt-1"
                                            value={l.name}
                                            maxLength={ORGANIZE_LIMITS.label}
                                            placeholder={t('agent.organize.labels.namePlaceholder')}
                                            aria-invalid={problemAt(`labels.list.${String(i)}.name`) ? true : undefined}
                                            onChange={(e) => setLabel(i, { name: e.target.value })}
                                        />
                                        <FieldError message={problemAt(`labels.list.${String(i)}.name`)} />
                                    </div>
                                    <div className="igr:min-w-0">
                                        <Label htmlFor={`${id}-when`} className="igr:text-xs">
                                            {t('agent.organize.labels.when')}
                                        </Label>
                                        <Input
                                            id={`${id}-when`}
                                            className="igr:mt-1"
                                            value={l.when}
                                            maxLength={ORGANIZE_LIMITS.when}
                                            placeholder={t('agent.organize.labels.whenPlaceholder')}
                                            onChange={(e) => setLabel(i, { when: e.target.value })}
                                        />
                                        <FieldError message={problemAt(`labels.list.${String(i)}.when`)} />
                                    </div>
                                    <div className="igr:flex igr:items-end">
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="ghost"
                                            aria-label={t('agent.organize.labels.remove', { name: l.name.trim() || String(i + 1) })}
                                            onClick={() => update({ labels: { ...o.labels, list: o.labels.list.filter((_, j) => j !== i) } })}
                                        >
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </div>
                                </div>
                            );
                        })}
                        <FieldError message={problemAt('labels.list')} />
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                            <Button type="button" size="sm" variant="outline" disabled={o.labels.list.length >= ORGANIZE_LIMITS.labels} onClick={() => update({ labels: { ...o.labels, list: [...o.labels.list, { name: '', when: '' }] } })}>
                                <Plus aria-hidden />
                                {t('agent.organize.labels.add')}
                            </Button>
                            <span className="igr:text-xs igr:text-muted-foreground">{t('agent.organize.labels.note', { max: ORGANIZE_LIMITS.labels })}</span>
                        </div>
                    </div>
                ) : null}
            </StudioCard>

            <FieldsCard enabled={o.fields.enabled} onChange={(enabled) => update({ fields: { enabled } })} />

            <StudioCard title={<Heading icon={NotebookPen} text={t('agent.organize.notes.title')} />} description={t('agent.organize.notes.help')}>
                <Switch checked={o.notes.enabled} onCheckedChange={(enabled) => update({ notes: { ...o.notes, enabled } })} label={t('agent.organize.notes.enabled')} />
                {o.notes.enabled ? (
                    <WhenField id="organize-notes-when" value={o.notes.when} label={t('agent.organize.notes.when')} placeholder={t('agent.organize.notes.whenPlaceholder')} hint={t('agent.organize.notes.whenHelp')} problem={problemAt('notes.when')} onChange={(when) => update({ notes: { ...o.notes, when } })} />
                ) : null}
            </StudioCard>

            <StudioCard title={<Heading icon={CircleCheckBig} text={t('agent.organize.close.title')} />} description={t('agent.organize.close.help')}>
                <Switch checked={o.close.enabled} onCheckedChange={(enabled) => update({ close: { ...o.close, enabled } })} label={t('agent.organize.close.enabled')} />
                {o.close.enabled ? (
                    <>
                        <WhenField id="organize-close-when" value={o.close.when} label={t('agent.organize.close.when')} placeholder={t('agent.organize.close.whenPlaceholder')} hint={t('agent.organize.close.whenHelp')} problem={problemAt('close.when')} onChange={(when) => update({ close: { ...o.close, when } })} />
                        <ul className="igr:space-y-1 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-xs igr:text-muted-foreground">
                            {(['reopens', 'notWhen'] as const).map((k) => (
                                <li key={k}>{t(`agent.organize.close.${k}`)}</li>
                            ))}
                        </ul>
                    </>
                ) : null}
            </StudioCard>

            <StageCard enabled={o.stage.enabled} onChange={(enabled) => update({ stage: { enabled } })} />
        </div>
    );
}

/** Pasar al lead a la etapa siguiente del embudo (0.46.0): lo de cada etapa se escribe en Leads, en el menú de la columna. */
function StageCard({ enabled, onChange }: { enabled: boolean; onChange: (enabled: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <StudioCard title={<Heading icon={Columns3} text={t('agent.organize.stage.title')} />} description={t('agent.organize.stage.help')}>
            <Switch checked={enabled} onCheckedChange={onChange} label={t('agent.organize.stage.enabled')} />
            <ul className="igr:space-y-1 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-xs igr:text-muted-foreground">
                {(['never', 'notice'] as const).map((k) => (
                    <li key={k}>{t(`agent.organize.stage.${k}`)}</li>
                ))}
            </ul>
            <p className="igr:text-xs igr:text-muted-foreground">
                {t('agent.organize.stage.where')}{' '}
                <Link to={`/w/${workspace.id}/leads`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                    {t('agent.organize.stage.open')}
                </Link>
            </p>
        </StudioCard>
    );
}

function Heading({ icon: Icon, text }: { icon: typeof Tags; text: string }) {
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-2">
            <Icon className="igr:size-4 igr:text-primary" aria-hidden />
            {text}
        </span>
    );
}

function WhenField({ id, value, label, placeholder, hint, problem, onChange }: { id: string; value: string | null; label: string; placeholder: string; hint: string; problem?: string; onChange: (when: string) => void }) {
    return (
        <div>
            <Label htmlFor={id}>{label}</Label>
            <Textarea id={id} className="igr:mt-1.5" rows={2} maxLength={ORGANIZE_LIMITS.when} value={value ?? ''} placeholder={placeholder} aria-invalid={problem ? true : undefined} onChange={(e) => onChange(e.target.value)} />
            <FieldError message={problem} />
            <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{hint}</p>
        </div>
    );
}

/** Los campos del contacto que la IA puede llenar (se marcan en «Administrar campos», los mismos del perfil). */
function FieldsCard({ enabled, onChange }: { enabled: boolean; onChange: (enabled: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useContactFields(workspace.id);
    const [managing, setManaging] = useState(false);
    const fillable = (query.data?.data ?? []).filter((f) => f.ai_fill && !f.sensitive);

    return (
        <StudioCard title={<Heading icon={UserPen} text={t('agent.organize.fields.title')} />} description={t('agent.organize.fields.help')}>
            <Switch checked={enabled} onCheckedChange={onChange} label={t('agent.organize.fields.enabled')} />
            {query.isLoading ? null : fillable.length > 0 ? (
                <div className={cn('igr:space-y-2', !enabled && 'igr:opacity-60')}>
                    <p className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.organize.fields.list')}</p>
                    <ul className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {fillable.map((f) => (
                            <li key={f.id}>
                                <Badge variant="secondary">
                                    <Sparkles className="igr:size-3" aria-hidden />
                                    {f.label}
                                </Badge>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : (
                <Callout tone={enabled ? 'warning' : 'neutral'} icon={ListChecks}>
                    {t('agent.organize.fields.none')}
                </Callout>
            )}
            <p className="igr:text-xs igr:text-muted-foreground">{t('agent.organize.fields.rules')}</p>
            <Button type="button" size="sm" variant="outline" onClick={() => setManaging(true)}>
                <Settings2 aria-hidden />
                {t('agent.organize.fields.manage')}
            </Button>
            {managing ? (
                <Suspense fallback={null}>
                    <ContactFieldsDialog onClose={() => setManaging(false)} />
                </Suspense>
            ) : null}
        </StudioCard>
    );
}

/** Lo que habría ordenado en «Pruébalo» (en la prueba no se aplica nada). */
export function SandboxOrganizeNotes({ ops }: { ops: readonly OrganizeOp[] | undefined }) {
    const { t } = useTranslation();
    const lines = organizeLines(ops, t);
    if (lines.length === 0) return null;
    return (
        <div className="igr:mt-2 igr:rounded-lg igr:border igr:border-dashed igr:px-3 igr:py-2 igr:text-xs">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                <Tags className="igr:size-3.5 igr:text-primary" aria-hidden />
                {t('agent.organize.sandboxTitle')}
            </p>
            <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-5 igr:text-muted-foreground">
                {lines.map((line, i) => (
                    <li key={i}>{line}</li>
                ))}
            </ul>
        </div>
    );
}
