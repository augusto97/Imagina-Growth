import { Download, EllipsisVertical, MonitorDown, Share, Smartphone, SquarePlus, ToggleRight, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { guidedBrowser, type Device } from '@/lib/device';
import { installApp, useInstallState } from '@/lib/installApp';
import { shortAddress } from './model';
import { Step, STEP_BUTTON } from './Step';

/** Paso 1 de «App en el celular»: un botón donde el navegador lo permite y los pasos de cada uno donde no. */
export function InstallStep({ device }: { device: Device }) {
    const { t } = useTranslation();
    const state = useInstallState();
    const [asking, setAsking] = useState(false);
    const where = device === 'computer' ? 'computer' : 'phone';
    return (
        <Step index={0} status={state === 'inside' || state === 'installed' ? 'done' : 'current'} title={t('phone.install.title')}>
            {state === 'inside' ? <p>{t('phone.install.inside')}</p> : null}
            {state === 'installed' ? <p>{t(`phone.install.installed.${where}`)}</p> : null}
            {state === 'ready' || state === 'manual' ? <p>{t(`phone.install.help.${where}`)}</p> : null}
            {state === 'ready' ? (
                <Button
                    className={STEP_BUTTON}
                    loading={asking}
                    onClick={() => {
                        setAsking(true);
                        void installApp()
                            .catch(() => false)
                            .finally(() => setAsking(false));
                    }}
                >
                    <Download aria-hidden />
                    {t('phone.install.button')}
                </Button>
            ) : null}
            {state === 'manual' ? <Guide device={device} /> : null}
        </Step>
    );
}

/** Los pasos de cada navegador, con el dibujo de lo que hay que tocar (los nombres son los de Safari y Chrome en español). */
const GUIDE: Record<Device, { key: string; icon: LucideIcon }[]> = {
    iphone: [
        { key: 'share', icon: Share },
        { key: 'add', icon: SquarePlus },
        { key: 'confirm', icon: ToggleRight },
        { key: 'open', icon: Smartphone },
    ],
    android: [
        { key: 'menu', icon: EllipsisVertical },
        { key: 'install', icon: Download },
        { key: 'open', icon: Smartphone },
    ],
    computer: [
        { key: 'bar', icon: MonitorDown },
        { key: 'menu', icon: EllipsisVertical },
    ],
};

function Guide({ device }: { device: Device }) {
    const { t } = useTranslation();
    if (!guidedBrowser()) return <CopyField label={t(`phone.install.other.${device}`)} value={shortAddress()} />;
    return (
        <ol className="igr:space-y-3 igr:text-foreground">
            {GUIDE[device].map(({ key, icon: Icon }) => (
                <li key={key} className="igr:flex igr:items-start igr:gap-3">
                    <span aria-hidden className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:border igr:bg-muted/60 igr:text-primary">
                        <Icon className="igr:size-4" />
                    </span>
                    <span className="igr:min-w-0 igr:self-center">{t(`phone.install.steps.${device}.${key}`)}</span>
                </li>
            ))}
        </ol>
    );
}
