import type { TFunction } from 'i18next';
import { dateTimeFormat } from '@/lib/intlCache';
import { formatNumber, parseApiDate } from '@/lib/format';
import { SENDS } from './moments';
import { reasonText } from './testReasons';
import type { FlowAnalytics, FlowDetail, FlowOptions, FlowRunRow, FlowSummary } from './types';

/*
 * Lo que se lee de «Cuando algo no pasa» después de prenderla (0.93.0, docs/diseno/reglas-y-ritmo.md §2): cuántas veces actuó, cuántas ya no
 * hacía falta, por qué terminó antes con alguien y qué paso no se hizo.
 */

type Place = { locale: string; timezone: string };

/** «Ya no hacía falta: le respondieron a las 10:42»; si pasó otro día, con la fecha. Null si terminó por otra cosa. */
export function endedText(t: TFunction, run: FlowRunRow, { locale, timezone }: Place): string | null {
    const ended = run.watch?.ended;
    if (!ended) return null;
    if (ended.at === null) return t('flowsWaiting.run.ended', { what: ended.text });
    const day = dateTimeFormat(locale, { day: 'numeric', month: 'long', timeZone: timezone });
    const at = parseApiDate(ended.at);
    return day.format(at) === day.format(parseApiDate(run.started_at))
        ? t('flowsWaiting.run.endedAt', { what: ended.text, time: dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone: timezone }).format(at) })
        : t('flowsWaiting.run.endedOn', { what: ended.text, date: day.format(at) });
}

/** «No se hizo «Cerrar el chat»: Ana lo tomó mientras tanto», una por paso. */
export function undoneTexts(t: TFunction, run: FlowRunRow, step: (id: string) => string | null, options: FlowOptions | undefined): string[] {
    return (run.undone ?? []).map(({ node_id, reason, by }) => {
        const name = by === null ? undefined : options?.team?.find((p) => p.id === by)?.name;
        const said = reason === 'taken' && name !== undefined ? t('flowsWaiting.run.taken', { name }) : lower(reasonText(t, reason));
        const label = step(node_id);
        return label === null ? t('flowsWaiting.run.undoneStep', { reason: said }) : t('flowsWaiting.run.undone', { step: label, reason: said });
    });
}

/** Una frase que sigue a dos puntos empieza en minúscula, salvo una sigla («SMS…»). */
const lower = (text: string): string => (/^\p{Lu}{2}/u.test(text) ? text : text.charAt(0).toLocaleLowerCase() + text.slice(1));

/** «41 veces en los últimos 30 días · en 12 ya no hacía falta». Null si empieza por otra cosa o todavía no le ha tocado a nadie. */
export function timesText(t: TFunction, flow: Pick<FlowSummary, 'trigger' | 'stats'>, locale: string): string | null {
    const { entered, not_needed: spared = 0 } = flow.stats;
    if (flow.trigger.type !== 'watch' || !entered) return null;
    return [
        t('flowsWaiting.count.times', { count: entered, n: formatNumber(entered, locale) }),
        spared > 0 ? t('flowsWaiting.count.notNeeded', { count: spared, n: formatNumber(spared, locale) }) : null,
    ]
        .filter(Boolean)
        .join(' · ');
}

/** Este mes solo pasó, etiquetó o cerró chats: sus cifras no son de mensajes ni de ventas, son las personas a las que les tocó. */
export const actsQuietly = (flow: Pick<FlowSummary, 'trigger' | 'month'>): boolean =>
    flow.trigger.type === 'watch' && (flow.month?.entered ?? 0) > 0 && flow.month?.messages === 0 && flow.month.conversions === 0 && (flow.month.received ?? 0) === 0;

/** No le escribe a nadie ni tiene un objetivo: no hay qué medir con un grupo de control. */
export const worksInside = (flow: Pick<FlowSummary, 'trigger' | 'goal' | 'channels'>): boolean => flow.trigger.type === 'watch' && flow.goal === null && (flow.channels ?? []).length === 0;

/**
 * Sus resultados: la que no le escribe a nadie ni tiene un objetivo no vende, no recibe respuestas, no cuesta ni se compara con un grupo de
 * control. En lugar de ceros, cuántas veces le tocó a alguien. Si antes sí escribía y algo logró, se ve.
 */
export const quietResults = (flow: Pick<FlowDetail, 'trigger' | 'goal' | 'graph'>, s: FlowAnalytics['summary'] | undefined): boolean =>
    flow.trigger.type === 'watch' &&
    flow.goal === null &&
    !flow.graph.nodes.some((n) => n.type in SENDS) &&
    (s === undefined || (s.converted === 0 && !s.replied && Number(s.attributed_revenue) === 0));
