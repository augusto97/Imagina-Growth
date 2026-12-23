import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { formatNumber } from '@/lib/format';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { ContactFilters, ContactSort } from '../api';
import type { Business } from '../business';
import { type ContactField, useContactFields } from '../fields';
import { DEFAULT_FILTERS, REACHES, WROTE_DAYS } from '../filters';
import { CONSENT_CHANNELS, LIFECYCLE_STAGES, RFM_SEGMENTS } from '../labels';
import { RELATIONSHIPS, useRelationshipTypes } from '../relationship';
import { relationshipLabel } from '../RelationshipMenu';

export interface GroupOption {
    id: string;
    name: string;
}

/**
 * «Filtros» de la lista de personas, en un cajón (derecha en el escritorio, abajo en el celular): cada cambio se aplica
 * al momento y el botón de abajo dice cuántas personas quedan. Los campos de texto se aplican al salir o con Enter.
 */
export function ContactFiltersSheet({
    open,
    onOpenChange,
    filters,
    onChange,
    business,
    sorts,
    groups,
    total,
    side,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    filters: ContactFilters;
    onChange: (patch: Partial<ContactFilters>) => void;
    business: Business;
    /** En el celular el orden va aquí (arriba no cabe). */
    sorts: ContactSort[] | null;
    groups: GroupOption[] | null;
    total: number | null;
    side: 'right' | 'bottom';
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [city, setCity] = useState(filters.city);
    const [tag, setTag] = useState(filters.tag);
    const types = useRelationshipTypes(workspace.id);
    const fields = useContactFields(workspace.id, open);
    const customTypes = (types.data?.data ?? []).filter((x) => !x.builtin);
    const fieldList = fields.data?.data ?? [];
    const text = (key: 'city' | 'tag', value: string) => {
        if (value.trim() !== filters[key]) {
            onChange({ [key]: value.trim() });
        }
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side={side} dirty={false} aria-describedby="contacts-filters-help">
                <SheetHeader>
                    <SheetTitle>{t('contacts.filtersPanel.title')}</SheetTitle>
                    <SheetDescription id="contacts-filters-help">{t('contacts.filtersPanel.description')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-4">
                    {sorts !== null ? (
                        <Field id="cf-sort" label={t('contacts.sort.label')}>
                            <Select id="cf-sort" value={sorts.includes(filters.sort) ? filters.sort : 'last_seen'} onChange={(e) => onChange({ sort: e.target.value as ContactSort })}>
                                {sorts.map((s) => (
                                    <option key={s} value={s}>
                                        {t(`contacts.sort.${s}`)}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    ) : null}
                    {groups !== null ? (
                        <Field id="cf-segment" label={t('contacts.filtersPanel.segment')}>
                            <Select id="cf-segment" value={filters.segment} onChange={(e) => onChange({ segment: e.target.value })}>
                                <option value="">{t('contacts.filtersPanel.anySegment')}</option>
                                {groups.map((g) => (
                                    <option key={g.id} value={g.id}>
                                        {g.name}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    ) : null}
                    <Field id="cf-wrote" label={t('contacts.filtersPanel.wrote')} help={t('contacts.filtersPanel.wroteHelp')}>
                        <Select id="cf-wrote" value={filters.wrote_days} onChange={(e) => onChange({ wrote_days: e.target.value })}>
                            <option value="">{t('contacts.filtersPanel.anyWrote')}</option>
                            {WROTE_DAYS.map((d) => (
                                <option key={d} value={d}>
                                    {t('contacts.filters.wrote', { count: Number(d) })}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field id="cf-relationship" label={t('contacts.filtersPanel.relationship')} help={t('contacts.filtersPanel.relationshipHelp')}>
                        <Select id="cf-relationship" value={filters.relationship} onChange={(e) => onChange({ relationship: e.target.value })}>
                            <option value="">{t('contacts.filtersPanel.anyRelationship')}</option>
                            {RELATIONSHIPS.map((r) => (
                                <option key={r} value={r}>
                                    {relationshipLabel(t, r)}
                                </option>
                            ))}
                            {customTypes.map((r) => (
                                <option key={r.key} value={r.key}>
                                    {r.name ?? relationshipLabel(t, r.key, customTypes)}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    {fieldList.length > 0 ? <FieldFilter fields={fieldList} field={filters.field} value={filters.field_value} onChange={onChange} /> : null}
                    <Field id="cf-reach" label={t('contacts.filtersPanel.reach')} help={t('contacts.filtersPanel.reachHelp')}>
                        <Select id="cf-reach" value={filters.reach} onChange={(e) => onChange({ reach: e.target.value as ContactFilters['reach'] })}>
                            <option value="">{t('contacts.filtersPanel.anyReach')}</option>
                            {REACHES.map((r) => (
                                <option key={r} value={r}>
                                    {t(`contacts.filters.reach.${r}`)}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field id="cf-consent" label={t('contacts.filtersPanel.consent')} help={t('contacts.filtersPanel.consentHelp')}>
                        <Select id="cf-consent" value={filters.consent} onChange={(e) => onChange({ consent: e.target.value as ContactFilters['consent'] })}>
                            <option value="">{t('contacts.filtersPanel.anyConsent')}</option>
                            {CONSENT_CHANNELS.map((c) => (
                                <option key={c} value={c}>
                                    {t(`contacts.consentChannels.${c}`)}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    {business.services ? (
                        <Field id="cf-temperature" label={t('contacts.filtersPanel.temperature')} help={t('contacts.filtersPanel.temperatureHelp')}>
                            <Select id="cf-temperature" value={filters.temperature} onChange={(e) => onChange({ temperature: e.target.value as ContactFilters['temperature'] })}>
                                <option value="">{t('contacts.filtersPanel.anyTemperature')}</option>
                                {(['hot', 'warm', 'cold'] as const).map((k) => (
                                    <option key={k} value={k}>
                                        {t(`contacts.temperature.${k}`)}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    ) : null}
                    {business.store ? (
                        <>
                            <Field id="cf-buyers" label={t('contacts.filters.buyers')}>
                                <Select id="cf-buyers" value={filters.buyers} onChange={(e) => onChange({ buyers: e.target.value as ContactFilters['buyers'] })}>
                                    <option value="">{t('contacts.filters.anyBuyer')}</option>
                                    <option value="1">{t('contacts.filters.buyersOnly')}</option>
                                    <option value="0">{t('contacts.filters.nonBuyers')}</option>
                                </Select>
                            </Field>
                            <Field id="cf-rfm" label={t('contacts.filtersPanel.rfm')} help={t('contacts.filtersPanel.rfmHelp')}>
                                <Select id="cf-rfm" value={filters.rfm_segment} onChange={(e) => onChange({ rfm_segment: e.target.value })}>
                                    <option value="">{t('contacts.filters.anyRfm')}</option>
                                    {RFM_SEGMENTS.map((s) => (
                                        <option key={s} value={s}>
                                            {t(`contacts.rfm.${s}`)}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                        </>
                    ) : null}
                    <Field id="cf-city" label={t('contacts.filters.city')}>
                        <Input
                            id="cf-city"
                            value={city}
                            maxLength={120}
                            placeholder={t('contacts.filtersPanel.cityPlaceholder')}
                            onChange={(e) => setCity(e.target.value)}
                            onBlur={() => text('city', city)}
                            onKeyDown={(e) => e.key === 'Enter' && text('city', city)}
                        />
                    </Field>
                    <Field id="cf-stage" label={t('contacts.filtersPanel.stage')}>
                        <Select id="cf-stage" value={filters.stage} onChange={(e) => onChange({ stage: e.target.value })}>
                            <option value="">{t('contacts.filters.anyStage')}</option>
                            {LIFECYCLE_STAGES.map((s) => (
                                <option key={s} value={s}>
                                    {t(`stages.${s}`)}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field id="cf-tag" label={t('contacts.filters.tag')}>
                        <Input
                            id="cf-tag"
                            value={tag}
                            maxLength={40}
                            placeholder={t('contacts.filtersPanel.tagPlaceholder')}
                            onChange={(e) => setTag(e.target.value)}
                            onBlur={() => text('tag', tag)}
                            onKeyDown={(e) => e.key === 'Enter' && text('tag', tag)}
                        />
                    </Field>
                </SheetBody>
                <SheetFooter className="igr:justify-between">
                    <Button
                        variant="ghost"
                        onClick={() => {
                            setCity('');
                            setTag('');
                            onChange({ ...DEFAULT_FILTERS, q: filters.q, sort: filters.sort });
                        }}
                    >
                        {t('contacts.filters.clear')}
                    </Button>
                    <Button onClick={() => onOpenChange(false)}>
                        {total === null ? t('contacts.filtersPanel.done') : t('contacts.filtersPanel.see', { count: total, formatted: formatNumber(total, workspace.locale) })}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

/**
 * Un campo propio del contacto (K13): sin valor, quienes tienen el dato; con valor, según su tipo (una opción, sí o no,
 * un número, una fecha o un texto que lo contenga). El texto y el número se aplican al salir o con Enter.
 */
function FieldFilter({
    fields,
    field,
    value,
    onChange,
}: {
    fields: ContactField[];
    field: string;
    value: string;
    onChange: (patch: Partial<ContactFilters>) => void;
}) {
    const { t } = useTranslation();
    const chosen = fields.find((f) => f.key === field) ?? null;
    const [draft, setDraft] = useState(value);
    const commit = (next: string) => {
        if (next.trim() !== value) onChange({ field_value: next.trim() });
    };
    return (
        <div className="igr:space-y-2">
            <Field id="cf-field" label={t('contacts.filtersPanel.field')} help={t('contacts.filtersPanel.fieldHelp')}>
                <Select
                    id="cf-field"
                    value={chosen ? field : ''}
                    onChange={(e) => {
                        setDraft('');
                        onChange({ field: e.target.value, field_value: '' });
                    }}
                >
                    <option value="">{t('contacts.filtersPanel.anyField')}</option>
                    {fields.map((f) => (
                        <option key={f.key} value={f.key}>
                            {f.label}
                        </option>
                    ))}
                </Select>
            </Field>
            {chosen ? (
                <Field id="cf-field-value" label={t('contacts.filtersPanel.fieldValue', { name: chosen.label })}>
                    {chosen.type === 'enum' || chosen.type === 'bool' ? (
                        <Select id="cf-field-value" value={value} onChange={(e) => onChange({ field_value: e.target.value })}>
                            <option value="">{t('contacts.filtersPanel.fieldAny')}</option>
                            {chosen.type === 'bool' ? (
                                <>
                                    <option value="1">{t('contacts.filtersPanel.yes')}</option>
                                    <option value="0">{t('contacts.filtersPanel.no')}</option>
                                </>
                            ) : (
                                (chosen.options ?? []).map((o) => (
                                    <option key={o} value={o}>
                                        {o}
                                    </option>
                                ))
                            )}
                        </Select>
                    ) : chosen.type === 'number' ? (
                        <MoneyInput id="cf-field-value" currency={null} allowNegative value={draft} onValueChange={setDraft} onBlur={() => commit(draft)} onKeyDown={(e) => e.key === 'Enter' && commit(draft)} />
                    ) : (
                        <Input
                            id="cf-field-value"
                            type={chosen.type === 'date' ? 'date' : 'text'}
                            value={draft}
                            maxLength={200}
                            placeholder={chosen.type === 'text' ? t('contacts.filtersPanel.fieldContains') : undefined}
                            onChange={(e) => {
                                setDraft(e.target.value);
                                if (chosen.type === 'date') commit(e.target.value);
                            }}
                            onBlur={() => commit(draft)}
                            onKeyDown={(e) => e.key === 'Enter' && commit(draft)}
                        />
                    )}
                </Field>
            ) : null}
        </div>
    );
}

function Field({ id, label, help, children }: { id: string; label: string; help?: string; children: ReactNode }) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}
