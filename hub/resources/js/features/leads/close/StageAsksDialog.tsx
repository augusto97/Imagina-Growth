import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useAskSettings, useSaveAsks } from './api';
import { askState, type AskState, withAsk } from './asks';
import type { AskSettings, StageAsk } from './types';

const STATES: readonly AskState[] = ['off', 'maybe', 'must'];

/** Qué datos pide una etapa (0.92.0), desde los ajustes y desde el menú de su columna en el tablero. */
export function StageAsksDialog({ pipeline, stage, onClose }: { pipeline: string; stage: { key: string; label: string }; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useAskSettings(workspace.id);
    const asks = settings.data?.pipelines.find((p) => p.id === pipeline)?.stages.find((s) => s.key === stage.key)?.asks;
    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('leadClose.stages.dialogTitle', { stage: stage.label })}</DialogTitle>
                    <DialogDescription>{t('leadClose.stages.dialogHelp')}</DialogDescription>
                </DialogHeader>
                {blockedByError(settings) ? (
                    <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />
                ) : settings.data === undefined ? (
                    <Skeleton className="igr:h-72" />
                ) : (
                    <Editor settings={settings.data} pipeline={pipeline} stage={stage} saved={asks ?? []} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function Editor({ settings, pipeline, stage, saved, onClose }: { settings: AskSettings; pipeline: string; stage: { key: string; label: string }; saved: StageAsk[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAsks(workspace.id);
    const [asks, setAsks] = useState(saved);
    const id = useId();
    const order = settings.fields.map((f) => f.key);
    const full = asks.length >= settings.max;
    const groups = [
        { title: null, fields: settings.fields.filter((f) => !f.custom) },
        { title: t('leadClose.stages.own'), fields: settings.fields.filter((f) => f.custom) },
    ].filter((g) => g.fields.length > 0);
    const [over, setOver] = useState(false);
    const pick = (field: string, state: AskState) => {
        const blocked = state !== 'off' && askState(asks, field) === 'off' && full;
        setOver(blocked);
        if (!blocked) setAsks(withAsk(asks, field, state, order));
    };
    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                save.mutate(
                    { pipeline, stages: { [stage.key]: asks } },
                    {
                        onSuccess: () => {
                            toast.success(t(asks.length > 0 ? 'leadClose.stages.saved' : 'leadClose.stages.savedNone', { stage: stage.label }));
                            onClose();
                        },
                    },
                );
            }}
        >
            {groups.map((g) => (
                <div key={g.title ?? 'app'}>
                    {g.title ? <p className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{g.title}</p> : null}
                    <ul className="igr:divide-y">
                        {g.fields.map((f) => (
                            <li key={f.key} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-1.5 igr:py-2">
                                <span className="igr:min-w-0 igr:text-support igr:font-medium">{f.label}</span>
                                <SegmentedControl
                                    size="sm"
                                    label={t('leadClose.stages.state', { field: f.label })}
                                    value={askState(asks, f.key)}
                                    onChange={(state) => pick(f.key, state)}
                                    options={STATES.map((s) => ({ value: s, label: t(`leadClose.stages.states.${s}`) }))}
                                />
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
            <div aria-live="polite">{over ? <p className="igr:text-caption igr:text-warning">{t('leadClose.stages.tooMany', { max: settings.max })}</p> : null}</div>
            <FieldError id={`${id}-error`} message={save.isError ? errorMessage(save.error, t) : undefined} />
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending}>
                    {t('common.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}
