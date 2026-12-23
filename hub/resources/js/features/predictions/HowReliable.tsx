import { useTranslation } from 'react-i18next';
import { StatusDot } from '@/components/ui/badge';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type ModelRun, reliabilityFacts } from './api';
import { localValues } from './summary';

const TONE = { high: 'success', medium: 'info', low: 'warning' } as const;

/** Qué tan confiable es una predicción, en una línea: cuánto acertó al probarla con lo que ya pasó, o que es un estimado. */
export function HowReliable({ run, className }: { run: ModelRun | undefined; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!run) return null;
    const facts = reliabilityFacts(run);
    const level = run.status === 'completed' ? run.reliability : null;
    const text = facts ? t(`predictions.facts.${facts.key}`, localValues(facts.values, workspace)) : run.status === 'heuristic' ? t('predictions.heuristicHelp') : null;
    if (level === null && text === null) return null;
    return (
        <p className={cn('igr:flex igr:gap-2 igr:text-caption igr:text-muted-foreground', className)}>
            <span className="igr:flex igr:h-4 igr:items-center">
                <StatusDot tone={level ? TONE[level] : 'muted'} />
            </span>
            <span className="igr:min-w-0">
                {level ? <span className="igr:font-medium igr:text-foreground">{t(`predictions.reliability.${level}`)} </span> : null}
                {text}
            </span>
        </p>
    );
}
