import type { TFunction } from 'i18next';
import { Check, ChevronDown } from 'lucide-react';
import { Fragment, type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { fieldClass, Input, Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { SIDE_LINK } from '@/components/ui/side-section';
import { describeHours, hoursFromSettings } from '@/features/settings/hours';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { durationText } from '../catalog';
import type { FlowOptions, WatchOption, WatchUnit } from '../types';
import { AFTER_SENTENCE, asks, chosen, chosenText, countsHours, droppedText, goneValues, IN_SENTENCE, secondsOf, slots, watchOption, type WatchTrigger } from '../watchText';

/** Un control metido en la frase: del alto de un renglón, sin dejar de poderse tocar. */
const INLINE = 'igr:inline-flex igr:h-8 igr:w-auto igr:max-w-full igr:items-center igr:px-2 igr:align-middle igr:text-support igr:font-medium';

interface Props {
    flowId: string;
    trigger: WatchTrigger;
    options: FlowOptions;
    readOnly: boolean;
    errors: Record<string, string>;
    /** Lo que no la deja publicarse por cómo empieza (un equipo que ya no existe). */
    problems?: string[];
    onChange: (next: WatchTrigger) => void;
}

/**
 * «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2): los ajustes son una sola frase que se lee completa, con lo que se puede
 * cambiar metido en ella. Debajo, lo que conviene saber de lo elegido: el horario que cuenta y lo que la app ya hace sola con lo mismo.
 */
export function WatchFields({ flowId, trigger, options, readOnly, errors, problems = [], onChange }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const watch = watchOption(options, trigger);
    if (!watch) return <FieldError message={errors['trigger.moment']} />;

    const change = (field: string, value: string[] | boolean) => {
        const { dropped, ...rest } = trigger;
        const left = (dropped ?? []).filter((f) => f !== field);
        onChange({ ...rest, settings: { ...trigger.settings, [field]: value }, ...(left.length > 0 ? { dropped: left } : {}) });
    };
    const field = IN_SENTENCE.find((f) => asks(watch, trigger, f));
    const seconds = secondsOf(trigger.for);
    const outside = seconds < watch.min || seconds > watch.max;
    const parts: Record<string, ReactNode> = {
        time: <Time watch={watch} trigger={trigger} readOnly={readOnly} invalid={outside} onChange={(time) => onChange({ ...trigger, for: time })} />,
        hours: (
            <OneOf
                label={t('flowsWaiting.label.hours')}
                value={trigger.business_hours}
                names={[t('flowsWaiting.hours.open'), t('flowsWaiting.hours.all')]}
                readOnly={readOnly}
                onChange={(on) => onChange({ ...trigger, business_hours: on })}
            />
        ),
        cod: <OneOf label={t('flowsWaiting.label.cod')} value={trigger.settings.cod === true} names={[t('flowsWaiting.cod.with'), t('flowsWaiting.cod.without')]} readOnly={readOnly} onChange={(on) => change('cod', on)} />,
        ...Object.fromEntries([...IN_SENTENCE, ...AFTER_SENTENCE].map((f) => [f, <SomeOf key={f} field={f} watch={watch} trigger={trigger} readOnly={readOnly} onChange={(value) => change(f, value)} />])),
    };
    const clauses = [
        countsHours(watch, trigger) ? t('flowsWaiting.with.hours') : null,
        ...AFTER_SENTENCE.map((f) => (asks(watch, trigger, f) ? t(`flowsWaiting.with.${f}`) : null)),
        watch.subject === 'order' ? t('flowsWaiting.with.cod') : null,
    ].filter((c) => c !== null);
    const text = [t(field ? `flowsWaiting.sayOf.${watch.key}` : `flowsWaiting.say.${watch.key}`), ...clauses].join(', ');
    const error = errors['trigger.for'] ?? (outside ? t('flowsWaiting.range', { min: rangeText(t, watch.min), max: rangeText(t, watch.max) }) : undefined);
    const wrong = [...new Set([errors['trigger.moment'], ...Object.entries(errors).map(([key, message]) => (key.startsWith('trigger.settings.') ? message : undefined)), ...problems])].filter((m) => m !== undefined);

    return (
        <div className="igr:space-y-3">
            <div role="group" aria-label={t('flowsWaiting.sentence')} className="igr:rounded-xl igr:bg-muted/60 igr:px-3.5 igr:py-2.5 igr:text-body igr:leading-10 igr:pointer-coarse:leading-[3rem]">
                {slots(`${text}.`).map((part, i) => (part.slot ? <Fragment key={part.slot}>{parts[part.slot]}</Fragment> : <span key={i}>{part.text}</span>))}
            </div>
            <FieldError message={error} />
            {wrong.map((message) => (
                <FieldError key={message} message={message} />
            ))}
            <HoursLine watch={watch} trigger={trigger} />
            {watch.available ? null : <Callout tone="warning">{t('flowsWaiting.unavailableHelp')}</Callout>}
            <Dropped trigger={trigger} readOnly={readOnly} onChange={onChange} />
            {workspace.country === 'MX' && watch.key === 'subscription_renews' && seconds < 5 * 86_400 ? (
                <Callout tone="warning" title={t('flowsWaiting.mexico.title')}>
                    {t('flowsWaiting.mexico.body')}
                </Callout>
            ) : null}
            <Beside flowId={flowId} watch={watch} />
        </div>
    );
}

/** El tope en la unidad en que mejor se lee: «5 minutos», «30 días». */
function rangeText(t: TFunction, seconds: number): string {
    const unit: WatchUnit = seconds % 86_400 === 0 ? 'days' : seconds % 3600 === 0 ? 'hours' : 'minutes';
    return durationText(t, { value: seconds / secondsOf({ value: 1, unit }), unit });
}

const Fixed = ({ children }: { children: ReactNode }) => <strong className="igr:font-semibold igr:text-foreground">{children}</strong>;

/** «[30] [minutos]»: la cantidad se puede borrar para escribir otra, y no cambia hasta que sea un número. */
function Time({ watch, trigger, readOnly, invalid, onChange }: { watch: WatchOption; trigger: WatchTrigger; readOnly: boolean; invalid: boolean; onChange: (time: WatchTrigger['for']) => void }) {
    const { t } = useTranslation();
    const [typed, setTyped] = useState<string | null>(null);
    const { value, unit } = trigger.for;
    if (readOnly) return <Fixed>{durationText(t, trigger.for)}</Fixed>;
    return (
        <span className="igr:inline-flex igr:gap-1 igr:align-middle">
            <Input
                id="flow-set-watch-for"
                type="number"
                min={1}
                inputMode="numeric"
                aria-label={t('flowsWaiting.label.amount')}
                aria-invalid={invalid || undefined}
                className={cn(INLINE, 'igr:w-16 igr:text-center igr:tabular-nums')}
                value={typed ?? value ?? ''}
                onChange={(e) => {
                    setTyped(e.target.value);
                    const next = Math.round(Number(e.target.value));
                    if (next >= 1) onChange({ value: next, unit });
                }}
                onBlur={() => setTyped(null)}
            />
            <Select aria-label={t('flowsWaiting.label.unit')} className={cn(INLINE, 'igr:pr-8')} value={unit} onChange={(e) => onChange({ value, unit: e.target.value as WatchUnit })}>
                {watch.units.map((u) => (
                    <option key={u} value={u}>
                        {t(`flowsWaiting.unit.${u}`, { count: value ?? 0 })}
                    </option>
                ))}
            </Select>
        </span>
    );
}

/** Una de dos: la primera es la que sí («solo tu horario»). */
function OneOf({ label, value, names, readOnly, onChange }: { label: string; value: boolean; names: [string, string]; readOnly: boolean; onChange: (on: boolean) => void }) {
    if (readOnly) return <Fixed>{names[value ? 0 : 1]}</Fixed>;
    return (
        <Select aria-label={label} className={cn(INLINE, 'igr:pr-8')} value={value ? 'yes' : 'no'} onChange={(e) => onChange(e.target.value === 'yes')}>
            <option value="yes">{names[0]}</option>
            <option value="no">{names[1]}</option>
        </Select>
    );
}

/** Uno, varios o todos: se marcan sin que el menú se cierre. Lo que ya no existe en el negocio sale marcado en rojo para quitarlo. */
function SomeOf({ field, watch, trigger, readOnly, onChange }: { field: string; watch: WatchOption; trigger: WatchTrigger; readOnly: boolean; onChange: (value: string[]) => void }) {
    const { t } = useTranslation();
    const names = chosenText(t, watch, trigger, field) ?? t(`flowsWaiting.all.${field}`);
    if (readOnly) return <Fixed>{names}</Fixed>;
    const values = chosen(trigger, field);
    const gone = goneValues(watch, trigger, field);
    const toggle = (value: string) => onChange(values.includes(value) ? values.filter((v) => v !== value) : [...values, value]);
    const row = (key: string, label: string, on: boolean, pick: () => void, className?: string) => (
        <DropdownMenuItem
            key={key}
            role="menuitemcheckbox"
            aria-checked={on}
            className={className}
            onSelect={(e) => {
                e.preventDefault();
                pick();
            }}
        >
            <Check className={cn('igr:size-4', !on && 'igr:opacity-0')} aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{label}</span>
        </DropdownMenuItem>
    );
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button type="button" aria-label={`${t(`flowsWaiting.label.${field}`)}: ${names}`} className={cn(fieldClass, INLINE, 'igr:cursor-pointer igr:gap-1 igr:pointer-coarse:h-10', gone.length > 0 && 'igr:border-destructive igr:text-destructive')}>
                    <span className="igr:truncate">{names}</span>
                    <ChevronDown className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:max-w-80">
                {row('all', t(`flowsWaiting.allOption.${field}`), values.length === 0, () => onChange([]))}
                <DropdownMenuSeparator />
                {(watch.choices?.[field] ?? []).map((o) => row(o.value, o.label, values.includes(o.value), () => toggle(o.value)))}
                {gone.map((v) => row(v, t('flowsWaiting.goneOption'), true, () => toggle(v), 'igr:text-destructive'))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** El horario que cuenta, en palabras: el del negocio o, si no lo ha puesto, el de siempre (`BusinessHours::DEFAULT`), con dónde ponerlo. */
function HoursLine({ watch, trigger }: { watch: WatchOption; trigger: WatchTrigger }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!watch.business_hours) return null;
    if (!countsHours(watch, trigger)) return <p className="igr:text-caption igr:text-muted-foreground">{t('flowsWaiting.hours.days')}</p>;
    if (!trigger.business_hours) return null;
    const { hours, defined } = hoursFromSettings(workspace.settings);
    const words = describeHours(hours, t, { holidays: true });
    return (
        <p className="igr:text-caption igr:text-muted-foreground">
            {words === null ? t('flowsWaiting.hours.closed') : t(defined ? 'flowsWaiting.hours.yours' : 'flowsWaiting.hours.none', { hours: words })}{' '}
            <Link to={`/w/${workspace.id}/ajustes#horario`} className={SIDE_LINK}>
                {t(defined ? 'flowsWaiting.hours.change' : 'flowsWaiting.hours.add')}
            </Link>
        </p>
    );
}

/** Llegó copiada de otro negocio y lo que miraba allá aquí no existe: mira todo hasta que la persona elija o lo deje así. */
function Dropped({ trigger, readOnly, onChange }: { trigger: WatchTrigger; readOnly: boolean; onChange: (next: WatchTrigger) => void }) {
    const { t } = useTranslation();
    const { dropped, ...rest } = trigger;
    if (!dropped || dropped.length === 0) return null;
    return (
        <Callout
            tone="warning"
            title={t('flowsWaiting.dropped.title')}
            action={
                readOnly ? undefined : (
                    <Button type="button" size="sm" variant="outline" onClick={() => onChange(rest)}>
                        {t('flowsWaiting.dropped.keep')}
                    </Button>
                )
            }
        >
            {t('flowsWaiting.dropped.body', { what: droppedText(t, dropped) })}
        </Callout>
    );
}

/** «Nada repetido»: lo que la app ya hace sola con lo mismo y las otras automatizaciones activas que se ocupan de eso. Avisa, no prohíbe. */
function Beside({ flowId, watch }: { flowId: string; watch: WatchOption }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const facts = watch.alongside ?? [];
    const others = (watch.flows ?? []).filter((f) => f.id !== flowId);
    if (facts.length === 0 && others.length === 0) return null;
    const link = (path: string, text: string) => (
        <Link to={`/w/${workspace.id}/${path}`} className={SIDE_LINK}>
            {text}
        </Link>
    );
    return (
        <Callout tone="info" title={t('flowsWaiting.note.title')}>
            <ul className="igr:space-y-1.5">
                {facts.map((fact) => (
                    <li key={fact.text}>
                        {fact.text} {fact.path !== null && fact.action !== null ? link(fact.path, fact.action) : null}
                    </li>
                ))}
                {others.map((f) => (
                    <li key={f.id}>
                        {t('flowsWaiting.note.flow', { name: f.name })} {link(`flujos/${f.id}`, t('flowsWaiting.note.open'))}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}
