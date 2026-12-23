import { History } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { useRecoverLeads } from './api';
import { recoverLine } from './leadAds';
import type { LeadAdForm } from './types';

/**
 * «Traer los que faltan» de un formulario de Meta (0.80.0): los leads de los últimos 90 días que no llegaron. Corre en el
 * servidor; mientras tanto se pregunta cómo va y al terminar queda cuántos encontró.
 */
export function RecoverLeads({ sourceId, form }: { sourceId: string; form: LeadAdForm }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [confirm, setConfirm] = useState(false);
    const { state, start } = useRecoverLeads(workspace.id, sourceId, form.id, form.recover ?? null);
    const running = start.isPending || state?.status === 'running';
    const line = recoverLine(state);
    return (
        <div className="igr:min-w-0 igr:space-y-1.5">
            <Button size="sm" variant="outline" loading={running} onClick={() => setConfirm(true)}>
                <History aria-hidden />
                {t('capture.ads.recover.button')}
            </Button>
            <div aria-live="polite" className="igr:text-caption igr:text-muted-foreground">
                {line?.tone === 'error' ? (
                    <FieldError message={state?.message ?? t('capture.ads.recover.failed')} />
                ) : line ? (
                    <p>
                        {t(line.key, { count: line.count })}
                        {line.more ? ` ${t('capture.ads.recover.more')}` : ''}
                        {state && state.status === 'done' ? ` · ${formatRelative(state.at, workspace.locale)}` : ''}
                    </p>
                ) : null}
            </div>
            {start.isError ? <FieldError message={errorMessage(start.error, t)} /> : null}
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title={t('capture.ads.recover.title')}
                description={t('capture.ads.recover.body')}
                confirmLabel={t('capture.ads.recover.confirm')}
                onConfirm={() => {
                    setConfirm(false);
                    start.mutate();
                }}
            >
                <p className="igr:text-support igr:text-muted-foreground">{t('capture.ads.recover.consentFirst')}</p>
            </ConfirmDialog>
        </div>
    );
}
