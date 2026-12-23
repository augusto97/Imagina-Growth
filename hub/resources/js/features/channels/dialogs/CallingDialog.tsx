import { CheckCircle2, CircleHelp, Clock, ShieldCheck, XCircle } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import type { ChannelAccount } from '../api';
import { type CallingData, type CallingForm, callingForm, canSave, changed, missingRequirements, type RequirementState, saveProblems, sortedRequirements, useCalling, useSaveCalling } from '../calling';

/*
 * «Llamadas de WhatsApp» de un número oficial (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1): los requisitos en
 * palabras, el horario en que entran, cómo suenan en la bandeja y los interruptores. Solo el dueño o un administrador.
 * Las llamadas no se graban ni se transcriben y la IA nunca contesta: no hay ajuste para eso. Se monta al abrirse.
 */

export default function CallingDialog({ account, onClose }: { account: ChannelAccount | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCalling(workspace.id, account?.id ?? null);
    const data = query.data?.data;

    return (
        <Dialog open={account !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('channels.calling.title', { name: account?.display_name ?? '' })}</DialogTitle>
                    <DialogDescription>{t('channels.calling.description')}</DialogDescription>
                </DialogHeader>
                {query.isPending ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-24" />
                        <Skeleton className="igr:h-20" />
                    </div>
                ) : blockedByError(query) || !data || !account ? (
                    <Callout tone="danger" title={t('channels.calling.loadFailed')}>
                        {isApiError(query.error) ? (query.error.fieldErrors.account ?? query.error.message) : null}
                    </Callout>
                ) : (
                    <CallingSettings key={account.id} account={account} data={data} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

const STATE_ICON = { ok: CheckCircle2, missing: XCircle, unknown: CircleHelp } as const;
const STATE_TONE: Record<RequirementState, string> = { ok: 'igr:text-success', missing: 'igr:text-destructive', unknown: 'igr:text-muted-foreground' };

function CallingSettings({ account, data, onClose }: { account: ChannelAccount; data: CallingData; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveCalling(workspace.id, account.id);
    const [form, setForm] = useState<CallingForm>(() => callingForm(data));
    const missing = missingRequirements(data);
    const blocked = !canSave(data, form);
    const problems = saveProblems(save.error);
    const set = (patch: Partial<CallingForm>) => setForm((f) => ({ ...f, ...patch }));

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (blocked) return;
        if (!changed(data, form)) {
            onClose();
            return;
        }
        save.mutate(form, {
            onSuccess: (res) => {
                toast.success(res.data.enabled ? t('channels.calling.savedOn') : t('channels.calling.savedOff'));
                onClose();
            },
        });
    };

    return (
        <form onSubmit={submit} className="igr:space-y-4" noValidate>
            {data.meta_error ? (
                <Callout tone="warning" title={t('channels.calling.metaUnread')}>
                    {data.meta_error}
                </Callout>
            ) : null}
            {data.last_error ? (
                <Callout tone="warning" title={t('channels.calling.lastError')}>
                    {data.last_error.message}
                </Callout>
            ) : null}

            <section className="igr:space-y-2" aria-labelledby="calling-requirements">
                <h3 id="calling-requirements" className="igr:text-support igr:font-semibold">
                    {t('channels.calling.requirements')}
                </h3>
                <ul className="igr:space-y-1.5">
                    {sortedRequirements(data).map((r) => {
                        const Icon = STATE_ICON[r.state];
                        return (
                            <li key={r.key} className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                                <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', STATE_TONE[r.state])} aria-hidden />
                                <span>
                                    <span className="igr:sr-only">{t(`channels.calling.state.${r.state}`)}: </span>
                                    {r.text}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            </section>

            <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted igr:p-3 igr:text-support">
                <p className="igr:flex igr:items-start igr:gap-2">
                    <Clock className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span>
                        {data.hours.text ? t('channels.calling.hours', { hours: data.hours.text }) : t('channels.calling.noHours')}
                        {data.hours.closed_on_holidays && data.hours.holidays > 0 ? ` ${t('channels.calling.holidays', { count: data.hours.holidays })}` : ''}
                    </span>
                </p>
                <p className="igr:text-muted-foreground">{t('channels.calling.ring', { assignee: data.ring.assignee_seconds, timeout: data.ring.timeout_seconds })}</p>
            </div>

            <div className="igr:space-y-3">
                <Switch
                    checked={form.enabled}
                    onCheckedChange={(enabled) => set({ enabled })}
                    disabled={!data.enabled && missing.length > 0}
                    label={t('channels.calling.enabled')}
                    description={!data.enabled && missing.length > 0 ? t('channels.calling.enabledBlocked') : t('channels.calling.enabledHelp')}
                />
                {form.enabled ? (
                    <>
                        <Switch checked={form.show_icon} onCheckedChange={(show_icon) => set({ show_icon })} label={t('channels.calling.showIcon')} description={t('channels.calling.showIconHelp')} />
                        <Switch
                            checked={form.callback_permission}
                            onCheckedChange={(callback_permission) => set({ callback_permission })}
                            label={t('channels.calling.callback')}
                            description={t('channels.calling.callbackHelp')}
                        />
                    </>
                ) : null}
            </div>

            <p className="igr:flex igr:items-start igr:gap-2 igr:text-caption igr:text-muted-foreground">
                <ShieldCheck className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                {t('channels.calling.privacy')}
            </p>

            {problems && (problems.requirements.length > 0 || problems.meta || problems.account) ? (
                <Callout tone="danger" title={t('channels.calling.saveFailed')}>
                    {problems.account ?? problems.meta}
                    {problems.requirements.length > 0 ? (
                        <ul className="igr:list-disc igr:pl-4">
                            {problems.requirements.map((text) => (
                                <li key={text}>{text}</li>
                            ))}
                        </ul>
                    ) : null}
                </Callout>
            ) : null}

            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending} disabled={blocked}>
                    {t('channels.calling.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}
