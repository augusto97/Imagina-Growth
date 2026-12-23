import type { CampaignDetail, CampaignReport, Uplift } from './types';

/* Los cálculos de la ficha de una campaña: el embudo, el mensaje que se muestra y lo que vendió de más, en palabras. */

/** Embudo de entrega: cada paso como proporción de los enviados. */
export function funnelSteps(report: CampaignReport, channel: CampaignDetail['channel']) {
    const d = report.delivery;
    const base = d.sent;
    const steps = [
        { key: 'sent', value: d.sent },
        { key: 'delivered', value: d.delivered },
        { key: channel === 'email' ? 'opened' : 'read', value: channel === 'email' ? d.opened : d.read },
        { key: 'clicked', value: d.clicked },
    ];
    return steps.map((s) => ({ ...s, ratio: base > 0 ? s.value / base : 0 }));
}

/** El paso a paso del embudo (0.61.0): qué parte del paso anterior llegó a este; null en el primero o sin base. */
export function stepConversion(steps: readonly { value: number }[], i: number): number | null {
    const prev = steps[i - 1];
    const cur = steps[i];
    if (!prev || !cur || prev.value <= 0) return null;
    return Math.min(1, cur.value / prev.value);
}

/** La plantilla que se ve en el reporte: la de la campaña o la de su primera variante. */
export function reportTemplate(campaign: Pick<CampaignDetail, 'template_id' | 'variants'>): string | null {
    return campaign.template_id ?? campaign.variants[0]?.template_id ?? null;
}

/**
 * La diferencia con el grupo de control en personas (0.84.0): «de cada 100 que la recibieron, compraron unas 2 más». Antes
 * decía «+2,1 pp (IC 95%: +0,4 pp a +3,8 pp)». Con menos de una de cada 100 se cuenta sobre 1.000. Si la diferencia puede ser
 * casualidad, no se da una cifra: se dice.
 */
export function upliftWords(u: Pick<Uplift, 'lift' | 'ci_low' | 'ci_high' | 'significant'>, locale: string): { key: 'upliftMore' | 'upliftLess' | 'upliftUnsure'; vars: Record<string, string> } {
    if (!u.significant || u.lift === 0) return { key: 'upliftUnsure', vars: {} };
    const base = Math.abs(u.lift) < 0.01 ? 1000 : 100;
    const people = (rate: number) => (Math.abs(rate) * base).toLocaleString(locale, { maximumFractionDigits: 1 });
    const [low, high] = [Math.abs(u.ci_low), Math.abs(u.ci_high)].sort((a, b) => a - b) as [number, number];
    return { key: u.lift > 0 ? 'upliftMore' : 'upliftLess', vars: { base: base.toLocaleString(locale), n: people(u.lift), low: people(low), high: people(high) } };
}
