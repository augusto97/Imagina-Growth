import { BellRing, CalendarClock, type LucideIcon, Pencil, Wallet } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { Button } from '@/components/ui/button';
import { useNow } from '@/hooks/useNow';
import { cn } from '@/lib/cn';
import { FROM_HERE, quoteLink, useQuoteSheet } from './open';
import { type QuickAction, quickActions } from './state';
import type { QuoteRow } from './types';

/*
 * Lo que comparten la franja del chat, el perfil, el lead y la lista (0.92.0): abrir una cotización y lo que sigue con ella a un toque. No cargan
 * el editor: solo cambian la dirección (`open.ts`) y la hoja se abre encima.
 */

const ICONS: Record<QuickAction['key'], LucideIcon> = { continue: Pencil, remind: BellRing, renew: CalendarClock, chargeDeposit: Wallet, chargeLeft: Wallet, charge: Wallet };

/** Un enlace y no un botón: se puede abrir en otra pestaña. */
export function QuoteLink({ quote, className, label, children }: { quote: Pick<QuoteRow, 'id'>; className?: string; label?: string; children: ReactNode }) {
    const at = useLocation();
    return (
        <Link to={quoteLink(at, quote.id)} state={FROM_HERE} preventScrollReset aria-label={label} className={cn('igr:rounded-sm igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring', className)}>
            {children}
        </Link>
    );
}

/** Recordársela, cobrar, renovarla o seguir escribiéndola. `second`: dónde se ve la segunda (en un sitio angosto queda solo la primera). */
export function QuickActions({ quote, second, className }: { quote: QuoteRow; second?: string; className?: string }) {
    const { t } = useTranslation();
    const sheet = useQuoteSheet();
    return quickActions(quote, useNow()).map(({ key, task }, i) => {
        const Icon = ICONS[key];
        return (
            <Button key={key} type="button" size="sm" variant="outline" className={cn('igr:shrink-0 igr:pointer-coarse:h-10', className, i > 0 && second)} onClick={() => sheet.open(quote.id, task)}>
                <Icon aria-hidden />
                {t(`quoteStrip.do.${key}`)}
            </Button>
        );
    });
}
