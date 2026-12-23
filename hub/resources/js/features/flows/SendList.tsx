import { ChevronDown, Ticket } from 'lucide-react';
import { type ReactNode, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { metaOf } from './catalog';
import { channelsText, couponText, sendMoments, type SendMoment, whenText } from './moments';
import type { Graph, GraphNode } from './types';

interface Props {
    graph: Graph;
    /** El comienzo de cada mensaje, con las variables en palabras; null si todavía no tiene. */
    textOf: (node: GraphNode) => string | null;
    /** ¿Ese mensaje anuncia el cupón? */
    couponIn?: ((node: GraphNode) => boolean) | undefined;
    /** El mensaje completo, como le llega a la persona: la fila se abre. */
    detailOf?: ((node: GraphNode) => ReactNode) | undefined;
}

/** Los pasos en los que la IA escribe el mensaje cuando toca: no hay un texto que mostrar antes. */
const BY_AI = ['lead_followup', 'ai_reactivate'];

/**
 * «Qué va a salir» (0.84.0, revisiones M14 y U6): cada mensaje del recorrido con su momento, su canal y cómo empieza. Se ve antes de
 * activar una automatización, en la biblioteca, en el constructor y en el celular.
 */
export function SendList({ graph, ...props }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const moments = sendMoments(graph);
    const coupon = graph.nodes.find((n) => n.type === 'coupon');
    const gift = coupon ? couponText(t, coupon, workspace.currency, workspace.locale) : '';
    if (moments.length === 0) {
        return <p className="igr:text-support igr:text-muted-foreground">{t('flows.moments.none')}</p>;
    }
    return (
        <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:bg-muted/60">
            {moments.map((moment) => (
                <SendRow key={moment.sends[0]?.id} moment={moment} gift={gift} {...props} />
            ))}
        </ul>
    );
}

function SendRow({ moment, gift, textOf, couponIn, detailOf }: Omit<Props, 'graph'> & { moment: SendMoment; gift: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const id = useId();
    const type = moment.sends[0]?.type ?? '';
    const ai = BY_AI.includes(type);
    const Icon = metaOf(type).icon;
    const text = moment.sends.map(textOf).find((s) => s !== null) ?? null;
    const content = (
        <>
            <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', ai ? 'igr:text-ai' : 'igr:text-muted-foreground')} aria-hidden />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:text-support igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{whenText(t, moment.when)}</span>
                    {' · '}
                    {channelsText(t, moment.sends)}
                    {moment.choice ? ` · ${t('flows.moments.choice')}` : null}
                </span>
                <span className={cn('igr:mt-0.5 igr:block', text === null && !ai ? 'igr:text-warning' : 'igr:text-foreground', !open && 'igr:line-clamp-2')}>
                    {text ?? t(ai ? 'flows.moments.byAi' : 'flows.moments.noText')}
                </span>
                {couponIn && moment.sends.some(couponIn) ? (
                    <span className="igr:mt-1 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <Ticket className="igr:size-3.5" aria-hidden />
                        {t('flows.moments.withCoupon', { coupon: gift })}
                    </span>
                ) : null}
            </span>
        </>
    );
    if (!detailOf || ai) {
        return <li className="igr:flex igr:items-start igr:gap-3 igr:px-4 igr:py-3">{content}</li>;
    }
    return (
        <li>
            <button
                type="button"
                aria-expanded={open}
                aria-controls={open ? id : undefined}
                onClick={() => setOpen(!open)}
                className="igr:flex igr:w-full igr:items-start igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset"
            >
                {content}
                <ChevronDown className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
            </button>
            {open ? (
                <div id={id} className="igr:space-y-3 igr:px-4 igr:pb-4">
                    {moment.sends.map((node, i) => (
                        <div key={node.id}>
                            {i > 0 ? <p className="igr:mb-2 igr:text-caption igr:text-muted-foreground">{t('flows.moments.otherwise', { channel: channelsText(t, [node]) })}</p> : null}
                            {detailOf(node)}
                        </div>
                    ))}
                </div>
            ) : null}
        </li>
    );
}
