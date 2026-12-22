import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { Pipeline, Stage } from './types';

/** Las etapas abiertas de un embudo: a una cerrada se llega ganando o perdiendo el lead, no al entrar. */
export const openStages = (pipeline: Pipeline | undefined): Stage[] => (pipeline?.stages ?? []).filter((s) => s.kind === 'open');

/** El embudo y la etapa por la que entra (0.78.0). Al cambiar de embudo vuelve a la primera etapa. */
export function FunnelFields({
    id,
    pipelines,
    pipeline,
    stage,
    onChange,
}: {
    id: string;
    pipelines: Pipeline[];
    pipeline: string;
    stage: string;
    onChange: (pipeline: string, stage: string) => void;
}) {
    const { t } = useTranslation();
    const stages = openStages(pipelines.find((p) => p.id === pipeline));
    return (
        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-pipeline`}>{t('leads.funnel.pipeline')}</Label>
                <Select id={`${id}-pipeline`} value={pipeline} onChange={(e) => onChange(e.target.value, openStages(pipelines.find((p) => p.id === e.target.value))[0]?.key ?? '')}>
                    {pipelines.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.name}
                        </option>
                    ))}
                </Select>
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-stage`}>{t('leads.funnel.stage')}</Label>
                <Select id={`${id}-stage`} value={stage} onChange={(e) => onChange(pipeline, e.target.value)}>
                    {stages.map((s) => (
                        <option key={s.key} value={s.key}>
                            {s.label}
                        </option>
                    ))}
                </Select>
            </div>
        </div>
    );
}

/** «Pasar a otro embudo» desde la ficha: a cuál y en qué etapa llega. */
export function MoveFunnelDialog({ pipelines, loading, onCancel, onConfirm }: { pipelines: Pipeline[]; loading: boolean; onCancel: () => void; onConfirm: (pipeline: Pipeline, stage: string) => void }) {
    const { t } = useTranslation();
    const [to, setTo] = useState({ pipeline: pipelines[0]?.id ?? '', stage: openStages(pipelines[0])[0]?.key ?? '' });
    const chosen = pipelines.find((p) => p.id === to.pipeline);
    return (
        <Dialog open onOpenChange={(open) => (!open ? onCancel() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('leads.funnel.title')}</DialogTitle>
                    <DialogDescription>{t('leads.funnel.help')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (chosen) onConfirm(chosen, to.stage);
                    }}
                >
                    <FunnelFields id="move-funnel" pipelines={pipelines} pipeline={to.pipeline} stage={to.stage} onChange={(pipeline, stage) => setTo({ pipeline, stage })} />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onCancel}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={loading} disabled={!chosen || to.stage === ''}>
                            {t('leads.funnel.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
