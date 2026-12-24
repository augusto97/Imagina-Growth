import { LoaderCircle } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { fieldError } from '@/features/channels/shared';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { type MailProvider, useMailHost, useMailPeople } from './api';
import { looksLikeEmail, PROVIDERS, suggestName } from './model';

export interface MailboxDraft {
    email: string;
    /** null mientras no se escriba uno: se usa el que se propone. */
    name: string | null;
    /** null mientras no se elija: se usa el que se encuentre. */
    provider: MailProvider | null;
    /** `user:usr_…`, `team:itm_…` o vacío: las reglas de la bandeja. */
    to: string;
}

/** Dónde está el correo que se escribe: lo que eligió la persona o, si no, lo que dice su dominio. */
export function useMailPlace(draft: Pick<MailboxDraft, 'email' | 'provider'>, known: { email: string; provider: MailProvider | null } | null = null) {
    const { workspace } = useWorkspace();
    const email = draft.email.trim().toLowerCase();
    const written = useDebounced(email, 500);
    const same = known !== null && known.email === email;
    const complete = looksLikeEmail(email);
    const host = useMailHost(workspace.id, written, complete && written === email && !same);
    const found = same ? known.provider : written === email ? (host.data?.provider ?? null) : null;
    return {
        provider: draft.provider ?? found,
        found: found !== null && !same,
        checking: complete && !same && (written !== email || host.isFetching),
        /** Ya se miró, o no se pudo: se puede elegir a mano. */
        ready: same || (complete && written === email && (host.data !== undefined || host.isLoadingError)),
        receives: same ? true : written === email ? (host.data?.receives ?? null) : null,
    };
}

/** Los datos de una dirección: los pide el asistente al conectarla y se cambian después con los mismos campos. */
export function MailboxFields({
    draft,
    onChange,
    place,
    autoAssign,
    error,
}: {
    draft: MailboxDraft;
    onChange: (change: Partial<MailboxDraft>) => void;
    place: ReturnType<typeof useMailPlace>;
    autoAssign: boolean;
    error: unknown;
}) {
    const { t } = useTranslation();
    const domain = draft.email.trim().split('@')[1] ?? '';
    return (
        <div className="igr:space-y-4">
            <Field label={t('emailIn.field.email')} hint={t('emailIn.field.emailHint')} error={fieldError(error, 'public_address')}>
                {(field) => (
                    <Input
                        {...field}
                        type="email"
                        required
                        maxLength={190}
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        placeholder={t('emailIn.field.emailPlaceholder')}
                        value={draft.email}
                        // Otra dirección puede estar en otra parte: lo elegido a mano era de la anterior.
                        onChange={(e) => onChange({ email: e.target.value, provider: null })}
                    />
                )}
            </Field>
            <div aria-live="polite">
                {place.checking ? (
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                        <LoaderCircle className="igr:size-4 igr:animate-spin" aria-hidden />
                        {t('emailIn.where.checking')}
                    </p>
                ) : place.ready ? (
                    <div className="igr:space-y-3">
                        {place.receives === false ? <Callout tone="warning">{t('emailIn.where.noMail', { domain })}</Callout> : null}
                        <Field label={t('emailIn.field.where')} hint={place.provider === null ? (place.receives === false ? undefined : t('emailIn.where.unknown')) : place.found && draft.provider === null ? t('emailIn.where.found') : undefined}>
                            {(field) => <ProviderSelect {...field} value={place.provider} onChange={(provider) => onChange({ provider })} />}
                        </Field>
                    </div>
                ) : null}
            </div>
            <Field label={t('emailIn.field.name')} hint={t('emailIn.field.nameHint')} error={fieldError(error, 'name')}>
                {(field) => <Input {...field} required maxLength={120} placeholder={t('emailIn.field.namePlaceholder')} value={nameOf(draft, t)} onChange={(e) => onChange({ name: e.target.value })} />}
            </Field>
            <ToField value={draft.to} onChange={(to) => onChange({ to })} autoAssign={autoAssign} error={fieldError(error, 'to')} />
        </div>
    );
}

/** El nombre escrito o, mientras no se escriba uno, el que se propone por la dirección. */
export const nameOf = (draft: Pick<MailboxDraft, 'email' | 'name'>, t: ReturnType<typeof useTranslation>['t']): string =>
    draft.name ?? (looksLikeEmail(draft.email) ? suggestName(draft.email, (key) => t(`emailIn.names.${key}`, { defaultValue: '' })) : '');

export function ProviderSelect({ value, onChange, ...field }: { value: MailProvider | null; onChange: (provider: MailProvider) => void; id?: string; 'aria-label'?: string; className?: string }) {
    const { t } = useTranslation();
    return (
        <Select {...field} value={value ?? ''} onChange={(e) => onChange(e.target.value as MailProvider)}>
            {value === null ? <option value="">{t('emailIn.field.wherePick')}</option> : null}
            {PROVIDERS.map((p) => (
                <option key={p} value={p}>
                    {t(`emailIn.where.${p}`)}
                </option>
            ))}
        </Select>
    );
}

/** A quién le llega: una regla del reparto de siempre, solo para esta dirección. Con una sola persona en la bandeja no hay qué elegir. */
function ToField({ value, onChange, autoAssign, error }: { value: string; onChange: (to: string) => void; autoAssign: boolean; error: string | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { people, teams } = useMailPeople(workspace.id);
    if (value === '' && teams.length === 0 && people.length < 2) return null;
    return (
        <Field
            label={t('emailIn.field.to')}
            error={error}
            hint={
                value !== '' && !autoAssign ? (
                    <>
                        {t('emailIn.field.toOff')}{' '}
                        <Link to={`/w/${workspace.id}/ajustes?seccion=bandeja`} className="igr:font-medium igr:text-primary igr:underline igr:underline-offset-2">
                            {t('emailIn.field.toOffLink')}
                        </Link>
                    </>
                ) : undefined
            }
        >
            {(field) => (
                <Select {...field} value={value} onChange={(e) => onChange(e.target.value)}>
                    <option value="">{t('emailIn.field.toRules')}</option>
                    {teams.length > 0 ? (
                        <optgroup label={t('emailIn.field.teams')}>
                            {teams.map((team) => (
                                <option key={team.id} value={`team:${team.id}`}>
                                    {team.name}
                                </option>
                            ))}
                        </optgroup>
                    ) : null}
                    {people.length > 0 ? (
                        <optgroup label={t('emailIn.field.people')}>
                            {people.map((person) => (
                                <option key={person.id} value={`user:${person.id}`}>
                                    {person.name}
                                </option>
                            ))}
                        </optgroup>
                    ) : null}
                </Select>
            )}
        </Field>
    );
}
