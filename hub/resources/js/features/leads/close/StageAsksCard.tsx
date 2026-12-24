import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useAskSettings, useSaveAsks } from './api';
import { listOf } from './asks';
import { StageAsksDialog } from './StageAsksDialog';
import type { AskPipeline, AskSettings, StageAsk } from './types';

/**
 * Los datos que pide cada etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3): apagados de fábrica. La app propone un juego según el negocio y se prende
 * con un toque, con «Deshacer».
 */
export function StageAsksCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useAskSettings(workspace.id);
    return (
        <Card id="datos-por-etapa">
            <CardHeader>
                <CardTitle>{t('leadClose.stages.title')}</CardTitle>
                <CardDescription>{t('leadClose.stages.help')}</CardDescription>
            </CardHeader>
            <CardContent>
                {blockedByError(settings) ? (
                    <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />
                ) : settings.data === undefined ? (
                    <Skeleton className="igr:h-40" />
                ) : (
                    <Stages settings={settings.data} />
                )}
            </CardContent>
        </Card>
    );
}

function Stages({ settings }: { settings: AskSettings }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAsks(workspace.id);
    const [picked, setPicked] = useState<string | null>(null);
    const [editing, setEditing] = useState<{ key: string; label: string } | null>(null);
    const pipeline = settings.pipelines.find((p) => p.id === picked) ?? settings.pipelines[0];
    if (!pipeline) return null;
    const label = (field: string) => settings.fields.find((f) => f.key === field)?.label ?? null;
    const line = (asks: StageAsk[]) => {
        const names = asks.flatMap((a) => {
            const name = label(a.field);
            return name === null ? [] : [a.must ? name : t('leadClose.stages.maybe', { field: name })];
        });
        return names.length > 0 ? listOf(names, workspace.locale) : null;
    };
    const stages = pipeline.stages.filter((s) => s.kind !== 'lost');
    const asked = stages.some((s) => s.asks.length > 0);
    const suggested = stages.flatMap((s) => {
        const list = line(pipeline.suggested[s.key] ?? []);
        return list === null ? [] : [{ key: s.key, label: s.label, list }];
    });
    const use = (p: AskPipeline) => {
        const before = Object.fromEntries(Object.keys(p.suggested).map((key) => [key, p.stages.find((s) => s.key === key)?.asks ?? []]));
        const back = () =>
            void save.mutateAsync({ pipeline: p.id, stages: before }).then(
                () => toast.success(t('leadClose.stages.undone')),
                (e: unknown) => toast.error(errorMessage(e, t)),
            );
        void save.mutateAsync({ pipeline: p.id, stages: p.suggested }).then(
            () => toast.undo(t('leadClose.stages.suggestDone'), t('leadClose.stages.undo'), back),
            (e: unknown) => toast.error(errorMessage(e, t)),
        );
    };
    return (
        <div className="igr:space-y-4">
            {settings.pipelines.length > 1 ? (
                <div className="igr:max-w-xs igr:space-y-1.5">
                    <Label htmlFor="asks-pipeline">{t('leadClose.stages.pipeline')}</Label>
                    <Select id="asks-pipeline" value={pipeline.id} onChange={(e) => setPicked(e.target.value)}>
                        {settings.pipelines.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                            </option>
                        ))}
                    </Select>
                </div>
            ) : null}
            {!asked && settings.can_manage && suggested.length > 0 ? (
                <Callout
                    tone="brand"
                    title={t('leadClose.stages.suggestTitle')}
                    action={
                        <Button size="sm" loading={save.isPending} onClick={() => use(pipeline)}>
                            {t('leadClose.stages.suggestUse')}
                        </Button>
                    }
                >
                    <ul className="igr:space-y-0.5">
                        {suggested.map((s) => (
                            <li key={s.key}>{t('leadClose.stages.suggestLine', { stage: s.label, list: s.list })}</li>
                        ))}
                    </ul>
                </Callout>
            ) : null}
            <ul className="igr:divide-y">
                {stages.map((s) => {
                    const list = line(s.asks);
                    return (
                        <li key={s.key} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-2.5">
                            <span className="igr:min-w-0 igr:text-support">
                                <span className="igr:block igr:font-medium">{s.label}</span>
                                <span className={cn('igr:block', list === null && 'igr:text-muted-foreground')}>{list ?? t('leadClose.stages.none')}</span>
                            </span>
                            {settings.can_manage ? (
                                <Button variant="outline" size="sm" aria-haspopup="dialog" aria-label={t('leadClose.stages.changeFor', { stage: s.label })} onClick={() => setEditing({ key: s.key, label: s.label })}>
                                    {t('leadClose.stages.change')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {!settings.can_manage ? <p className="igr:text-caption igr:text-muted-foreground">{t('leadClose.stages.readOnly')}</p> : null}
            {editing ? <StageAsksDialog key={editing.key} pipeline={pipeline.id} stage={editing} onClose={() => setEditing(null)} /> : null}
        </div>
    );
}
