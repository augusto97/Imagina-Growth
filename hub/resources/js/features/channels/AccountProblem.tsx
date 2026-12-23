import { lazy, type ReactNode, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { useCan } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { ChannelAccount, ChannelFix } from './api';

// Volver a vincular el celular de Imagina Whats (0.77.0): se descarga al abrirlo.
const RelinkDialog = lazy(() => import('./dialogs/RelinkDialog'));

/**
 * Por qué este canal no está enviando, o qué le prohibió Meta (0.77.0), con el botón que lo arregla. Sin problemas no pinta
 * nada. El hub decide el motivo y el arreglo (`ChannelFault`); aquí solo se elige qué abre cada botón. «Ver cómo se
 * arregla» (0.81.0) abre la guía de la tarjeta en ese problema: primero el del proveedor (`brevo_auth`) y después el común.
 */
export function AccountProblem({
    account,
    checking,
    onCheck,
    onToken,
    onReconnect,
}: {
    account: ChannelAccount;
    checking: boolean;
    onCheck: () => void;
    onToken?: () => void;
    onReconnect?: () => void;
}) {
    const { t } = useTranslation();
    const canManage = useCan('manageWorkspace');
    const canMarketing = useCan('manageMarketing');
    const [linking, setLinking] = useState(false);
    const problem = account.problem ?? null;
    const restriction = account.restriction ?? null;
    if (account.status === 'disconnected' || (problem === null && restriction === null)) return null;

    const checkButton = canMarketing ? (
        <Button size="sm" variant="outline" loading={checking} onClick={onCheck}>
            {t('channels.actions.check')}
        </Button>
    ) : null;
    const fixes: Record<ChannelFix, ReactNode> = {
        token: onToken ? (
            <Button size="sm" onClick={onToken}>
                {t('channels.actions.changeToken')}
            </Button>
        ) : null,
        reconnect:
            canManage && onReconnect ? (
                <Button size="sm" onClick={onReconnect}>
                    {t('channels.actions.reconnect')}
                </Button>
            ) : null,
        link: canMarketing ? (
            <Button size="sm" onClick={() => setLinking(true)}>
                {t('channels.actions.relink')}
            </Button>
        ) : null,
        check: null,
    };
    const fix = problem ? fixes[problem.action] : null;

    return (
        <>
            {problem ? <Notice tone="danger">{problem.message}</Notice> : null}
            {restriction ? <Notice tone={restriction.start || restriction.reply ? 'danger' : 'warning'}>{restriction.message}</Notice> : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                {fix}
                {checkButton}
                {problem ? <GuideHelpButton problem={[`${account.provider}_${problem.code}`, problem.code]} /> : null}
            </div>
            {fix || checkButton ? null : <p className="igr:text-caption igr:text-muted-foreground">{t('channels.problemAskAdmin')}</p>}
            {linking ? (
                <Suspense fallback={null}>
                    <RelinkDialog account={account} onClose={() => setLinking(false)} />
                </Suspense>
            ) : null}
        </>
    );
}

function Notice({ tone, children }: { tone: 'danger' | 'warning'; children: string }) {
    return (
        <p role="status" className={cn('igr:rounded-md igr:p-2 igr:text-caption', tone === 'danger' ? 'igr:bg-destructive-soft igr:text-destructive' : 'igr:bg-warning-soft igr:text-warning')}>
            {children}
        </p>
    );
}
