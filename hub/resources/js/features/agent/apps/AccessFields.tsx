import { useEffect, useId, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { APP_LIMITS, type AppNeeds, type AppService } from './apps';

/*
 * Lo que se pega para entrar a una app: su enlace, su clave o las dos (0.90.0). Lo usan conectar una y cambiarle la clave. La clave nunca se ve
 * escrita, ni la ofrece guardar el navegador como si fuera la de esta página.
 */

export interface Access {
    link: string;
    key: string;
    /** El encabezado en que va la clave, si esa app no usa el de siempre. */
    header: string;
}

export const EMPTY_ACCESS: Access = { link: '', key: '', header: '' };

const SECRET = { type: 'password', autoComplete: 'new-password', spellCheck: false } as const;

export function AccessFields({ service, name, access, onChange, show, needs = null, errors, changing = false }: {
    service: AppService;
    name: string | null;
    access: Access;
    onChange: (patch: Partial<Access>) => void;
    show: { link: boolean; key: boolean; keyRequired: boolean; header: boolean };
    /** La app dijo que pide una clave: el campo se abre y se dice por qué. */
    needs?: AppNeeds | null;
    errors: { link?: string; key?: string; header?: string };
    /** Se cambia la de una que ya está conectada: lo que quede vacío sigue como estaba. */
    changing?: boolean;
}) {
    const { t } = useTranslation();
    const id = useId();
    const key = useRef<HTMLInputElement>(null);
    const asked = needs?.needs === 'key';
    useEffect(() => {
        if (asked) key.current?.focus();
    }, [asked]);
    const zapier = service === 'zapier';
    // Zapier acepta en el mismo campo la clave o el enlace completo: lo que no sirvió puede venir de cualquiera de los dos.
    const keyError = zapier ? (errors.key ?? errors.link) : errors.key;
    return (
        <>
            {show.link ? (
                <Field id={`${id}-link`} label={name === null ? t('agentApps.fields.link') : t('agentApps.fields.linkOf', { name })} error={errors.link} hint={changing ? t('agentApps.accessBox.linkHelp') : undefined}>
                    {(field) => (
                        <Input {...field} value={access.link} onChange={(e) => onChange({ link: e.target.value })} maxLength={APP_LIMITS.link} inputMode="url" autoComplete="off" autoCapitalize="none" spellCheck={false} placeholder="https://…" />
                    )}
                </Field>
            ) : null}
            {show.key ? (
                <div className="igr:space-y-3">
                    {asked ? <Callout tone="info">{t('agentApps.fields.keyNeeded', { name: needs.name })}</Callout> : null}
                    <Field
                        id={`${id}-key`}
                        label={changing ? t('agentApps.accessBox.keyNew') : name === null ? t('agentApps.fields.key') : t('agentApps.fields.keyOf', { name })}
                        optional={!show.keyRequired && !changing}
                        error={keyError}
                        hint={zapier ? t('agentApps.fields.zapierKeyHelp') : changing ? t('agentApps.accessBox.keyNewHelp') : service === 'notion' ? t('agentApps.fields.notionKey') : t('agentApps.fields.keyHelp')}
                    >
                        {(field) => <Input {...field} {...SECRET} ref={key} value={access.key} onChange={(e) => onChange({ key: e.target.value })} maxLength={APP_LIMITS.link} />}
                    </Field>
                    {show.header ? (
                        <InlineFold label={t('agentApps.fields.headerFold')} defaultOpen={errors.header !== undefined}>
                            <Field id={`${id}-header`} className="igr:mt-2" label={t('agentApps.fields.header')} error={errors.header} hint={t('agentApps.fields.headerHelp')}>
                                {(field) => <Input {...field} value={access.header} onChange={(e) => onChange({ header: e.target.value })} maxLength={APP_LIMITS.header} autoComplete="off" autoCapitalize="none" spellCheck={false} placeholder="X-Api-Key" />}
                            </Field>
                        </InlineFold>
                    ) : null}
                </div>
            ) : null}
        </>
    );
}
