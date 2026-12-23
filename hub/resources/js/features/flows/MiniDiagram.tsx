import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { CHANNEL_ICON, metaOf } from './catalog';
import { miniDiagram, type MiniStep } from './miniDiagram';
import type { FlowShape } from './types';

const CELL = 26;
const STEP_X = 44;
const STEP_Y = 30;
const PAD = 4;

/** Color de cada paso en la miniatura: el disparador, las esperas, la lógica y cada canal se distinguen de un vistazo. */
function toneOf(step: MiniStep): { box: string; icon: string } {
    const channel = step.channel ?? (step.type === 'send_whatsapp' ? 'whatsapp' : step.type === 'send_email' ? 'email' : step.type === 'send_sms' ? 'sms' : null);
    if (step.type === 'trigger') return { box: 'igr:fill-primary', icon: 'igr:text-primary-foreground' };
    if (channel === 'whatsapp') return { box: 'igr:fill-success-soft', icon: 'igr:text-success' };
    if (channel === 'email') return { box: 'igr:fill-info-soft', icon: 'igr:text-info' };
    if (channel === 'sms') return { box: 'igr:fill-primary/10', icon: 'igr:text-primary' };
    const category = metaOf(step.type).category;
    if (category === 'wait') return { box: 'igr:fill-warning-soft', icon: 'igr:text-warning' };
    if (category === 'logic') return { box: 'igr:fill-primary/10', icon: 'igr:text-primary' };
    return { box: 'igr:fill-muted-foreground/12', icon: 'igr:text-muted-foreground' };
}

/**
 * La miniatura del recorrido (0.61.0, biblioteca): los pasos de verdad, en el orden del tiempo de izquierda a derecha y
 * con las ramas abiertas hacia abajo, sin React Flow (la página de Automatizaciones no lo carga). Cada cuadro lleva el
 * ícono del paso; el nombre sale al pasar el mouse y, para el lector de pantalla, la cuenta de pasos.
 */
export function MiniDiagram({ shape, className }: { shape: FlowShape | null | undefined; className?: string }) {
    const { t } = useTranslation();
    const model = useMemo(() => miniDiagram(shape), [shape]);
    if (model === null) {
        return null;
    }
    const width = (model.levels - 1) * STEP_X + CELL + PAD * 2;
    const height = (model.lanes - 1) * STEP_Y + CELL + PAD * 2;
    const at = (s: MiniStep) => ({ x: PAD + s.level * STEP_X, y: PAD + s.lane * STEP_Y });
    return (
        <svg
            role="img"
            aria-label={t('flows.library.diagram', { count: model.steps.length - 1 })}
            viewBox={`0 0 ${width} ${height}`}
            width={width}
            height={height}
            className={cn('igr:h-auto igr:max-w-full', className)}
        >
            {model.links.map(({ from, to, branch }, i) => {
                const a = at(from);
                const b = at(to);
                const x1 = a.x + CELL;
                const y1 = a.y + CELL / 2;
                const x2 = b.x;
                const y2 = b.y + CELL / 2;
                // Una vuelta atrás (repetir una espera) se dibuja por arriba.
                const d =
                    to.level <= from.level
                        ? `M ${a.x + CELL / 2} ${a.y} C ${a.x + CELL / 2} ${a.y - 14}, ${b.x + CELL / 2} ${b.y - 14}, ${b.x + CELL / 2} ${b.y}`
                        : `M ${x1} ${y1} C ${x1 + (x2 - x1) / 2} ${y1}, ${x1 + (x2 - x1) / 2} ${y2}, ${x2} ${y2}`;
                return (
                    <path
                        key={i}
                        d={d}
                        fill="none"
                        strokeWidth={1.5}
                        strokeLinecap="round"
                        strokeDasharray={branch === 'failed' ? '3 3' : undefined}
                        className="igr:stroke-muted-foreground/35"
                    />
                );
            })}
            {model.steps.map((step) => {
                const { x, y } = at(step);
                const tone = toneOf(step);
                const Icon = step.channel ? (CHANNEL_ICON[step.channel] ?? metaOf(step.type).icon) : metaOf(step.type).icon;
                return (
                    <g key={step.id} data-step={step.type}>
                        <title>{t(`flows.nodes.${step.type}`, { defaultValue: step.type })}</title>
                        <rect x={x} y={y} width={CELL} height={CELL} rx={7} className={tone.box} />
                        <Icon x={x + 6} y={y + 6} width={CELL - 12} height={CELL - 12} strokeWidth={2.25} className={tone.icon} aria-hidden />
                    </g>
                );
            })}
        </svg>
    );
}
