import { BellRing, Smartphone, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { closeStrip, stripClosed, usePhoneMissing } from './model';

/**
 * «Instala la app en tu celular · Instalar» o, ya dentro de ella, «Las notificaciones están apagadas · Activar» (0.85.0): un renglón arriba
 * del Inicio y de la bandeja, solo en el celular y mientras falte, que lleva a «App en el celular». La X es para siempre en este navegador:
 * la pantalla sigue en el menú.
 */
export function PhoneStrip({ className }: { className?: string }) {
    const { t } = useTranslation();
    const { me, workspace } = useWorkspace();
    const missing = usePhoneMissing();
    const [closed, setClosed] = useState(() => stripClosed(me.user.id));
    if (missing === null || closed) return null;
    const push = missing === 'push';
    const Icon = push ? BellRing : Smartphone;
    return (
        <div className={cn('igr:flex igr:h-9 igr:shrink-0 igr:items-center igr:gap-2 igr:border-b igr:bg-muted/60 igr:pr-1.5 igr:pl-3 igr:text-caption igr:md:pl-4 igr:pointer-coarse:h-11', className)}>
            <Icon className="igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
            <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-foreground">{t(push ? 'nav.phoneStrip.push' : 'nav.phoneStrip.app')}</span>
            <Button asChild size="sm" variant="ghost" className="igr:h-7 igr:shrink-0 igr:px-2 igr:text-caption igr:font-medium igr:text-primary">
                <Link to={`/w/${workspace.id}/celular`}>{t(push ? 'nav.phoneStrip.activate' : 'nav.phoneStrip.install')}</Link>
            </Button>
            <Button
                size="icon"
                variant="ghost"
                className="igr:size-7 igr:shrink-0 igr:text-muted-foreground"
                aria-label={t('nav.phoneStrip.close')}
                title={t('nav.phoneStrip.close')}
                onClick={() => {
                    closeStrip(me.user.id);
                    setClosed(true);
                }}
            >
                <X aria-hidden />
            </Button>
        </div>
    );
}
