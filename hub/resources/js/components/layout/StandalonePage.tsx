import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { Logo } from './Logo';

const WIDTHS = { md: 'igr:max-w-lg', lg: 'igr:max-w-xl' } as const;

/**
 * El marco de las pantallas que no están dentro del panel (tu cuenta, crear un negocio, conectar un sitio): arriba el logo y, si hay a
 * dónde, cómo salir (`action`); lo demás va en la zona principal, para que un lector de pantalla salte ahí. La pantalla pone su `h1`; si
 * todo cabe en una tarjeta, su título: `<CardTitle as="h1">`. Las de entrar usan `AuthLayout`.
 */
export function StandalonePage({ width = 'md', action, children }: { width?: keyof typeof WIDTHS; action?: ReactNode; children: ReactNode }) {
    return (
        <div className="igr:min-h-full igr:hero-surface igr:px-4 igr:py-10">
            <div className={cn('igr:mx-auto', WIDTHS[width])}>
                <header className="igr:mb-6 igr:flex igr:items-center igr:justify-between">
                    <Logo />
                    {action}
                </header>
                <main id="igr-main">{children}</main>
            </div>
        </div>
    );
}
