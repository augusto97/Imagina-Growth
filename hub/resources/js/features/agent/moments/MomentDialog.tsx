import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input, Select, Textarea } from '@/components/ui/input';
import { SkeletonText } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { shortTime } from '@/features/inbox/bulk/results';
import { customRange, isLocalDateTime } from '@/features/inbox/later';
import { LoadFailed } from '@/features/inbox/LoadFailed';
import { useStatusClock } from '@/features/inbox/statusClock';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type Moment, type MomentPreset, type MomentsResponse, type MomentWhen, useMoments, useSaveMoment } from './api';

export interface MomentDialogProps {
    open: boolean;
    onClose: () => void;
    /** El que se cambia (`amo_…`); sin él, uno nuevo. */
    moment?: string | null;
    /** Sale de un problema por el que muchos escriben (0.93.0): el comienzo ya viene escrito para revisarlo. */
    incident?: { id: string; draft: string } | null;
}

/**
 * Un aviso del momento (0.93.0, docs/diseno/reglas-y-ritmo.md §4): qué tiene que saber el agente y hasta cuándo. Se abre desde «Tu agente» y desde
 * un problema por el que muchos escriben. Guardarlo no le escribe a nadie: lo cuenta cuando venga al caso.
 */
export function MomentDialog({ open, onClose, moment = null, incident = null }: MomentDialogProps) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={(next) => (next ? undefined : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t(moment !== null ? 'agentMoments.dialog.change' : incident !== null ? 'agentMoments.dialog.incident' : 'agentMoments.dialog.add')}</DialogTitle>
                    <DialogDescription>{t('agentMoments.dialog.help')}</DialogDescription>
                </DialogHeader>
                <Loaded onClose={onClose} moment={moment} incident={incident} />
            </DialogContent>
        </Dialog>
    );
}

function Loaded({ onClose, moment, incident }: Required<Omit<MomentDialogProps, 'open'>>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useMoments(workspace.id);
    if (blockedByError(query)) return <LoadFailed text={t('agentMoments.failed')} onRetry={() => void query.refetch()} />;
    if (query.data === undefined) return <SkeletonText lines={5} />;
    return <Form data={query.data} start={query.data.data.find((m) => m.id === moment) ?? null} incident={incident} onClose={onClose} />;
}

function Form({ data, start, incident, onClose }: { data: MomentsResponse; start: Moment | null; incident: MomentDialogProps['incident']; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useStatusClock();
    const save = useSaveMoment(workspace.id);
    // El que se abrió: si vence mientras se cambia, guardar lo dice en vez de poner otro.
    const [saved] = useState(start);
    const [text, setText] = useState(saved?.text ?? incident?.draft ?? '');
    // Al arreglar algo, una hora; para lo de hoy, hasta que cierren. Lo que ya está puesto conserva su hora.
    const [until, setUntil] = useState<MomentPreset | 'custom'>(() => (saved ? 'custom' : incident ? 'in_1h' : (data.presets.find((p) => p.key === 'closing' || p.key === 'today')?.key ?? 'in_1h')));
    const [at, setAt] = useState(saved?.local ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const range = customRange(clock.now, workspace.timezone, data.max_days);
    // Con la hora de siempre no se manda: guardar otra vez «hasta las 3» no puede chocar con que falten dos minutos.
    const when: MomentWhen | null = until !== 'custom' ? { until } : at === saved?.local ? null : { at };
    const ready = text.trim() !== '' && (until !== 'custom' || isLocalDateTime(at));

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (!ready) return;
        setErrors({});
        save.mutate(
            { id: saved?.id ?? null, text: text.trim(), when, incident: incident?.id },
            {
                onSuccess: (r) => {
                    const made = r.data.find((m) => (saved ? m.id === saved.id : !data.data.some((old) => old.id === m.id)));
                    toast.success(t(r.agent_on ? 'agentMoments.saved' : 'agentMoments.savedOff'), made ? t('agentMoments.savedHelp', { until: made.until }) : undefined);
                    onClose();
                },
                onError: (err) => (isApiError(err, 'validation') && (err.fieldErrors.text || err.fieldErrors.until) ? setErrors(err.fieldErrors) : setErrors({ moment: errorMessage(err, t) })),
            },
        );
    };

    return (
        <form onSubmit={submit}>
            <div className="igr:space-y-4">
                {errors.moment ? <Callout tone="danger">{errors.moment}</Callout> : null}
                {data.agent_on ? null : <Callout tone="warning">{t('agentMoments.dialog.off')}</Callout>}
                <Field label={t('agentMoments.dialog.text')} hint={t('agentMoments.dialog.hint')} error={errors.text}>
                    {(field) => (
                        <Textarea {...field} value={text} maxLength={data.length} rows={3} autoFocus placeholder={t('agentMoments.dialog.placeholder')} onChange={(e) => setText(e.target.value)} />
                    )}
                </Field>
                <Field label={t('agentMoments.dialog.until')} error={until === 'custom' ? undefined : errors.until}>
                    {(field) => (
                        <Select {...field} value={until} onChange={(e) => setUntil(e.target.value as MomentPreset | 'custom')}>
                            {data.presets.map((p) => (
                                <option key={p.key} value={p.key}>
                                    {t('agentMoments.option', { name: t(`agentMoments.presets.${p.key}`), when: shortTime(p.at, clock) })}
                                </option>
                            ))}
                            <option value="custom">{t('agentMoments.presets.custom')}</option>
                        </Select>
                    )}
                </Field>
                {until === 'custom' ? (
                    <Field label={t('agentMoments.dialog.at')} hint={t('agentMoments.dialog.atHint', { days: data.max_days })} error={errors.until}>
                        {(field) => <Input {...field} type="datetime-local" value={at} min={range.min} max={range.max} onChange={(e) => setAt(e.target.value)} />}
                    </Field>
                ) : null}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" disabled={!ready} loading={save.isPending}>
                    {t(saved ? 'agentMoments.dialog.update' : 'agentMoments.dialog.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}
