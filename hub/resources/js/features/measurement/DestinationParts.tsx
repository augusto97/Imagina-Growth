import { useTranslation } from 'react-i18next';
import { StatusDot } from '@/components/ui/badge';
import { spendDay } from '@/components/ui/spend-note';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import type { Destination, DestinationPart } from './api';
import { missingHalf } from './logic';

/*
 * Cada envío de una cuenta de anuncios por separado (0.77.0): Analytics, Google Ads y el gasto fallan cada uno por su
 * lado, y lo que llega a uno no puede tapar el error del otro. Lo usan Anuncios y conversiones y la hoja de Conexiones.
 */

/** El nombre de cada parte con lo último que llegó o, si falla, el motivo y qué hacer. */
export function DestinationParts({ parts }: { parts: readonly DestinationPart[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const text = (p: DestinationPart) => {
        if (p.error !== null) return p.error;
        if (p.key === 'spend') return p.until !== null ? t('connections.destination.part.until', { date: spendDay(p.until, workspace.locale) }) : t('connections.destination.part.filling');
        return p.delivered_at !== null ? t('connections.destination.part.delivered', { when: formatRelative(p.delivered_at, workspace.locale) }) : t('connections.destination.part.none');
    };
    return (
        <ul className="igr:space-y-1 igr:text-support">
            {parts.map((p) => (
                <li key={p.key} className="igr:flex igr:items-start igr:gap-1.5">
                    <span className="igr:mt-1.5 igr:inline-flex igr:shrink-0">
                        <StatusDot tone={p.error !== null ? 'destructive' : p.delivered_at !== null || p.until !== null ? 'success' : 'muted'} />
                    </span>
                    <span className="igr:min-w-0 igr:break-words">
                        <span className="igr:font-medium">{t(`connections.destination.part.name.${p.key}`)}:</span>{' '}
                        <span className={p.error !== null ? undefined : 'igr:text-muted-foreground'}>{text(p)}</span>
                    </span>
                </li>
            ))}
        </ul>
    );
}

/** Con una de las dos cuentas elegida (0.77.0), qué falta para tener lo demás. */
export function MissingHalf({ destination }: { destination: Destination }) {
    const { t } = useTranslation();
    const half = missingHalf(destination);
    return half === null ? null : <>{t(`connections.destination.missing.${half}_${destination.platform}`)}</>;
}
