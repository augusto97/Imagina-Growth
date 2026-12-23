import { type BusinessKind, businessGroups } from '@/features/flows/business';
import { fold } from './message';
import type { Audience, AudienceRule, CampaignChannel, CampaignOptions } from './types';

/* A quién va una campaña: el formulario del paso «¿A quién?» y los grupos que se ofrecen. Lógica pura, probada en audience.test.ts. */

/** Reglas de la audiencia a partir de los controles del paso «¿A quién?». */
export interface AudienceForm {
    all: boolean;
    include: string[];
    exclude: string[];
    excludeBuyersDays: number | null;
    excludeMessagedDays: number | null;
    onlyConsent: boolean;
    onlyNeverPurchased: boolean;
}

export function audienceToForm(a: Audience | null | undefined): AudienceForm {
    const rule = (list: AudienceRule[] | undefined, type: AudienceRule['type']) => (list ?? []).find((r) => r.type === type);
    return {
        all: a?.all_contacts ?? false,
        include: a?.segments_include ?? [],
        exclude: a?.segments_exclude ?? [],
        excludeBuyersDays: rule(a?.rules_exclude, 'purchased_within_days')?.days ?? null,
        excludeMessagedDays: rule(a?.rules_exclude, 'messaged_within_days')?.days ?? null,
        onlyConsent: rule(a?.rules_include, 'has_consent') !== undefined,
        onlyNeverPurchased: rule(a?.rules_include, 'never_purchased') !== undefined,
    };
}

export function formToAudience(f: AudienceForm, channel: CampaignChannel): Audience {
    const rulesExclude: AudienceRule[] = [];
    if (f.excludeBuyersDays !== null) rulesExclude.push({ type: 'purchased_within_days', days: f.excludeBuyersDays });
    if (f.excludeMessagedDays !== null) rulesExclude.push({ type: 'messaged_within_days', days: f.excludeMessagedDays });
    const rulesInclude: AudienceRule[] = [];
    if (f.onlyConsent) rulesInclude.push({ type: 'has_consent', channel });
    if (f.onlyNeverPurchased) rulesInclude.push({ type: 'never_purchased' });
    return { all_contacts: f.all, segments_include: f.all ? [] : f.include, segments_exclude: f.exclude, rules_include: rulesInclude, rules_exclude: rulesExclude };
}

export type Group = CampaignOptions['segments'][number];

/**
 * Los grupos que se ofrecen (0.84.0, U24 y M27): los del tipo de negocio; primero los que ya estaban elegidos (`first`,
 * aunque sean de otro tipo, para poder quitarlos), después los propios y los automáticos con más personas. Los que hoy no
 * tienen a nadie van aparte.
 */
export function groupChoices(groups: readonly Group[], kind: BusinessKind, first: readonly string[], q = ''): { list: Group[]; empty: Group[] } {
    const term = fold(q.trim());
    const pinned = (g: Group) => first.includes(g.id);
    const offered = businessGroups(groups, kind, first)
        .filter((g) => term === '' || fold(g.name).includes(term))
        .sort(
            (a, b) =>
                Number(pinned(b)) - Number(pinned(a)) || Number(a.is_system) - Number(b.is_system) || b.member_count - a.member_count || a.name.localeCompare(b.name, 'es'),
        );
    return { list: offered.filter((g) => g.member_count > 0 || pinned(g)), empty: offered.filter((g) => g.member_count === 0 && !pinned(g)) };
}
