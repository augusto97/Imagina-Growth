import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { GuestPerson } from './types';

export const EMPTY_GUEST: GuestPerson = { name: '', channel: 'whatsapp', contact: '' };

/** Lo que falta escribir, antes de mandarlo; si el contacto sirve lo dice el servidor. */
export function checkGuest(t: TFunction, guest: GuestPerson): Record<string, string> {
    return {
        ...(guest.name.trim() === '' ? { name: t('approvals.guest.nameMissing') } : {}),
        ...(guest.contact.trim() === '' ? { contact: t(`approvals.guest.${guest.channel}Missing`) } : {}),
    };
}

/** Alguien sin cuenta que aprueba (0.94.0): su nombre y por dónde le llega el enlace. `canEmail`: la plataforma puede mandar correos. */
export function GuestFields({ value: g, errors = {}, canEmail = true, onChange }: { value: GuestPerson; errors?: { name?: string | undefined; contact?: string | undefined }; canEmail?: boolean; onChange: (guest: GuestPerson) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const whatsapp = g.channel === 'whatsapp';
    return (
        <div className="igr:space-y-3">
            <Field label={t('approvals.guest.name')} error={errors.name}>
                {(field) => <Input {...field} value={g.name} maxLength={80} autoComplete="off" onChange={(e) => onChange({ ...g, name: e.target.value })} />}
            </Field>
            <SegmentedControl
                label={t('approvals.guest.channel')}
                value={g.channel}
                // El contacto es de cada canal: un número no sirve de correo.
                onChange={(channel) => onChange({ ...g, channel, contact: '' })}
                options={[
                    { value: 'whatsapp', label: 'WhatsApp' },
                    { value: 'email', label: t('approvals.guest.byEmail') },
                ]}
            />
            <Field label={t(`approvals.guest.${g.channel}`)} hint={whatsapp ? t('approvals.guest.whatsappHint') : t(`approvals.guest.${canEmail ? 'emailHint' : 'emailHintManual'}`, { business: workspace.name })} error={errors.contact}>
                {(field) => (
                    <Input
                        {...field}
                        key={g.channel}
                        type={whatsapp ? 'tel' : 'email'}
                        inputMode={whatsapp ? 'tel' : 'email'}
                        autoComplete="off"
                        maxLength={190}
                        value={g.contact}
                        placeholder={t(`approvals.guest.${g.channel}Example`)}
                        onChange={(e) => onChange({ ...g, contact: e.target.value })}
                    />
                )}
            </Field>
        </div>
    );
}
