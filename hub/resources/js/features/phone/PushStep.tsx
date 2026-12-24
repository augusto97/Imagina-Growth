import { BellRing, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import type { StepStatus } from '@/components/ui/checklist';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useInboxSettings } from '@/features/inbox/api';
import { usePush } from '@/features/inbox/usePush';
import { useNoticeCenter } from '@/features/notices/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { Device } from '@/lib/device';
import { useInstallState } from '@/lib/installApp';
import { blockedByError } from '@/lib/staleQuery';
import { usePushDenied } from './model';
import { Step, STEP_BUTTON } from './Step';
import { usePushTest } from './usePushTest';

/** Paso 2 de «App en el celular»: activar las notificaciones de este negocio en este dispositivo, probarlas y elegir de qué avisan. */
export function PushStep({ device }: { device: Device }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    const push = usePush();
    const status: StepStatus = push.block === null && push.active ? 'done' : push.block === null ? 'current' : 'todo';
    return (
        <Step index={1} status={status} title={t('phone.push.title')}>
            {push.block !== null ? (
                <>
                    <p>{t(push.block === 'install' ? 'phone.push.needsApp' : `inbox.settings.pushBlock.${push.block}`)}</p>
                    {push.block === 'hub' && me.user.is_platform_admin ? (
                        <Button asChild variant="outline" className={STEP_BUTTON}>
                            <Link to={`/w/${workspace.id}/plataforma?pestana=ajustes&seccion=push`}>{t('phone.push.hubAction')}</Link>
                        </Button>
                    ) : null}
                </>
            ) : blockedByError(settings) ? (
                <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />
            ) : push.active === null ? (
                <Skeleton className="igr:h-9 igr:w-44" />
            ) : push.active ? (
                <PushOn push={push} />
            ) : (
                <PushOff push={push} device={device} />
            )}
            {push.block === null && me.workspaces.length > 1 ? <p className="igr:text-caption">{t('phone.push.perBusiness', { name: workspace.name })}</p> : null}
        </Step>
    );
}

type Push = ReturnType<typeof usePush>;

function PushOff({ push, device }: { push: Push; device: Device }) {
    const { t } = useTranslation();
    const denied = usePushDenied();
    const inside = useInstallState() === 'inside';
    return (
        <>
            <p>{t('phone.push.help')}</p>
            {denied ? (
                <Callout tone="warning" title={t('phone.push.denied.title')}>
                    {t(`phone.push.denied.${device === 'iphone' ? 'iphone' : `${device}${inside ? 'App' : ''}`}`)}
                </Callout>
            ) : null}
            <Button className={STEP_BUTTON} disabled={!push.available} loading={push.pending} onClick={push.enable}>
                <BellRing aria-hidden />
                {t('inbox.settings.pushEnable')}
            </Button>
            {denied ? null : <p className="igr:text-caption">{t('phone.push.allow')}</p>}
        </>
    );
}

function PushOn({ push }: { push: Push }) {
    const { t } = useTranslation();
    const test = usePushTest();
    const openPreferences = useNoticeCenter((s) => s.openPreferences);
    return (
        <>
            <p>{t('phone.push.on')}</p>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button variant="outline" className={STEP_BUTTON} loading={test.isPending} onClick={() => test.mutate()}>
                    <Send aria-hidden />
                    {t('phone.push.test')}
                </Button>
                <Button variant="outline" className={STEP_BUTTON} onClick={openPreferences}>
                    {t('phone.push.choose')}
                </Button>
                <Button variant="ghost" className={STEP_BUTTON} loading={push.pending} onClick={push.disable}>
                    {t('inbox.settings.pushDisable')}
                </Button>
            </div>
            {test.data?.sent ? <p>{t('phone.push.testTip')}</p> : null}
        </>
    );
}
