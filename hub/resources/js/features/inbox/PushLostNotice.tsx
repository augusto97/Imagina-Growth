import { BellOff, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useMedia } from '@/hooks/useMedia';
import { cn } from '@/lib/cn';
import { usePush, usePushKept } from './usePush';

/**
 * «Este celular ya no recibe avisos · Activar» (0.84.0): estaban activos aquí y no se pudieron encender solos
 * (`usePushKeeper`), casi siempre porque el navegador quitó el permiso. La X es para quien ya no los quiere en este navegador.
 */
export function PushLostNotice({ className }: { className?: string }) {
    return usePushKept() === 'lost' ? <Lost className={className} /> : null;
}

function Lost({ className }: { className?: string }) {
    const { t } = useTranslation();
    const push = usePush();
    const phone = useMedia('(pointer: coarse)');
    return (
        <div role="status" className={cn('igr:flex igr:h-9 igr:shrink-0 igr:items-center igr:gap-2 igr:border-b igr:bg-muted/60 igr:pr-1.5 igr:pl-3 igr:text-caption igr:md:pl-4 igr:pointer-coarse:h-11', className)}>
            <BellOff className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-foreground">{t(phone ? 'inbox.pushLost.phone' : 'inbox.pushLost.browser')}</span>
            <Button size="sm" variant="ghost" className="igr:h-7 igr:shrink-0 igr:px-2 igr:text-caption igr:font-medium igr:text-primary" loading={push.pending} disabled={!push.available} onClick={push.enable}>
                {t('inbox.pushLost.enable')}
            </Button>
            <Button size="icon" variant="ghost" className="igr:size-7 igr:shrink-0 igr:text-muted-foreground" onClick={push.forget} aria-label={t('inbox.pushLost.forget')} title={t('inbox.pushLost.forget')}>
                <X aria-hidden />
            </Button>
        </div>
    );
}
