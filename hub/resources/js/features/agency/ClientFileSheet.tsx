import { LogIn } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SIDE_SECTIONS, SideSection } from '@/components/ui/side-section';
import { ClientPieces } from '@/features/agency-rollout/ClientPieces';
import { cn } from '@/lib/cn';
import type { AgencyClient } from './api';

/**
 * La ficha de un cliente de la agencia (0.94.0): lo que tiene de sus plantillas, en qué versión y si la cambió. Cada tema es un `SideSection`;
 * «Entrar» queda en el pie.
 */
export function ClientFileSheet({ client, onEnter, onClose }: { client: AgencyClient | null; onEnter: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Sheet open={client !== null} onOpenChange={(open) => (open ? undefined : onClose())}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-lg" dirty={false}>
                <SheetHeader>
                    <SheetTitle>{client?.name}</SheetTitle>
                    <SheetDescription>{client?.account?.name ?? t('agencyRollout.file.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className={cn(SIDE_SECTIONS, 'igr:p-0 igr:[&>*]:px-5')}>
                    {client ? (
                        <SideSection title={t('agencyRollout.file.title')} titleId="client-pieces">
                            <ClientPieces client={client.id} />
                        </SideSection>
                    ) : null}
                </SheetBody>
                <SheetFooter>
                    <Button onClick={onEnter}>
                        <LogIn aria-hidden />
                        {t('agency.enter')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
