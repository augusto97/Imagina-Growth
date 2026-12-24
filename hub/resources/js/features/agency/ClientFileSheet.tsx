import { LogIn } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SIDE_SECTIONS, SideSection } from '@/components/ui/side-section';
import { ClientPieces } from '@/features/agency-rollout/ClientPieces';
import { cn } from '@/lib/cn';
import { leaveFor } from '@/lib/unsaved';
import type { AgencyClient } from './api';
import { ClientPrice } from './earnings/ClientPrice';
import type { ClientMoney } from './earnings/useClientEarnings';

/**
 * La ficha de un cliente de la agencia (0.94.0): lo que se le cobra (solo para quien es dueño de la agencia) y lo que tiene de sus plantillas, en qué
 * versión y si la cambió. Cada tema es un `SideSection`; «Entrar» queda en el pie.
 */
export function ClientFileSheet({ client, money, onEnter, onClose }: { client: AgencyClient | null; money: ClientMoney; onEnter: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    // Un precio escrito y sin guardar: cerrar la ficha o entrar al cliente pregunta antes.
    const [unsaved, setUnsaved] = useState(false);
    const [changing, setChanging] = useState<string | null>(null);
    // «Poner precio» abre la ficha con el precio listo para escribir.
    const editing = client !== null && (money.queue !== null || changing === client.id);
    const close = () => {
        setChanging(null);
        onClose();
    };
    return (
        <Sheet open={client !== null} onOpenChange={(open) => (open ? undefined : close())}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-lg" dirty={unsaved}>
                <SheetHeader>
                    <SheetTitle>{client?.name}</SheetTitle>
                    <SheetDescription>{client?.account?.name ?? t('agencyRollout.file.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className={cn(SIDE_SECTIONS, 'igr:p-0 igr:[&>*]:px-5')}>
                    {client ? <ClientPrice key={client.id} client={client.id} money={money} editing={editing} onEditing={(on) => setChanging(on ? client.id : null)} onDirty={setUnsaved} /> : null}
                    {client ? (
                        <SideSection title={t('agencyRollout.file.title')} titleId="client-pieces">
                            <ClientPieces client={client.id} />
                        </SideSection>
                    ) : null}
                </SheetBody>
                <SheetFooter>
                    {/* Con el precio abierto, lo principal es guardarlo. */}
                    <Button variant={editing ? 'outline' : 'default'} onClick={() => leaveFor(onEnter)}>
                        <LogIn aria-hidden />
                        {t('agency.enter')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
