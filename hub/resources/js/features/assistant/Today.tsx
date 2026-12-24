import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { WHOLE_LIST } from '@/features/brief/api';
import { PointButton, PointRow } from '@/features/brief/PointRow';
import type { BriefPoint } from '@/features/brief/types';
import type { AssistantStep } from './api';

/*
 * «Para hoy» dentro de «Pregúntale a la IA» (0.89.0, docs/diseno/se-mantiene-solo.md §2.1): los mismos puntos del Inicio y del resumen de la
 * mañana, con los mismos botones. Abrir uno cierra el panel: el arreglo se abre encima del Inicio.
 */

/** Al abrir el panel, antes de que la persona pregunte: lo de hoy que todavía no ha visto. */
export function TodayFirst({ points, more, base, onOpen }: { points: BriefPoint[]; more: number; base: string; onOpen: () => void }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading as="h3" className="igr:pb-3 igr:sm:pb-3" title={t('brief.title')} />
            <ul aria-label={t('brief.title')} className={CARD_ROWS}>
                {points.map((point, i) => (
                    <PointRow key={point.key} point={point} base={base} lead={i === 0} onOpen={onOpen} />
                ))}
            </ul>
            {more > 0 ? (
                <div className="igr:border-t igr:px-2 igr:py-1.5">
                    <Button asChild variant="ghost" size="sm" className="igr:w-full igr:text-muted-foreground">
                        <Link to={`${base}#${WHOLE_LIST}`} onClick={onOpen}>
                            {t('brief.more', { count: more })}
                        </Link>
                    </Button>
                </div>
            ) : null}
        </Card>
    );
}

/** La respuesta a «¿Qué hago hoy?»: cada punto con por qué importa y su botón. Van numerados: se puede seguir con «¿y el segundo?». */
export function TodayAnswer({ steps, base, onOpen }: { steps: AssistantStep[]; base: string; onOpen: () => void }) {
    const { t } = useTranslation();
    const id = useId();
    const lead = steps.findIndex((s) => s.path !== null);
    if (steps.length === 0) return null;
    return (
        <ol aria-label={t('brief.title')} className="igr:divide-y">
            {steps.map((step, i) => (
                <li key={`${i}-${step.text}`} className="igr:flex igr:items-start igr:gap-2.5 igr:py-3 igr:first:pt-1 igr:last:pb-0">
                    <span className="igr:mt-px igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-medium igr:text-brand-soft-foreground">
                        {i + 1}
                    </span>
                    <div className="igr:min-w-0 igr:flex-1 igr:text-support">
                        <p id={`${id}-${i}`} className="igr:font-medium igr:text-pretty igr:break-words igr:text-foreground">
                            {step.text}
                        </p>
                        {step.why ? <p className="igr:mt-0.5 igr:break-words igr:text-muted-foreground">{step.why}</p> : null}
                        {step.path !== null && step.action ? (
                            <PointButton base={base} path={step.path} title={step.text} describedBy={`${id}-${i}`} action={step.action} lead={i === lead} onOpen={onOpen} className="igr:mt-2" />
                        ) : null}
                    </div>
                </li>
            ))}
        </ol>
    );
}
