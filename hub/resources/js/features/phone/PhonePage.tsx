import { MessageCircle } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardHeading, CARD_ROWS } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { PageHeader } from '@/components/ui/page-header';
import { useCan } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { deviceKind, type Device } from '@/lib/device';
import { InstallStep } from './InstallStep';
import { PushStep } from './PushStep';
import { shortAddress } from './model';

/*
 * «App en el celular» (0.85.0): un solo lugar para instalar la app y activar las notificaciones, con dirección corta (`/celular`). En el
 * celular, dos pasos con su botón; en el computador, el QR para abrirla en el teléfono y los mismos pasos para ese computador.
 */
export function PhonePage() {
    const { t } = useTranslation();
    const device = deviceKind();
    return (
        <>
            <PageHeader title={t('nav.phone')} description={t('phone.subtitle')} />
            <div className="igr:max-w-2xl igr:space-y-4">
                {device === 'computer' ? <OnYourPhone /> : null}
                <Card className="igr:overflow-hidden">
                    {device === 'computer' ? <CardHeading title={t('phone.computer.title')} description={t('phone.computer.help')} /> : null}
                    <Steps device={device} />
                </Card>
                {device === 'computer' ? null : (
                    <Card>
                        <CardHeading title={t('phone.team.title')} description={t('phone.team.help')} />
                        <Address label={t('phone.team.address')} className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5" />
                    </Card>
                )}
            </div>
        </>
    );
}

/** El QR y la dirección corta: quien la abre entra con su cuenta y cae en esta misma pantalla. */
function OnYourPhone() {
    const { t } = useTranslation();
    const [failed, setFailed] = useState(false);
    return (
        <Card className="igr:flex igr:flex-wrap igr:gap-5 igr:p-4 igr:sm:gap-6 igr:sm:p-5">
            {failed ? null : (
                <img
                    src="/marca/app-qr.svg"
                    alt={t('phone.qr.alt')}
                    width={176}
                    height={176}
                    onError={() => setFailed(true)}
                    className="igr:size-44 igr:shrink-0 igr:rounded-xl igr:border igr:bg-white igr:p-2 igr:max-sm:mx-auto"
                />
            )}
            <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                <h2 className="igr:text-heading igr:font-semibold igr:text-foreground">{t('phone.qr.title')}</h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('phone.qr.help')}</p>
                <Address label={t('phone.qr.address')} className="igr:mt-4" />
            </div>
        </Card>
    );
}

function Address({ label, className }: { label: string; className?: string }) {
    const { t } = useTranslation();
    const url = shortAddress();
    return (
        <div className={cn('igr:space-y-3', className)}>
            <CopyField label={label} value={url} />
            <Button asChild variant="outline" size="sm">
                <a href={`https://wa.me/?text=${encodeURIComponent(`${t('phone.team.message')} ${url}`)}`} target="_blank" rel="noopener noreferrer">
                    <MessageCircle aria-hidden />
                    {t('phone.team.whatsapp')}
                </a>
            </Button>
        </div>
    );
}

function Steps({ device }: { device: Device }) {
    // Quien no atiende la bandeja no tiene notificaciones que recibir: solo instala la app.
    const attends = useCan('useInbox');
    return (
        <ol className={cn(CARD_ROWS, device !== 'computer' && 'igr:border-t-0')}>
            <InstallStep device={device} />
            {attends ? <PushStep device={device} /> : null}
        </ol>
    );
}
