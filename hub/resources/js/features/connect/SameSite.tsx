import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { ChoiceCard } from '@/components/ui/choice-card';
import { api } from '@/lib/api';
import { formatNumber } from '@/lib/format';

/*
 * ¿Es un sitio que ya estaba, con otra dirección? (0.84.0, S37; docs/api-connector.md §3.1 a §3.3). Un cambio de dominio
 * conectado como un sitio nuevo importaba la historia otra vez y las ventas salían dobles.
 */

export interface SameSiteCandidate {
    id: string;
    name: string | null;
    address: string;
    platform: string;
    status: string;
    removed: boolean;
    last_event_at: string | null;
    orders: number;
}

/** La respuesta que va al crear el código: el sitio de antes o uno nuevo. */
export const NEW_SITE = 'new';

/**
 * Los sitios que podrían ser el que se conecta. Sin saber cuál es (con un código no hay dirección todavía) también pregunta.
 * Si no se puede averiguar no se bloquea nada: se conecta como siempre.
 */
export function useSameSite(workspaceId: string | null | undefined, siteUrl?: string | null) {
    const [answers, setAnswers] = useState<Record<string, string>>({});
    const query = useQuery({
        queryKey: ['connect-options', workspaceId, siteUrl ?? null],
        queryFn: ({ signal }) =>
            api.get<{ known: boolean; candidates: SameSiteCandidate[] }>(`${wsPath(workspaceId ?? '')}/sites/connect-options${siteUrl ? `?site_url=${encodeURIComponent(siteUrl)}` : ''}`, signal),
        enabled: !!workspaceId,
        retry: false,
        staleTime: 30_000,
        refetchOnWindowFocus: false,
    });
    const candidates = query.data?.known === false ? query.data.candidates : [];
    const answer = workspaceId ? (answers[workspaceId] ?? null) : null;
    return {
        candidates,
        answer,
        setAnswer: (value: string) => setAnswers((old) => (workspaceId ? { ...old, [workspaceId]: value } : old)),
        asking: candidates.length > 0,
        /** Ya se puede crear el código. */
        ready: !!workspaceId && !query.isPending && (candidates.length === 0 || answer !== null),
        body: candidates.length > 0 && answer !== null ? { same_as: answer } : {},
    };
}

export function SameSiteQuestion({ same, manual = false, locale = 'es-CO' }: { same: ReturnType<typeof useSameSite>; manual?: boolean; locale?: string }) {
    const { t } = useTranslation();
    const name = useId();
    if (!same.asking) {
        return null;
    }
    // Una web con el código (0.95.0) no tiene pedidos y suele llamarse como su dirección: no se repite ni se dice «0 pedidos».
    const detail = (site: SameSiteCandidate) =>
        [
            site.name && site.name !== site.address ? site.address : null,
            site.orders > 0 ? t('connect.same.orders', { count: site.orders, n: formatNumber(site.orders, locale) }) : null,
            site.removed ? t('connect.same.removed') : null,
        ]
            .filter(Boolean)
            .join(' · ');
    return (
        <fieldset className="igr:space-y-2">
            <legend className="igr:mb-1.5 igr:text-body igr:font-medium">{t(manual ? 'connect.same.manualQuestion' : 'connect.same.question')}</legend>
            <p className="igr:text-support igr:text-muted-foreground">{t('connect.same.help')}</p>
            <div className="igr:max-h-72 igr:space-y-2 igr:overflow-y-auto igr:p-0.5">
                {same.candidates.map((site) => (
                    <ChoiceCard key={site.id} name={name} value={site.id} size="sm" checked={same.answer === site.id} onChange={same.setAnswer} title={site.name ?? site.address} description={detail(site) || undefined} />
                ))}
                <ChoiceCard name={name} value={NEW_SITE} size="sm" checked={same.answer === NEW_SITE} onChange={same.setAnswer} title={t('connect.same.new')} description={t('connect.same.newHelp')} />
            </div>
        </fieldset>
    );
}
