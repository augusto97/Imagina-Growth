import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { usePendingSteps } from './api';
import type { PendingScreen, PendingStep } from './types';

/*
 * El paso pendiente de una estrategia prendida, dentro de su herramienta (0.20.0, investigación de competencia #15;
 * docs/diseno/enfoque-v3.md §2.3): arriba de Automatizaciones, Puntos, Reseñas, el estudio del agente… una línea por
 * estrategia con lo que le falta y el botón que lo resuelve. Cada pantalla lo monta con su clave de `NavItem`:
 *
 *     <StrategyPendingSteps screen="flows" />
 *
 * Qué falta lo calcula el hub con lo mismo que usa el catálogo (`App\Domain\Strategies\Queries\PendingSteps`): aquí no
 * hay reglas. Sin pasos pendientes (o sin permiso de ver estrategias) no pinta nada.
 */

/** Cuántos pasos se ven sin abrir «Ver más». */
export const VISIBLE_STEPS = 2;

export function StrategyPendingSteps({ screen, className }: { screen: PendingScreen; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = workspace.abilities.includes('viewDashboards');
    const query = usePendingSteps(workspace.id, screen, allowed);
    const [all, setAll] = useState(false);
    const steps = allowed ? (query.data?.data ?? []) : [];
    if (steps.length === 0) {
        return null;
    }
    const base = `/w/${workspace.id}`;
    const shown = all ? steps : steps.slice(0, VISIBLE_STEPS);
    const hidden = steps.length - shown.length;
    return (
        <section aria-label={t('strategySteps.pending.label')} className={className ?? 'igr:mb-6'}>
            <ul className="igr:space-y-2">
                {shown.map((step) => (
                    <li key={`${step.strategy}:${step.code}`}>
                        <StepRow step={step} base={base} />
                    </li>
                ))}
            </ul>
            {hidden > 0 || all ? (
                <Button variant="link" size="sm" className="igr:mt-1" onClick={() => setAll(!all)} aria-expanded={all}>
                    {all ? t('strategySteps.pending.less') : t('strategySteps.pending.more', { count: hidden })}
                </Button>
            ) : null}
        </section>
    );
}

/** Una línea: la estrategia, lo que le falta y el botón que lo resuelve (o, si no hay arreglo directo, la estrategia). */
function StepRow({ step, base }: { step: PendingStep; base: string }) {
    const { t } = useTranslation();
    const to = step.to !== null && step.action !== null ? `${base}/${step.to}` : `${base}/estrategias/${step.strategy}`;
    const label = step.to !== null && step.action !== null ? step.action : t('strategySteps.pending.see');
    return (
        <Callout
            tone={step.tone}
            className="igr:py-2.5"
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={to}>
                        {label}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            }
        >
            <span className="igr:font-medium igr:text-foreground">{step.name}:</span> {step.title}
        </Callout>
    );
}
