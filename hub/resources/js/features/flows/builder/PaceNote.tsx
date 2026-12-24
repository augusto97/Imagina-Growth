import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { paceProblem } from '../quiet';
import type { FlowOptions, Graph, GraphNode, Trigger } from '../types';

/** Un mensaje que no va a salir cuando dice el recorrido (0.93.0): se dice al armarlo, con lo que se puede cambiar. */
export function PaceNote({ node, graph, trigger, options }: { node: GraphNode; graph: Graph | undefined; trigger: Trigger | undefined; options: FlowOptions }) {
    const { t } = useTranslation();
    const problem = paceProblem(node, graph, trigger, options);
    if (problem === null) return null;
    return (
        <Callout tone="warning" title={t(problem === 'promo' ? 'flowsWaiting.warn.promoTitle' : 'flowsWaiting.warn.windowTitle')}>
            {problem === 'window' ? t('flowsWaiting.warn.window') : t('flowsWaiting.warn.promo', { hours: options.chat?.promo_waits ?? 12 })}
            {/* Solo un envío con plantilla puede ser de utilidad; lo que escribe la IA siempre es promoción. */}
            {problem === 'promo' && node.config.kind !== undefined ? ` ${t('flowsWaiting.warn.promoFix')}` : null}
        </Callout>
    );
}
