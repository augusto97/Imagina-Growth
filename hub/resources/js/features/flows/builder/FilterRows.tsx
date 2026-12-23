import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { ListInput } from '@/components/ui/list-input';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { businessValues, type EventProp, eventProps, OPERATORS } from '../eventProps';
import type { Filter, FlowOptions } from '../types';

const OTHER = '__other';
/** Los operadores del modo avanzado («Otro dato»), los de siempre. */
const ALL_OPERATORS = ['eq', 'neq', 'gte', 'lte', 'in', 'contains', 'starts_with', 'exists'];

const text = (v: Filter['value']): string => (Array.isArray(v) ? v.join(', ') : v === null || v === undefined ? '' : String(v));
const many = (v: Filter['value']): string[] => (Array.isArray(v) ? v.map(String) : v ? [String(v)] : []);
const isMany = (op: string) => op === 'in' || op === 'not_in';

/** Un filtro nuevo para ese dato, con la comparación que se usa más. */
function fresh(p: EventProp | undefined): Filter {
    if (p === undefined) return { prop: '', operator: 'eq', value: '' };
    return p.kind === 'yesno' ? { prop: p.prop, operator: 'eq', value: '1' } : { prop: p.prop, operator: OPERATORS[p.kind][0] ?? 'eq', value: '' };
}

/** Al cambiar la comparación, el valor pasa de uno a varios (o al revés) sin perderse. */
function withOperator(f: Filter, operator: string): Filter {
    return { ...f, operator, value: isMany(operator) ? many(f.value) : (many(f.value)[0] ?? '') };
}

interface Props {
    value: Filter[];
    onChange: (f: Filter[]) => void;
    disabled: boolean;
    /** El evento que se filtra: decide qué datos se ofrecen en palabras. */
    event?: string | null;
    options?: FlowOptions;
}

/**
 * Filtros opcionales sobre los datos de un evento. Desde la 0.81.0 el dato se elige de una lista en palabras («Forma de
 * pago», «Total del pedido») y su valor también; «Otro dato» deja escribir el nombre técnico, como antes.
 */
export function FilterRows({ value, onChange, disabled, event, options }: Props) {
    const { t } = useTranslation();
    const props = eventProps(event);
    // «Otro dato» recién elegido: sin nombre todavía no se distingue de un filtro vacío.
    const [others, setOthers] = useState<number[]>([]);
    const set = (i: number, next: Filter) => onChange(value.map((f, j) => (j === i ? next : f)));
    const label = (p: string) => t(`flows.eventProps.${p.replace(/\./g, '_')}`, { defaultValue: p });

    return (
        <div className="igr:space-y-2">
            {value.map((f, i) => {
                const known = props.find((p) => p.prop === f.prop);
                const advanced = known === undefined && (props.length === 0 || f.prop !== '' || others.includes(i));
                return (
                    // En el panel angosto: el dato ocupa la primera línea; la comparación, el valor y quitar, la segunda.
                    <div key={i} className="igr:grid igr:grid-cols-[minmax(0,auto)_minmax(0,1fr)_auto] igr:items-start igr:gap-1.5 igr:rounded-md igr:border igr:p-1.5">
                        {props.length > 0 ? (
                            <Select
                                className="igr:col-span-3"
                                aria-label={t('flows.config.filterProp')}
                                value={known?.prop ?? (advanced ? OTHER : '')}
                                disabled={disabled}
                                onChange={(e) => {
                                    const other = e.target.value === OTHER;
                                    setOthers((list) => (other ? [...list, i] : list.filter((x) => x !== i)));
                                    set(i, fresh(props.find((p) => p.prop === e.target.value)));
                                }}
                            >
                                <option value="">{t('flows.config.filterPick')}</option>
                                {props.map((p) => (
                                    <option key={p.prop} value={p.prop}>
                                        {label(p.prop)}
                                    </option>
                                ))}
                                <option value={OTHER}>{t('flows.config.filterOther')}</option>
                            </Select>
                        ) : null}
                        {advanced ? (
                            <Input
                                className="igr:col-span-3"
                                aria-label={t(props.length > 0 ? 'flows.config.filterTechnical' : 'flows.config.filterProp')}
                                placeholder="order.payment_method.id"
                                value={f.prop}
                                disabled={disabled}
                                onChange={(e) => {
                                    if (!others.includes(i)) setOthers((list) => [...list, i]);
                                    set(i, { ...f, prop: e.target.value.trim() });
                                }}
                            />
                        ) : null}
                        {known?.kind === 'yesno' ? (
                            <Select
                                className="igr:col-span-2"
                                aria-label={t('flows.config.filterValue')}
                                // «No» también cuenta si el evento no trae el dato.
                                value={f.operator === 'neq' ? 'no' : 'yes'}
                                disabled={disabled}
                                onChange={(e) => set(i, { prop: f.prop, operator: e.target.value === 'no' ? 'neq' : 'eq', value: '1' })}
                            >
                                <option value="yes">{t('flows.config.filterYes')}</option>
                                <option value="no">{t('flows.config.filterNo')}</option>
                            </Select>
                        ) : known !== undefined || advanced ? (
                            <>
                                <Select aria-label={t('flows.settings.operator')} value={f.operator} disabled={disabled} onChange={(e) => set(i, withOperator(f, e.target.value))}>
                                    {operatorsFor(known, f.operator).map((op) => (
                                        <option key={op} value={op}>
                                            {t(`flows.operators.${op}`)}
                                        </option>
                                    ))}
                                </Select>
                                <FilterValue filter={f} prop={known} options={options} disabled={disabled} onChange={(v) => set(i, { ...f, value: v })} />
                            </>
                        ) : (
                            <span className="igr:col-span-2" />
                        )}
                        <Button
                            variant="ghost"
                            size="icon"
                            className="igr:size-7"
                            disabled={disabled}
                            aria-label={t('flows.config.remove')}
                            onClick={() => {
                                setOthers((list) => list.filter((x) => x !== i).map((x) => (x > i ? x - 1 : x)));
                                onChange(value.filter((_, j) => j !== i));
                            }}
                        >
                            <X />
                        </Button>
                    </div>
                );
            })}
            {!disabled && value.length < 5 ? (
                <Button variant="outline" size="sm" onClick={() => onChange([...value, fresh(props[0])])}>
                    <Plus />
                    {t('flows.config.addFilter')}
                </Button>
            ) : null}
        </div>
    );
}

/** Las comparaciones del dato, más la que ya tiene guardada aunque no esté en la lista. */
function operatorsFor(p: EventProp | undefined, current: string): readonly string[] {
    const list = p === undefined || p.kind === 'yesno' ? ALL_OPERATORS : OPERATORS[p.kind];
    return list.includes(current) ? list : [...list, current];
}

function FilterValue({ filter: f, prop, options, disabled, onChange }: { filter: Filter; prop: EventProp | undefined; options?: FlowOptions; disabled: boolean; onChange: (v: Filter['value']) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const label = t('flows.config.filterValue');
    if (f.operator === 'exists' || f.operator === 'not_exists') return <span />;

    if (prop?.kind === 'choice') {
        const known = prop.from
            ? businessValues(prop.from, options)
            : (prop.values ?? []).map((v) => ({ id: v, name: t(`flows.eventValues.${prop.labels ?? prop.prop}.${v}`) }));
        // Lo guardado que ya no está en la lista (una pasarela que se quitó) se sigue viendo.
        const choices = [...known, ...many(f.value).filter((v) => !known.some((k) => k.id === v)).map((v) => ({ id: v, name: v }))];
        // Sin nada que elegir (la tienda aún no informó sus formas de pago) se puede escribir.
        if (choices.length > 0 || prop.from === undefined) {
            if (!isMany(f.operator)) {
                return (
                    <Select aria-label={label} value={text(f.value)} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
                        <option value="">—</option>
                        {choices.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </Select>
                );
            }
            const picked = many(f.value);
            return (
                <fieldset className="igr:max-h-40 igr:space-y-1 igr:overflow-y-auto igr:py-1" aria-label={label}>
                    {choices.map((c) => (
                        <label key={c.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <input
                                type="checkbox"
                                checked={picked.includes(c.id)}
                                disabled={disabled}
                                onChange={(e) => onChange(e.target.checked ? [...picked, c.id] : picked.filter((x) => x !== c.id))}
                            />
                            {c.name}
                        </label>
                    ))}
                </fieldset>
            );
        }
    }
    if (isMany(f.operator)) {
        return <ListInput aria-label={label} value={many(f.value)} disabled={disabled} onValueChange={onChange} />;
    }
    if (prop?.kind === 'money' || prop?.kind === 'number') {
        return <MoneyInput aria-label={label} value={text(f.value)} currency={prop.kind === 'money' ? workspace.currency : null} locale={workspace.locale} disabled={disabled} onValueChange={onChange} />;
    }
    return <Input aria-label={label} value={text(f.value)} disabled={disabled} onChange={(e) => onChange(e.target.value)} />;
}
