import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Label } from '@/components/ui/label';
import { type ContactHit, ContactPicker } from '@/features/contacts/ContactPicker';
import { useWorkspace } from '@/hooks/useWorkspace';
import { contactChargesQuery } from './api';
import { ChargeDialog } from './ChargeDialog';

/**
 * «Nuevo cobro» (0.84.0): «Cobrar» sin entrar antes a un chat o a un lead. Se elige a quién y, si tiene un chat que se puede abrir,
 * el enlace sale por ahí; si no, queda para copiarlo o compartirlo. Lo abren «Cobros» y ⌘K.
 */
export function NewChargeDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const [person, setPerson] = useState<ContactHit | null>(null);
    const charges = useQuery({ ...contactChargesQuery(workspace.id, person?.id ?? ''), enabled: person !== null });
    const hasChat = charges.data?.has_chat ?? false;
    return (
        <ChargeDialog
            open
            onOpenChange={(open) => (open ? undefined : onClose())}
            source={person ? { kind: 'contact', id: person.id } : null}
            provider={charges.data?.provider ?? null}
            currency={charges.data?.currency ?? null}
            hasChat={hasChat}
            // Mientras se sabe si tiene un chat: antes, tocar rápido crearía el enlace sin mandarlo.
            wait={person !== null && charges.isPending}
            who={(problem) => (
                <div>
                    <Label htmlFor={id}>{t('payments.charge.who')}</Label>
                    <ContactPicker id={id} value={person} onChange={setPerson} canAdd={workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads')} />
                    {problem}
                    {charges.data && !hasChat ? <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('payments.charge.noChat')}</p> : null}
                </div>
            )}
        />
    );
}
