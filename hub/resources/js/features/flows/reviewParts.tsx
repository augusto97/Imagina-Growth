import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useFlowOptions } from './api';
import { eventLabel, triggerText } from './catalog';
import type { Goal, ReentryPolicy, Trigger } from './types';
import { watchEnds } from './watchText';

/*
 * Las piezas de «antes de activar» (0.84.0): las usan la hoja de la biblioteca (LibraryPreviewSheet.tsx) y «Revisar y activar» de
 * una automatización que ya existe (ActivateSheet.tsx).
 */

/** Cuándo empieza, cuándo termina y cada cuánto se repite. */
export function WhenFacts({ trigger, goal, reentry }: { trigger: Trigger | null | undefined; goal: Goal | null | undefined; reentry: ReentryPolicy | null | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useFlowOptions(workspace.id);
    const facts = [
        trigger ? { label: t('flows.library.previewSheet.starts'), value: triggerText(t, trigger, options.data) } : null,
        { label: t('flows.library.previewSheet.ends'), value: endsText(t, trigger, goal) },
        reentry ? { label: t('flows.library.previewSheet.repeat'), value: reentryText(t, reentry) } : null,
    ].filter((f) => f !== null);
    return (
        <dl className="igr:grid igr:grid-cols-[auto_minmax(0,1fr)] igr:gap-x-4 igr:gap-y-1.5">
            {facts.map((f) => (
                <div key={f.label} className="igr:contents">
                    <dt className="igr:text-muted-foreground">{f.label}</dt>
                    <dd>{f.value}</dd>
                </div>
            ))}
        </dl>
    );
}

export function SheetSection({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-2.5">
            <h3 className="igr:text-body igr:font-semibold">{title}</h3>
            {children}
        </section>
    );
}

/** La que empieza porque algo no pasa (0.93.0) también termina apenas eso pasa. */
function endsText(t: ReturnType<typeof useTranslation>['t'], trigger: Trigger | null | undefined, goal: Goal | null | undefined): string {
    const event = goal ? eventLabel(t, goal.event) : '';
    if (trigger?.type === 'watch') return watchEnds(t, trigger, goal, event);
    return goal ? t('flows.library.previewSheet.goal', { event }) : t('flows.library.previewSheet.noGoal');
}

function reentryText(t: ReturnType<typeof useTranslation>['t'], policy: ReentryPolicy): string {
    if (policy.mode === 'every_days') {
        return t('flows.library.previewSheet.every', { count: policy.days ?? 30 });
    }
    return t(`flows.library.previewSheet.${policy.mode}`);
}
