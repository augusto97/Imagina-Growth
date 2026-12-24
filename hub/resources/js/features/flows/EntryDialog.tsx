import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FxNote } from '@/components/ui/fx-note';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { fetchFlowEntry, useFlowStatus } from './api';
import { isStale } from './entryRules';
import type { FlowDetail, FlowEntry } from './types';

/** Lo que eligió la persona: `waiting` con quienes quedaron a medias en la pausa y `only_new` con quienes ya cumplen la cifra. */
export interface EntryChoice {
    waiting?: 'finish';
    only_new?: boolean;
}

/**
 * Antes de activar (0.78.0): cuántas personas quedaron esperando en la pausa y cuántas ya cumplen la cifra y entrarían de
 * una vez, con lo que costaría. En «Cuando algo no pasa» (0.93.0), cuántos ya están así. Propone lo que no manda mensajes de más; la
 * persona decide.
 */
export function EntryDialog({ entry, title, confirmLabel, loading, onConfirm, onClose }: { entry: FlowEntry; title: string; confirmLabel: string; loading: boolean; onConfirm: (choice: EntryChoice) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { waiting } = entry;
    const [stale] = useState(() => isStale(entry));
    const [finish, setFinish] = useState(stale);
    const [onlyNew, setOnlyNew] = useState(true);

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{t('flows.entry.help')}</DialogDescription>
                </DialogHeader>
                <EntryQuestions entry={entry} finish={finish} onlyNew={onlyNew} onFinish={setFinish} onOnlyNew={setOnlyNew} />
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        loading={loading}
                        onClick={() => onConfirm({ ...(waiting && finish ? { waiting: 'finish' as const } : {}), ...(asksWho(entry) ? { only_new: onlyNew } : {}) })}
                    >
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** ¿Hay quienes ya cumplen y hay que elegir si entran? */
export function asksWho(entry: FlowEntry): boolean {
    return entry.threshold !== null || (entry.watch ?? null) !== null;
}

/** A quién le escribiría ya: quienes quedaron a medias en la pausa y quienes ya cumplen la cifra, con lo que costaría. */
export function EntryQuestions({ entry, finish, onlyNew, onFinish, onOnlyNew }: { entry: FlowEntry; finish: boolean; onlyNew: boolean; onFinish: (finish: boolean) => void; onOnlyNew: (onlyNew: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { waiting, threshold, watch } = entry;
    const n = (value: number) => formatNumber(value, workspace.locale);
    const cost = threshold?.whatsapp_cost ?? null;
    const inLocal = cost !== null && cost.local !== null && cost.currency !== 'USD';
    const amount = cost === null ? '' : inLocal ? formatMoney(cost.local, cost.currency, workspace.locale) : formatMoney(cost.usd, 'USD', workspace.locale);

    return (
        <>
            {waiting ? (
                <fieldset className="igr:space-y-2">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">
                        {waiting.since
                            ? t('flows.entry.waitingSince', { count: waiting.people, n: n(waiting.people), date: formatDate(waiting.since, workspace.locale, workspace.timezone) })
                            : t('flows.entry.waiting', { count: waiting.people, n: n(waiting.people) })}
                    </legend>
                    <ChoiceCard name="entry-waiting" value="finish" size="sm" checked={finish} onChange={() => onFinish(true)} title={t('flows.entry.finish')} description={t('flows.entry.finishHelp')} />
                    <ChoiceCard name="entry-waiting" value="continue" size="sm" checked={!finish} onChange={() => onFinish(false)} title={t('flows.entry.continue')} description={t('flows.entry.continueHelp')} />
                </fieldset>
            ) : null}
            {threshold ? (
                <fieldset className="igr:space-y-2">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('flows.entry.already', { count: threshold.people, n: n(threshold.people) })}</legend>
                    <ChoiceCard name="entry-threshold" value="new" size="sm" checked={onlyNew} onChange={() => onOnlyNew(true)} title={t('flows.entry.onlyNew')} description={t('flows.entry.onlyNewHelp')} />
                    <ChoiceCard
                        name="entry-threshold"
                        value="all"
                        size="sm"
                        checked={!onlyNew}
                        onChange={() => onOnlyNew(false)}
                        title={t('flows.entry.all')}
                        description={
                            <>
                                {t('flows.entry.allHelp', { count: threshold.people, n: n(threshold.people) })}
                                {cost !== null && threshold.whatsapp > 0 ? ` ${t('flows.entry.allCost', { count: threshold.whatsapp, n: n(threshold.whatsapp), amount })}` : ''}
                                {inLocal && threshold.whatsapp > 0 ? <FxNote meta={cost.fx} locale={workspace.locale} as="span" className="igr:mt-1 igr:block" /> : null}
                            </>
                        }
                    />
                </fieldset>
            ) : null}
            {watch ? (
                <fieldset className="igr:space-y-2">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('flows.entry.watching', { count: watch.already, n: n(watch.already) })}</legend>
                    <ChoiceCard name="entry-watch" value="new" size="sm" checked={onlyNew} onChange={() => onOnlyNew(true)} title={t('flows.entry.watchNew')} description={t('flows.entry.watchNewHelp')} />
                    <ChoiceCard name="entry-watch" value="all" size="sm" checked={!onlyNew} onChange={() => onOnlyNew(false)} title={t('flows.entry.watchAll')} description={t('flows.entry.watchAllHelp', { count: watch.already, n: n(watch.already) })} />
                </fieldset>
            ) : null}
        </>
    );
}

/** Activar desde cualquier pantalla: pregunta solo si hay gente esperando o que ya cumple la cifra; si no, activa de una. */
export function useActivateFlow(flowId: string, { onDone, onError }: { onDone: (flow: FlowDetail) => void; onError: (error: unknown) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const status = useFlowStatus(workspace.id, flowId);
    const [entry, setEntry] = useState<FlowEntry | null>(null);
    const [checking, setChecking] = useState(false);
    const activate = (choice: EntryChoice) =>
        status.mutate(
            { action: 'activate', ...choice },
            {
                onSuccess: (flow) => {
                    setEntry(null);
                    onDone(flow);
                },
                onError: (error) => {
                    setEntry(null);
                    onError(error);
                },
            },
        );
    const start = () => {
        setChecking(true);
        fetchFlowEntry(workspace.id, flowId)
            .then((found) => (found.waiting || asksWho(found) ? setEntry(found) : activate({})), onError)
            .finally(() => setChecking(false));
    };
    const dialog = entry ? <EntryDialog entry={entry} title={t('flows.entry.title')} confirmLabel={t('flows.builder.activate')} loading={status.isPending} onConfirm={activate} onClose={() => setEntry(null)} /> : null;

    return { start, pending: checking || status.isPending, dialog };
}
