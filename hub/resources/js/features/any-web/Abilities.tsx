import { Check, type LucideIcon, Minus } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import type { SiteCan } from '@/api/types';
import { cn } from '@/lib/cn';
import { abilityLines } from './logic';
import type { WebAbilities } from './types';

/**
 * Qué va a funcionar y qué no (0.95.0), antes de empezar y en la página de la web. Las dos listas las arma el servidor con `SiteCapabilities`;
 * aquí solo se les ponen palabras.
 */
export function Abilities({ abilities, works, missing, className }: { abilities: WebAbilities; works: string; missing: string; className?: string }) {
    const { t } = useTranslation();
    return (
        <div className={cn('igr:grid igr:gap-x-6 igr:gap-y-4 igr:sm:grid-cols-2', className)}>
            <List title={works} items={abilities.works} icon={Check} tone="igr:text-success-icon" />
            {abilities.missing.length > 0 ? (
                <List title={missing} items={abilities.missing} icon={Minus} tone="igr:text-muted-foreground" muted>
                    {abilities.shop ? t('anyWeb.abilities.sales') : null}
                </List>
            ) : null}
        </div>
    );
}

function List({ title, items, icon: Icon, tone, muted = false, children }: { title: string; items: SiteCan[]; icon: LucideIcon; tone: string; muted?: boolean; children?: string | null }) {
    const { t } = useTranslation();
    const id = useId();
    return (
        <div className="igr:min-w-0">
            <p id={id} className="igr:text-support igr:font-semibold igr:text-foreground">
                {title}
            </p>
            <ul aria-labelledby={id} className="igr:mt-2 igr:space-y-1.5">
                {abilityLines(items).map((can) => (
                    <li key={can} className={cn('igr:flex igr:gap-2 igr:text-support', muted ? 'igr:text-muted-foreground' : 'igr:text-foreground')}>
                        <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', tone)} aria-hidden />
                        <span className="igr:min-w-0">{t(`anyWeb.abilities.can.${can}`)}</span>
                    </li>
                ))}
            </ul>
            {children ? <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{children}</p> : null}
        </div>
    );
}
