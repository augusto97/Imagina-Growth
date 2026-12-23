import { ShieldAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { DialogDescription } from '@/components/ui/dialog';

const RULES = ['use', 'marketing', 'caps', 'audit'] as const;

/** Antes de conectar un número por WhatsApp Web (cumplimiento.md §5.2): qué puede pasar, para qué sirve y qué no hace. */
export function UnofficialRisk({ caps }: { caps: { hourly: number; daily: number } }) {
    const { t } = useTranslation();
    return (
        <DialogDescription asChild>
            <div>
                <Callout tone="warning" icon={ShieldAlert} title={t('channels.webRisk.title')}>
                    <p>{t('channels.webRisk.body')}</p>
                    <ul className="igr:mt-1.5 igr:list-disc igr:space-y-1 igr:pl-4">
                        {RULES.map((rule) => (
                            <li key={rule}>{t(`channels.webRisk.rules.${rule}`, caps)}</li>
                        ))}
                    </ul>
                </Callout>
            </div>
        </DialogDescription>
    );
}
