import { useQueryClient } from '@tanstack/react-query';
import { LoaderCircle } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { keys } from '@/api/queries';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';

/*
 * Aparte de CurrencyChange.tsx (0.76.0): sale en el marco de la app, que solo carga los textos de `ui`, y no los de Ajustes.
 */

/** Mientras se pasan los montos, en todo el panel: las cifras pueden salir a medias. Al terminar se vuelven a pedir. */
export function CurrencyChangeBanner() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const change = workspace.settings.currency_change as { from: string; to: string; finished_at: string | null } | undefined;
    const running = change !== undefined && change.finished_at === null;
    const before = useRef(running);
    useEffect(() => {
        if (before.current && !running) void qc.invalidateQueries({ queryKey: keys.workspace(workspace.id) });
        before.current = running;
        if (!running) return;
        const timer = window.setInterval(() => void qc.invalidateQueries({ queryKey: keys.me }), 15_000);
        return () => window.clearInterval(timer);
    }, [running, qc, workspace.id]);
    if (!running) return null;
    return (
        <Callout tone="info" icon={LoaderCircle} className="igr:mb-4" title={t('ui.currencyChange.title', { from: change.from, to: change.to })}>
            {t('ui.currencyChange.body')}
        </Callout>
    );
}
