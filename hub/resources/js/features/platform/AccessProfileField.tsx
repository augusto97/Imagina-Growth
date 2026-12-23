import { useTranslation } from 'react-i18next';
import { RolePicker } from '@/components/RolePicker';
import { Field } from '@/components/ui/field';
import { type AccessProfile, PROFILES } from './accessProfiles';

/**
 * «Perfil de acceso» con lo que puede hacer el elegido debajo (0.67.1; cada opción lo dice también en su lista). `agency` dice qué queda
 * en la cuenta de la agencia; siempre recuerda que ningún perfil entra a la Plataforma ni a otros clientes.
 */
export function AccessProfileField({
    id,
    value,
    onChange,
    options = PROFILES,
    agency = false,
    error,
}: {
    id: string;
    value: AccessProfile;
    onChange: (value: AccessProfile) => void;
    options?: readonly AccessProfile[];
    agency?: boolean;
    error?: string;
}) {
    const { t } = useTranslation();
    return (
        <Field
            id={id}
            label={t('platform.clients.profile.label')}
            error={error}
            hint={
                <span className="igr:block igr:space-y-1">
                    <span className="igr:block igr:text-foreground">{t(`roleHelp.${value}`)}</span>
                    {agency && (value === 'owner' || value === 'admin') ? <span className="igr:block">{t(`platform.clients.profile.agency.${value}`)}</span> : null}
                    <span className="igr:block">{t('platform.clients.profile.never')}</span>
                </span>
            }
        >
            {(field) => <RolePicker id={id} value={value} options={options} onChange={onChange} aria-describedby={field['aria-describedby']} invalid={field['aria-invalid'] === true} />}
        </Field>
    );
}
