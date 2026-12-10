import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import type { InboxBadgeView } from './inboxBadge';

/** Lo que significa el número para el lector de pantalla: « (3 chats sin leer, 1 espera a una persona)». */
export function NavCountText({ view }: { view: InboxBadgeView }) {
    const { t } = useTranslation();
    const parts = [
        view.unread > 0 ? t('nav.count.unread', { count: view.unread }) : null,
        view.needsPerson > 0 ? t('nav.count.needsPerson', { count: view.needsPerson }) : null,
    ].filter(Boolean);
    return <span className="igr:sr-only">{` (${parts.join(', ')})`}</span>;
}

/**
 * La pastilla con el número de Conversaciones (0.25.1) en la barra lateral y en la barra de abajo del celular, con lo que
 * significa para el lector de pantalla. `floating`: sobre el ícono (barra contraída y barra de abajo). `announce={false}`
 * cuando la pastilla va antes del nombre: quien la pinta pone `NavCountText` después, para que se lea «Conversaciones (3
 * chats sin leer)» y no al revés.
 */
export function NavCount({ view, floating = false, announce = true, className }: { view: InboxBadgeView; floating?: boolean; announce?: boolean; className?: string }) {
    return (
        <>
            <span
                aria-hidden
                className={cn(
                    'igr:inline-flex igr:h-[18px] igr:min-w-[18px] igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:px-1 igr:text-[10.5px] igr:leading-none igr:font-semibold igr:tabular-nums',
                    view.tone === 'warning' ? 'igr:bg-warning igr:text-warning-foreground' : 'igr:bg-primary igr:text-primary-foreground',
                    floating && 'igr:absolute igr:-top-1 igr:-right-1.5 igr:ring-2 igr:ring-background',
                    className,
                )}
            >
                {view.text}
            </span>
            {announce ? <NavCountText view={view} /> : null}
        </>
    );
}
