import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Me } from '@/api/types';
import { StandalonePage } from '@/components/layout/StandalonePage';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { TOUCH_SEGMENT } from '@/components/ui/touch';
import { cn } from '@/lib/cn';

const PAGES = [
    { to: '/cuenta', label: 'nav.account' },
    { to: '/seguridad', label: 'nav.security' },
] as const;

/**
 * El marco de las pantallas de la persona, no del negocio (0.61.0): de quién es la cuenta y, desde la 0.81.0, el paso
 * entre «Mi cuenta» y «Seguridad». `next` es a dónde vuelve «Volver»; sin él (hay algo que terminar antes), ni «Volver»
 * ni el paso a la otra.
 */
export function AccountFrame({ me, title, page, next, children }: { me: Me; title: string; page: (typeof PAGES)[number]['to']; next: string | null; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <StandalonePage
            width="lg"
            action={
                next !== null ? (
                    <Button variant="ghost" size="sm" asChild>
                        <Link to={next}>
                            <ArrowLeft />
                            {t('common.back')}
                        </Link>
                    </Button>
                ) : null
            }
        >
            <div className="igr:mb-5 igr:flex igr:items-center igr:gap-3">
                <Avatar name={me.user.name} seed={me.user.id} size="lg" />
                <div className="igr:min-w-0">
                    <h1 className="igr:text-title igr:font-semibold igr:tracking-tight">{title}</h1>
                    <p className="igr:truncate igr:text-support igr:text-muted-foreground">
                        {me.user.name}
                        {me.user.email ? ` · ${me.user.email}` : ''}
                    </p>
                </div>
            </div>
            {next !== null ? (
                <nav aria-label={t('nav.accountPages')} className="igr:mb-4 igr:grid igr:grid-cols-2 igr:gap-1 igr:rounded-lg igr:bg-muted igr:p-1">
                    {PAGES.map(({ to, label }) => (
                        <Link
                            key={to}
                            to={next === '/' ? to : `${to}?next=${encodeURIComponent(next)}`}
                            replace
                            aria-current={to === page ? 'page' : undefined}
                            className={cn(
                                'igr:flex igr:items-center igr:justify-center igr:rounded-md igr:px-3 igr:py-2 igr:text-center igr:text-support igr:font-medium',
                                TOUCH_SEGMENT,
                                to === page ? 'igr:bg-card igr:shadow-xs' : 'igr:text-muted-foreground igr:hover:text-foreground',
                            )}
                        >
                            {t(label)}
                        </Link>
                    ))}
                </nav>
            ) : null}
            {children}
        </StandalonePage>
    );
}
