import { ChevronDown, Circle, CircleAlert, CircleCheck, LoaderCircle, Pencil } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { errorMessage } from '@/features/contacts/errors';
import { useInstallFromGallery } from '@/features/gallery/api';
import { useVariableExamples } from '@/features/templates/api';
import { readableExcerpt } from '@/features/templates/content';
import { WaBubble } from '@/features/templates/editor/MessageMock';
import { WA_WALLPAPER } from '@/features/templates/waColors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { usePrepareDates, type SendOutcome, type SendStep } from './usePrepareDates';
import type { OwnDate } from './whatsapp';

const isReady = (step: SendStep | undefined) => step?.step === 'sent' && step.ready;

/**
 * Preparar el WhatsApp de una fecha o de varias (0.85.0): muestra lo que se le manda a Meta y solo lo manda al confirmar. Con una se ve el
 * mensaje completo y se puede cambiar antes; con varias se quita la que no sirva y van una por una, con lo que pasó en cada fila.
 */
export function PrepareWhatsAppDialog({ dates, onClose }: { dates: OwnDate[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { steps, sending, send } = usePrepareDates();
    const [skipped, setSkipped] = useState<ReadonlySet<string>>(new Set());
    const [outcome, setOutcome] = useState<SendOutcome | null>(null);
    const one = dates.length === 1 ? dates[0] : undefined;
    const keyOf = (d: OwnDate) => d.whatsapp.template_key;
    const chosen = dates.filter((d) => !skipped.has(keyOf(d)));
    const left = chosen.filter((d) => steps[keyOf(d)]?.step !== 'sent');
    const done = chosen.length - left.length;
    const ready = chosen.filter((d) => isReady(steps[keyOf(d)])).length;
    const failed = left.filter((d) => steps[keyOf(d)]?.step === 'failed').length;
    const started = sending || outcome !== null;

    const run = async () => {
        setOutcome(null);
        const out = await send(left);
        const sent = done + out.sent;
        if (sent === chosen.length) {
            const waiting = sent - ready - out.ready;
            const said = one ? { of: one.whatsapp.mention_of } : { count: waiting > 0 ? waiting : sent };
            toast.success(t(`campaigns.dateWa.toast.${one ? 'one' : 'many'}${waiting > 0 ? 'Review' : 'Ready'}`, said), waiting > 0 ? t('campaigns.dateWa.toast.reviewHelp') : undefined);
            if (!out.closed) onClose();
        } else if (!out.closed) {
            setOutcome(out);
        } else if (one) {
            toast.error(t('campaigns.dateWa.toast.oneFailed', { of: one.whatsapp.mention_of }), out.errors[0]);
        } else {
            toast.info(t('campaigns.dateWa.toast.partial', { done: sent, total: chosen.length }), t('campaigns.dateWa.toast.partialHelp'));
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent dirty={false} className={one ? 'igr:max-w-md' : 'igr:max-w-lg'}>
                <DialogHeader>
                    <DialogTitle>{one ? t('campaigns.dateWa.dialog.titleOne', { of: one.whatsapp.mention_of }) : t('campaigns.dateWa.dialog.titleMany')}</DialogTitle>
                    <DialogDescription>{t(`campaigns.dateWa.dialog.${one ? 'helpOne' : 'helpMany'}`)}</DialogDescription>
                </DialogHeader>
                {one ? (
                    <div className="igr:space-y-3">
                        <DateMessage date={one} disabled={sending} />
                        <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.dateWa.dialog.meanwhileOne', { name: one.campaign.template_name })}</p>
                        {outcome?.errors[0] ? <Callout tone="danger">{outcome.errors[0]}</Callout> : null}
                    </div>
                ) : (
                    <div className="igr:space-y-2">
                        <ul className="igr:divide-y igr:border-y">
                            {(started ? chosen : dates).map((d) => (
                                <DateChoice
                                    key={keyOf(d)}
                                    date={d}
                                    checked={!skipped.has(keyOf(d))}
                                    step={started ? (steps[keyOf(d)] ?? 'waiting') : null}
                                    onChange={(on) => setSkipped((all) => new Set(on ? [...all].filter((k) => k !== keyOf(d)) : [...all, keyOf(d)]))}
                                />
                            ))}
                        </ul>
                        {started ? null : <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.dateWa.dialog.meanwhileMany')}</p>}
                    </div>
                )}
                <DialogFooter>
                    {one || !started ? null : (
                        <div className="igr:w-full igr:space-y-1.5 igr:pb-2" role="status">
                            <p className="igr:text-support igr:text-muted-foreground">
                                {outcome === null
                                    ? t('campaigns.dateWa.dialog.sending', { n: Math.min(done + failed + 1, chosen.length), total: chosen.length })
                                    : t(`campaigns.dateWa.dialog.${outcome.stopped ? 'stopped' : 'partial'}`, { done, total: chosen.length })}
                            </p>
                            {sending ? <Progress value={(done + failed) / chosen.length} label={t('campaigns.dateWa.dialog.progress')} /> : null}
                        </div>
                    )}
                    <Button variant={sending && !one ? 'outline' : 'ghost'} onClick={onClose}>
                        {sending && !one ? t('campaigns.dateWa.dialog.stop') : started ? t('common.close') : t('common.cancel')}
                    </Button>
                    <Button loading={sending} disabled={left.length === 0} onClick={() => void run()}>
                        {one
                            ? t(`campaigns.dateWa.dialog.${outcome ? 'retryOne' : 'sendOne'}`)
                            : outcome
                              ? t('campaigns.dateWa.dialog.retryMany', { count: left.length })
                              : t('campaigns.dateWa.dialog.sendMany', { count: chosen.length })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** El texto con los datos de ejemplo, como lo va a leer el cliente. */
function useReadable(date: OwnDate): string {
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    return readableExcerpt(date.whatsapp.message?.text, { business: workspace.name, examples });
}

/** El mensaje completo en el chat, con «Cambiar el texto antes»: lo deja en Plantillas sin mandarlo a Meta y lo abre. */
function DateMessage({ date, disabled }: { date: OwnDate; disabled: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const install = useInstallFromGallery(workspace.id);
    const body = useReadable(date);
    const { message, template_id: template, template_key: key } = date.whatsapp;
    const open = (id: string) => void navigate(`/w/${workspace.id}/plantillas/${id}`);
    const edit = () => (template ? open(template) : install.mutate({ key, submit: false }, { onSuccess: (tpl) => open(tpl.id), onError: (e) => toast.error(errorMessage(e, t)) }));
    return (
        <div>
            <div className={cn('igr:flex igr:flex-col igr:rounded-lg igr:p-3', WA_WALLPAPER)}>
                <WaBubble body={body} footer={message?.footer ?? null} buttons={(message?.buttons ?? []).map((b) => ({ text: b.text, url: b.type === 'URL', call: b.type === 'VOICE_CALL' }))} />
            </div>
            <Button size="sm" variant="ghost" className="igr:mt-1.5 igr:-ml-2.5" loading={install.isPending} disabled={disabled} onClick={edit}>
                <Pencil />
                {t('campaigns.dateWa.dialog.edit')}
            </Button>
        </div>
    );
}

const STEP_LOOK = {
    waiting: { Icon: Circle, look: 'igr:text-muted-foreground' },
    sending: { Icon: LoaderCircle, look: 'igr:animate-spin igr:text-primary' },
    sent: { Icon: CircleCheck, look: 'igr:text-success-icon' },
    failed: { Icon: CircleAlert, look: 'igr:text-destructive-icon' },
};

/** Una fecha de la lista: si va o no, su mensaje y, al enviarlos, en qué quedó. */
function DateChoice({ date, checked, step, onChange }: { date: OwnDate; checked: boolean; step: SendStep | 'waiting' | null; onChange: (on: boolean) => void }) {
    const { t } = useTranslation();
    const id = useId();
    const [open, setOpen] = useState(false);
    const body = useReadable(date);
    const { name, mention_of: of } = date.whatsapp;
    if (step === null) {
        return (
            <li className="igr:py-1">
                <div className="igr:flex igr:items-center igr:gap-3">
                    <Checkbox id={id} checked={checked} onChange={(e) => onChange(e.target.checked)} />
                    <label htmlFor={id} className="igr:min-w-0 igr:flex-1 igr:cursor-pointer igr:py-1.5 igr:text-support igr:font-medium igr:pointer-coarse:py-2.5">
                        {name}
                    </label>
                    <Button size="sm" variant="ghost" className="igr:text-muted-foreground" aria-expanded={open} aria-controls={`${id}-text`} aria-label={t('campaigns.dateWa.dialog.readNamed', { of })} onClick={() => setOpen(!open)}>
                        {t('campaigns.dateWa.dialog.read')}
                        <ChevronDown className={cn('igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
                    </Button>
                </div>
                <p id={`${id}-text`} hidden={!open} className="igr:pr-2 igr:pb-2 igr:pl-7 igr:text-support igr:whitespace-pre-wrap igr:text-muted-foreground">
                    {body}
                </p>
            </li>
        );
    }
    const now = step === 'waiting' ? null : step;
    const { Icon, look } = STEP_LOOK[now?.step ?? 'waiting'];
    return (
        <li className="igr:flex igr:items-start igr:gap-3 igr:py-2.5 igr:text-support">
            <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', look)} aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:font-medium">{name}</p>
                {now?.step === 'failed' ? <p className="igr:text-destructive">{now.error}</p> : null}
            </div>
            {now?.step === 'sent' ? <span className="igr:text-muted-foreground">{t(`campaigns.dateWa.dialog.${now.ready ? 'ready' : 'sent'}`)}</span> : null}
        </li>
    );
}
