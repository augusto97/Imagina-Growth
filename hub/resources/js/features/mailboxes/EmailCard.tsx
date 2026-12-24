import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { ChannelAccount, ChannelsResponse } from '@/features/channels/api';
import { EmailSheet } from '@/features/connections/Sheets';
import type { Mailboxes } from './api';
import { ReceivePanel } from './ReceivePanel';

export type EmailPart = 'send' | 'receive';

/**
 * La tarjeta del correo (0.96.0): «Enviar», lo de siempre con su guía, y «Recibir», los correos de los clientes en la bandeja. Van en
 * pestañas para que nadie las confunda: se conectan distinto. Mientras la plataforma no pueda recibir, la tarjeta es la de antes.
 */
export function EmailCard({
    accounts,
    meta,
    boxes,
    part,
    onPart,
    guide,
}: {
    accounts: ChannelAccount[];
    meta: ChannelsResponse['meta'] | undefined;
    boxes: Mailboxes | undefined;
    part: EmailPart;
    onPart: (part: EmailPart) => void;
    guide: ReactNode;
}) {
    const { t } = useTranslation();
    const sending = (
        <>
            {guide}
            <EmailSheet accounts={accounts} meta={meta} />
        </>
    );
    if (boxes === undefined || (!boxes.ready && boxes.data.length === 0)) return sending;
    return (
        <Tabs value={part} onValueChange={(next) => onPart(next === 'receive' ? 'receive' : 'send')}>
            <TabsList aria-label={t('emailIn.tabs.label')}>
                <TabsTrigger value="send">{t('emailIn.tabs.send')}</TabsTrigger>
                <TabsTrigger value="receive">{t('emailIn.tabs.receive')}</TabsTrigger>
            </TabsList>
            <TabsContent value="send">{sending}</TabsContent>
            <TabsContent value="receive">
                <ReceivePanel canReply={accounts.some((a) => a.channel === 'email' && a.status === 'active')} onConnectSending={() => onPart('send')} />
            </TabsContent>
        </Tabs>
    );
}
