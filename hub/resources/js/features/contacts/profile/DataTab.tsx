import { GitMerge, Plus, Settings2, Sparkles, Trash2 } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardFooter, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useContactAbilities } from '../abilities';
import { addressConflict, type ContactProfile, type ContactUpdate, useUpdateContact } from '../api';
import { errorMessage } from '../errors';
import { fieldInput, fieldValue, type ProfileField } from '../fields';
import { MergeDialog } from './MergeDialog';

const ContactFieldsDialog = lazy(() => import('../ContactFieldsDialog'));

interface AttributeRow {
    key: string;
    value: string;
    original: unknown;
}

const KEY_PATTERN = /^[a-z0-9_]{1,40}$/;

function display(value: unknown): string {
    if (value === null || value === undefined) {
        return '';
    }
    if (typeof value === 'string') {
        return value;
    }
    if (typeof value === 'number' || typeof value === 'boolean') {
        return String(value);
    }
    return JSON.stringify(value);
}

/**
 * Atributos personalizados: conserva el tipo original de lo que no se tocó. `defined` son las claves de los campos
 * propios (0.24.0): una fila libre no puede usarlas (van en su campo).
 */
export function buildAttributes(rows: readonly AttributeRow[], defined: ReadonlySet<string> = new Set()): { attributes: Record<string, unknown>; invalid: string[] } {
    const attributes: Record<string, unknown> = {};
    const invalid: string[] = [];
    for (const row of rows) {
        const key = row.key.trim();
        if (key === '' && row.value.trim() === '') {
            continue;
        }
        if (!KEY_PATTERN.test(key) || key in attributes || defined.has(key)) {
            invalid.push(key === '' ? '·' : key);
            continue;
        }
        attributes[key] = row.value === display(row.original) && row.original !== undefined ? row.original : row.value.trim();
    }
    return { attributes, invalid };
}

/** Los valores de los campos propios con su tipo (los vacíos no se mandan: el hub los quita). */
export function definedAttributes(fields: readonly ProfileField[], values: Readonly<Record<string, string>>): Record<string, unknown> {
    const out: Record<string, unknown> = {};
    for (const field of fields) {
        const value = fieldValue(field, values[field.key] ?? '');
        if (value !== undefined) out[field.key] = value;
    }
    return out;
}

export function DataTab({ profile }: { profile: ContactProfile }) {
    const { t } = useTranslation();
    const can = useContactAbilities();
    const { workspace } = useWorkspace();
    const update = useUpdateContact(workspace.id, profile.id);
    const initial = {
        first_name: profile.first_name ?? '',
        last_name: profile.last_name ?? '',
        phone: profile.phone ?? '',
        email: profile.email ?? '',
        city: profile.city ?? '',
        region_code: profile.region_code ?? '',
        birthday: profile.birthday ?? '',
        renewal_at: profile.renewal_at ?? '',
    };
    const [fields, setFields] = useState(initial);
    const fieldsDefined = profile.custom_fields ?? [];
    const definedKeys = new Set(fieldsDefined.map((f) => f.key));
    const [values, setValues] = useState<Record<string, string>>(() => Object.fromEntries(fieldsDefined.map((f) => [f.key, fieldInput(profile.custom_attributes[f.key])])));
    const [rows, setRows] = useState<AttributeRow[]>(() =>
        Object.entries(profile.custom_attributes)
            .filter(([key]) => !definedKeys.has(key))
            .map(([key, value]) => ({ key, value: display(value), original: value })),
    );
    const [attrError, setAttrError] = useState<string | null>(null);
    const [managing, setManaging] = useState(false);
    const [merging, setMerging] = useState(false);
    const fieldErrors = isApiError(update.error) ? update.error.fieldErrors : {};
    const conflict = addressConflict(update.error);
    const readOnly = !can.edit;

    /** El teléfono y el correo, solo si cambiaron: quien los ve tapados no manda los asteriscos al guardar lo demás. */
    const addresses = (): ContactUpdate => ({
        ...(fields.phone.trim() !== initial.phone ? { phone: fields.phone.trim() || null } : {}),
        ...(fields.email.trim() !== initial.email ? { email: fields.email.trim() || null } : {}),
    });

    const send = (data: ContactUpdate) =>
        update.mutate(data, {
            onSuccess: (saved) => {
                setFields((f) => ({ ...f, phone: saved.phone ?? '', email: saved.email ?? '' }));
                toast.success(t('contacts.data.saved'));
            },
            onError: (error) => toast.error(errorMessage(error, t)),
        });

    /** Ya unidos, el dato es de esta persona: se guarda lo que había quedado a medias (sin tocar lo que trajo el otro perfil). */
    const saveAfterMerge = () => {
        const pending: Record<string, string | null> = {};
        for (const key of ['first_name', 'last_name', 'city', 'region_code', 'birthday', 'renewal_at'] as const) {
            if (fields[key].trim() !== initial[key]) pending[key] = fields[key].trim() || null;
        }
        send({ ...pending, ...addresses() });
    };

    const save = () => {
        const { attributes, invalid } = buildAttributes(rows, definedKeys);
        if (invalid.length > 0) {
            setAttrError(t('contacts.data.invalidKeys', { keys: invalid.join(', ') }));
            return;
        }
        setAttrError(null);
        send({
            ...addresses(),
            first_name: fields.first_name.trim() || null,
            last_name: fields.last_name.trim() || null,
            city: fields.city.trim() || null,
            region_code: fields.region_code.trim() || null,
            birthday: fields.birthday || null,
            renewal_at: fields.renewal_at || null,
            custom_attributes: { ...attributes, ...definedAttributes(fieldsDefined, values) },
        });
    };

    const text = (name: keyof typeof initial, label: string, type = 'text', inputMode?: 'tel' | 'email') => (
        <div className="igr:space-y-1.5">
            <Label htmlFor={`contact-${name}`}>{label}</Label>
            <Input
                id={`contact-${name}`}
                type={type}
                inputMode={inputMode}
                autoComplete="off"
                value={fields[name]}
                readOnly={readOnly}
                aria-invalid={fieldErrors[name] ? true : undefined}
                onChange={(e) => setFields({ ...fields, [name]: e.target.value })}
            />
            <FieldError message={fieldErrors[name]} />
        </div>
    );

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                save();
            }}
        >
            <Card>
                <CardHeader>
                    <CardTitle as="h3">{t('contacts.data.personal')}</CardTitle>
                    <CardDescription>{t('contacts.data.personalHelp')}</CardDescription>
                </CardHeader>
                <CardContent className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {text('first_name', t('contacts.data.firstName'))}
                    {text('last_name', t('contacts.data.lastName'))}
                    {/* `inputMode` y no `type="email"`: a quien ve el correo tapado, el navegador le daría por inválidos los asteriscos. */}
                    {text('phone', t('contacts.data.phone'), 'text', 'tel')}
                    {text('email', t('contacts.data.email'), 'text', 'email')}
                    {conflict ? (
                        <Callout
                            tone="warning"
                            className="igr:sm:col-span-2"
                            title={t(`contacts.data.taken.${conflict.field}`)}
                            action={
                                conflict.contact ? (
                                    <Button type="button" size="sm" variant="outline" onClick={() => setMerging(true)}>
                                        <GitMerge aria-hidden />
                                        {t('contacts.data.taken.merge')}
                                    </Button>
                                ) : undefined
                            }
                        >
                            {conflict.contact ? (
                                <p>
                                    {t('contacts.data.taken.who')}{' '}
                                    <Link to={`/w/${workspace.id}/contactos/${conflict.contact.id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                                        {conflict.contact.name || t('contacts.noName')}
                                    </Link>
                                    {'. '}
                                    {t('contacts.data.taken.help')}
                                </p>
                            ) : (
                                <p>{t('contacts.data.taken.askAdmin')}</p>
                            )}
                        </Callout>
                    ) : null}
                    {text('city', t('contacts.data.city'))}
                    {text('region_code', t('contacts.data.region'))}
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="contact-country">{t('contacts.data.country')}</Label>
                        <Input id="contact-country" value={profile.country ? t(`countries.${profile.country}`, { defaultValue: profile.country }) : '—'} readOnly disabled />
                    </div>
                    {text('birthday', t('contacts.data.birthday'), 'date')}
                    {text('renewal_at', t('contacts.data.renewalAt'), 'date')}
                    <p className="igr:text-caption igr:text-muted-foreground igr:sm:col-span-2">{t('contacts.data.identifiersHelp')}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                        <div className="igr:min-w-0">
                            <CardTitle as="h3">{t('contacts.data.fieldsTitle')}</CardTitle>
                            <CardDescription>{t('contacts.data.fieldsHelp')}</CardDescription>
                        </div>
                        <Button type="button" variant="outline" size="sm" onClick={() => setManaging(true)}>
                            <Settings2 aria-hidden />
                            {t('contacts.data.manageFields')}
                        </Button>
                    </div>
                </CardHeader>
                <CardContent className="igr:space-y-4">
                    {fieldsDefined.length === 0 ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.data.noFields')}</p>
                    ) : (
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            {fieldsDefined.map((field) => (
                                <DefinedField
                                    key={field.key}
                                    field={field}
                                    value={values[field.key] ?? ''}
                                    readOnly={readOnly}
                                    byAi={profile.ai_filled?.[field.key] !== undefined}
                                    error={fieldErrors[`custom_attributes.${field.key}`]}
                                    onChange={(v) => setValues({ ...values, [field.key]: v })}
                                />
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle as="h3">{t('contacts.data.custom')}</CardTitle>
                    <CardDescription>{t('contacts.data.customHelp')}</CardDescription>
                </CardHeader>
                <CardContent className="igr:space-y-2">
                    {rows.length === 0 && <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.data.noCustom')}</p>}
                    {rows.map((row, i) => (
                        <div key={i} className="igr:flex igr:items-center igr:gap-2">
                            <Input
                                aria-label={t('contacts.data.key')}
                                placeholder={t('contacts.data.keyPlaceholder')}
                                className="igr:w-48 igr:font-mono igr:text-caption"
                                value={row.key}
                                readOnly={readOnly}
                                onChange={(e) => setRows(rows.map((r, j) => (j === i ? { ...r, key: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') } : r)))}
                            />
                            <Input
                                aria-label={t('contacts.data.value')}
                                placeholder={t('contacts.data.valuePlaceholder')}
                                value={row.value}
                                readOnly={readOnly}
                                onChange={(e) => setRows(rows.map((r, j) => (j === i ? { ...r, value: e.target.value } : r)))}
                            />
                            {!readOnly && (
                                <Button type="button" variant="ghost" size="icon" aria-label={t('contacts.data.removeAttribute')} onClick={() => setRows(rows.filter((_, j) => j !== i))}>
                                    <Trash2 />
                                </Button>
                            )}
                        </div>
                    ))}
                    <FieldError message={attrError ?? fieldErrors.custom_attributes} />
                    {!readOnly && (
                        <Button type="button" variant="ghost" size="sm" onClick={() => setRows([...rows, { key: '', value: '', original: undefined }])}>
                            <Plus />
                            {t('contacts.data.addAttribute')}
                        </Button>
                    )}
                </CardContent>
                {!readOnly && (
                    <CardFooter className="igr:justify-end">
                        <Button type="submit" loading={update.isPending}>
                            {t('common.save')}
                        </Button>
                    </CardFooter>
                )}
            </Card>
            {merging && conflict?.contact ? (
                <MergeDialog profile={profile} open preset={conflict.contact} onOpenChange={(open) => !open && setMerging(false)} onMerged={saveAfterMerge} />
            ) : null}
            {managing ? (
                <Suspense fallback={null}>
                    <ContactFieldsDialog onClose={() => setManaging(false)} />
                </Suspense>
            ) : null}
        </form>
    );
}

/** Un campo propio con el control de su tipo y, si lo guardó la IA desde un chat, la marca «IA». */
function DefinedField({ field, value, readOnly, byAi, error, onChange }: { field: ProfileField; value: string; readOnly: boolean; byAi: boolean; error?: string; onChange: (v: string) => void }) {
    const { t } = useTranslation();
    const id = `contact-field-${field.key}`;
    const common = { id, 'aria-invalid': error ? true : undefined } as const;
    const options = field.type === 'enum' ? [...(field.options ?? []), ...(value !== '' && !(field.options ?? []).includes(value) ? [value] : [])] : [];
    return (
        <div className="igr:space-y-1.5">
            <div className="igr:flex igr:items-center igr:gap-2">
                <Label htmlFor={id}>{field.label}</Label>
                {byAi ? (
                    <Badge variant="brand" title={t('contacts.data.byAiHelp')}>
                        <Sparkles className="igr:size-3" aria-hidden />
                        {t('contacts.data.byAi')}
                    </Badge>
                ) : null}
            </div>
            {field.type === 'bool' || field.type === 'enum' ? (
                <Select {...common} value={value} disabled={readOnly} onChange={(e) => onChange(e.target.value)}>
                    <option value="">{t('contacts.data.noValue')}</option>
                    {field.type === 'bool' ? (
                        <>
                            <option value="true">{t('contacts.data.yes')}</option>
                            <option value="false">{t('contacts.data.no')}</option>
                        </>
                    ) : (
                        options.map((o) => (
                            <option key={o} value={o}>
                                {o}
                            </option>
                        ))
                    )}
                </Select>
            ) : field.type === 'number' ? (
                <MoneyInput {...common} currency={null} allowNegative value={value} readOnly={readOnly} onValueChange={onChange} />
            ) : (
                <Input
                    {...common}
                    type={field.type === 'date' ? 'date' : 'text'}
                    maxLength={field.type === 'text' ? 120 : undefined}
                    value={value}
                    readOnly={readOnly}
                    onChange={(e) => onChange(e.target.value)}
                />
            )}
            <FieldError message={error} />
        </div>
    );
}
