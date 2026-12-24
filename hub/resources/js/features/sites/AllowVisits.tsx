import { useTranslation } from 'react-i18next';
import { CopyField } from '@/components/ui/copy-field';
import { BoxFold } from '@/components/ui/fold';
import { cn } from '@/lib/cn';

/** Los firewalls que más se usan, con los nombres de sus menús (comprobados en su documentación y en el código del plugin). */
const FIREWALLS = [
    { id: 'cloudflare', steps: ['open', 'allow', 'missing'] },
    { id: 'wordfence', steps: ['open', 'allow'] },
] as const;

/**
 * Qué hacer cuando un firewall no nos deja leer la web o darle una orden al sitio (0.85.0): la IP con la que llegamos, para copiarla, y
 * dónde permitirla. `ip` null: no se pudo saber (la plataforma está detrás de otra red). `firewall`: el que nos bloqueó, si lo dijo; sus
 * pasos salen abiertos. `use`: para qué la usamos, si no es solo para leer páginas.
 */
export function AllowVisits({ ip, firewall = null, use, className }: { ip: string | null; firewall?: string | null; use?: 'site'; className?: string }) {
    const { t } = useTranslation();
    return (
        <div className={cn('igr:space-y-3', className)}>
            {ip ? (
                <CopyField label={t('allowVisits.ip')} value={ip} hint={t('allowVisits.ipHint', { context: use })} mono />
            ) : (
                <p className="igr:text-support igr:text-muted-foreground">{t('allowVisits.noIp')}</p>
            )}
            <div className="igr:space-y-2">
                {FIREWALLS.map((f) => (
                    <BoxFold key={f.id} label={t(`allowVisits.${f.id}.title`)} defaultOpen={f.id === firewall}>
                        <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-4 igr:text-support igr:text-muted-foreground igr:[overflow-wrap:anywhere]">
                            {f.steps.map((step) => (
                                <li key={step}>{t(`allowVisits.${f.id}.${step}`)}</li>
                            ))}
                        </ol>
                    </BoxFold>
                ))}
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('allowVisits.other')}</p>
        </div>
    );
}
