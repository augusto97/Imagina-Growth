import { CalendarClock, Crown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { LockedState } from '@/components/ui/locked-state';
import { PageHeader } from '@/components/ui/misc';
import { useCan } from '@/hooks/useWorkspace';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { STORE_LISTS, storeList } from './store';

/**
 * «Hoy» de la tienda (0.27.0, K4, `hoy/tienda`): a quién le tocaba volver a comprar (la predicción de la próxima compra
 * ya pasó) y los clientes VIP que se están yendo (RFM o riesgo de abandono), con la misma lista y el mismo envío de a
 * uno que «Escribirles uno por uno». `?lista=` elige la lista.
 */
export function TodayStorePage() {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const list = storeList(params.get('lista'));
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
                            <Chip key={key} pressed={list === key} icon={key === 'next_purchase' ? CalendarClock : Crown} onClick={() => choose(key)}>
                                {t(`today.store.${key}.label`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    <Callout tone="info">{t(`today.store.${list}.help`)}</Callout>
                    <OneByOneList key={list} source={list} emptyTitle={t(`today.store.${list}.emptyTitle`)} emptyHelp={t(`today.store.${list}.emptyHelp`)} />
                </>
            ) : (
                <LockedState title={t('today.store.forbiddenTitle')} description={t('today.store.forbidden')} />
            )}
        </div>
    );
}
