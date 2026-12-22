import { CalendarClock, Crown } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { LockedState } from '@/components/ui/locked-state';
import { PageHeader } from '@/components/ui/misc';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { useOneByOne } from '@/features/segments/oneByOne';
import { STORE_LISTS, firstWithPeople, storeList, type StoreList } from './store';

/**
 * «Hoy» de la tienda (0.27.0, K4, `hoy/tienda`): a quién le tocaba volver a comprar (la predicción de la próxima compra
 * ya pasó) y los clientes VIP que se están yendo (RFM o riesgo de abandono), con la misma lista y el mismo envío de a
 * uno que «Escribirles uno por uno». `?lista=` elige la lista; sin ella se abre la primera que tenga a alguien (0.81.0).
 */
export function TodayStorePage() {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const { workspace } = useWorkspace();
    const nextPurchase = useOneByOne(workspace.id, 'next_purchase', 1, seesAll && usesInbox);
    const vipRisk = useOneByOne(workspace.id, 'vip_risk', 1, seesAll && usesInbox);
    // Se decide una vez: si la lista se vacía mientras escribes, no te cambia a la otra.
    const [start, setStart] = useState<StoreList | null>(null);
    const found = start ?? firstWithPeople({ next_purchase: nextPurchase.data?.total, vip_risk: vipRisk.data?.total });
    if (start === null && found !== null) {
        setStart(found);
    }
    const list = params.has('lista') ? storeList(params.get('lista')) : (found ?? STORE_LISTS[0]);
    const choose = (next: string) => {
        const p = new URLSearchParams(params);
        p.set('lista', next);
        setParams(p, { replace: true });
    };

    return (
        <div className="igr:space-y-5">
            <PageHeader title={t('today.store.title')} description={t('today.store.description')} />
            {seesAll && usesInbox ? (
                <>
                    <ChipGroup label={t('today.store.lists')} scroll>
                        {STORE_LISTS.map((key) => (
                            <ListChip key={key} list={key} pressed={list === key} onClick={() => choose(key)} />
                        ))}
                    </ChipGroup>
                    <Callout tone="info">{t(`today.store.${list}.help`)}</Callout>
                    <OneByOneList
                        key={list}
                        source={list}
                        emptyTitle={t(`today.store.${list}.emptyTitle`)}
                        emptyHelp={t(`today.store.${list}.emptyHelp`)}
                        emptyExample={{
                            name: t(`today.store.${list}.example.name`),
                            facts: t(`today.store.${list}.example.facts`),
                            badge: list === 'vip_risk' ? t('today.store.vip_risk.example.badge') : undefined,
                            message: t(`today.store.${list}.example.message`),
                        }}
                    />
                </>
            ) : (
                <LockedState title={t('today.store.forbiddenTitle')} description={t('today.store.forbidden')} />
            )}
        </div>
    );
}

/** Cada lista con cuántas personas tiene hoy (la primera página ya trae el total; es la misma consulta de la lista). */
function ListChip({ list, pressed, onClick }: { list: (typeof STORE_LISTS)[number]; pressed: boolean; onClick: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const data = useOneByOne(workspace.id, list, 1);
    return (
        <Chip pressed={pressed} icon={list === 'next_purchase' ? CalendarClock : Crown} onClick={onClick} count={data.data ? formatNumber(data.data.total, workspace.locale) : undefined}>
            {t(`today.store.${list}.label`)}
        </Chip>
    );
}
