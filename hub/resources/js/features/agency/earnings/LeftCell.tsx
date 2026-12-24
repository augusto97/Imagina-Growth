import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { TD } from '@/components/ui/table';
import { cn } from '@/lib/cn';
import type { ClientEarnings } from './api';
import { useEarningsText } from './text';
import type { ClientMoney } from './useClientEarnings';

/** Lo que queda de un cliente y con qué precio: «$351.250» y «cobras $400.000 al mes». */
function useLeftText(): (client: ClientEarnings) => { value: string; detail: string | null; tone: string } {
    const { t } = useTranslation();
    const say = useEarningsText();
    return ({ state, price, left, cost }) => {
        if (state === 'paused' || !price) return { value: t('agencyEarnings.paused'), detail: null, tone: 'igr:text-muted-foreground' };
        if (Number(price.amount) === 0) return { value: t('agencyEarnings.free'), detail: Number(cost.total) > 0 ? t('agencyEarnings.freeCost', { amount: say.money({ currency: cost.currency, amount: cost.total }) }) : null, tone: 'igr:text-muted-foreground' };
        return { value: left ? say.money(left) : '—', detail: say.charge(price), tone: left && Number(left.amount) < 0 ? 'igr:text-warning' : 'igr:text-foreground' };
    };
}

/** El valor abre «Lo que le cobras»; sin precio, un botón para ponerlo. */
function Left({ client, onEdit, align }: { client: ClientEarnings; onEdit: () => void; align: 'right' | 'left' }): ReactNode {
    const { t } = useTranslation();
    const text = useLeftText();
    const name = t('agencyEarnings.priceOf', { name: client.name });
    if (client.state === 'none') {
        return (
            <Button size="sm" variant="outline" onClick={onEdit} aria-label={t('agencyEarnings.putName', { name: client.name })}>
                {t('agencyEarnings.put')}
            </Button>
        );
    }
    const { value, detail, tone } = text(client);
    return (
        <button
            type="button"
            onClick={onEdit}
            aria-description={name}
            className={cn(
                'igr:group igr:rounded-sm igr:tabular-nums igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:pointer-coarse:min-h-10',
                align === 'right' ? 'igr:text-right' : 'igr:text-left',
            )}
        >
            <span className={cn('igr:block igr:font-medium igr:whitespace-nowrap igr:underline-offset-4 igr:group-hover:underline', tone)}>{value}</span>
            {detail ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{detail}</span> : null}
        </button>
    );
}

/** «Te queda» en la tabla de clientes (0.94.0), solo para quien es dueño de la agencia. */
export function LeftCell({ id, money }: { id: string; money: ClientMoney }) {
    const client = money.of(id);
    return (
        <TD className="igr:text-right igr:text-muted-foreground">
            {client ? <Left client={client} onEdit={() => money.edit(id)} align="right" /> : money.loading ? <Skeleton className="igr:ml-auto igr:h-4 igr:w-16" /> : '—'}
        </TD>
    );
}

/** Lo mismo en el bloque del celular; nada en el negocio propio de la agencia. */
export function LeftLine({ id, money }: { id: string; money: ClientMoney }) {
    const { t } = useTranslation();
    const client = money.of(id);
    if (!client) return null;
    return (
        <div className="igr:text-body">
            <p className="igr:text-caption igr:text-muted-foreground">{t('agencyEarnings.left')}</p>
            <Left client={client} onEdit={() => money.edit(id)} align="left" />
        </div>
    );
}
