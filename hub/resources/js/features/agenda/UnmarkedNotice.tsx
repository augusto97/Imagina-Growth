import { CalendarCheck } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { localDate } from './model';
import { NOTICE_FROM } from './unmarked';
import { useUnmarked } from './unmarkedApi';

const UnmarkedSheet = lazy(() => import('./UnmarkedSheet').then((m) => ({ default: m.UnmarkedSheet })));

const later = (ws: string) => `igr:agenda:sin-marcar:${ws}`;

function hiddenOn(ws: string): string | null {
    try {
        return window.localStorage.getItem(later(ws));
    } catch {
        return null;
    }
}

/**
 * Arriba del calendario (0.94.0): citas que ya pasaron y nadie dijo si la persona llegó. Quitarlo lo deja quieto hasta mañana. La lista se
 * abre con `?sin-marcar=1`, que es también el enlace del informe de anuncios.
 */
export function UnmarkedNotice() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useCan('useLeads');
    const [params, setParams] = useSearchParams();
    const total = useUnmarked(workspace.id, can).data?.total ?? 0;
    const today = localDate(new Date().toISOString(), workspace.timezone);
    const [hidden, setHidden] = useState(() => hiddenOn(workspace.id) === today);
    const open = params.get('sin-marcar') !== null && can;
    const show = (on: boolean) => {
        const p = new URLSearchParams(params);
        if (on) p.set('sin-marcar', '1');
        else p.delete('sin-marcar');
        setParams(p, { replace: true });
    };
    return (
        <>
            {total >= NOTICE_FROM && !hidden ? (
                <Callout
                    tone="neutral"
                    icon={CalendarCheck}
                    title={t('unmarkedVisits.notice', { count: total })}
                    action={
                        <Button size="sm" variant="outline" onClick={() => show(true)}>
                            {t('unmarkedVisits.mark', { count: total })}
                        </Button>
                    }
                    onDismiss={() => {
                        setHidden(true);
                        try {
                            window.localStorage.setItem(later(workspace.id), today);
                        } catch {
                            // Sin almacenamiento (modo privado): vuelve a salir al abrir la agenda.
                        }
                    }}
                >
                    {t('unmarkedVisits.noticeHelp')}
                </Callout>
            ) : null}
            {open ? (
                <Suspense fallback={null}>
                    <UnmarkedSheet onClose={() => show(false)} />
                </Suspense>
            ) : null}
        </>
    );
}
