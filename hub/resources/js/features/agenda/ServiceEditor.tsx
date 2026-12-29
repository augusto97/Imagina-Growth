import { ArrowDown, ArrowUp, Check, MapPin, MessageCircle, Phone, Plus, Trash2, Video } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { Avatar } from '@/components/ui/avatar';
import { MoneyInput } from '@/components/ui/money-input';
import { PlusTaxCheck } from '@/components/PlusTaxCheck';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { useAgendaMutations } from './api';
import { cleanQuestions, colorFor, DURATIONS, INTERVALS, PALETTE, questionWithoutOptions } from './model';
import { initialRules, rulesPayload, type RulesForm } from './rules';
import { ServiceRules } from './ServiceRules';
import { MEETING_CALENDAR, meetingChoices, meetingFor, meetingLabel, meetingWarnings, type MeetingWarning } from './meetings';
import type { BookingOverview, Location, MeetingProvider, Question, QuestionType, Service } from './types';

const LOCATIONS: { value: Location; icon: typeof MapPin }[] = [
    { value: 'onsite', icon: MapPin },
    { value: 'online', icon: Video },
    { value: 'phone', icon: Phone },
    { value: 'whatsapp', icon: MessageCircle },
];
const TYPES: QuestionType[] = ['text', 'textarea', 'select'];

interface Form {
    name: string;
    description: string;
    duration_min: number;
    price: string;
    plus_tax: boolean;
    color: string | null;
    location: Location;
    location_detail: string;
    meeting_provider: MeetingProvider | null;
    buffer_before_min: number;
    buffer_min: number;
    min_notice_hours: number;
    max_days_ahead: number;
    slot_interval_min: number | null;
    max_per_day: string;
    staff_ids: string[];
    questions: Question[];
    active: boolean;
}

function initial(service: Service | null): Form {
    return {
        name: service?.name ?? '',
        description: service?.description ?? '',
        duration_min: service?.duration_min ?? 30,
        price: service?.price ?? '',
        plus_tax: service?.plus_tax ?? false,
        color: service?.color ?? null,
        location: service?.location ?? 'onsite',
        location_detail: service?.location_detail ?? '',
        meeting_provider: service?.meeting_provider ?? null,
        buffer_before_min: service?.buffer_before_min ?? 0,
        buffer_min: service?.buffer_min ?? 0,
        min_notice_hours: service?.min_notice_hours ?? 2,
        max_days_ahead: service?.max_days_ahead ?? 60,
        slot_interval_min: service?.slot_interval_min ?? null,
        max_per_day: service?.max_per_day === null || service?.max_per_day === undefined ? '' : String(service.max_per_day),
        staff_ids: service?.staff_ids ?? [],
        questions: service?.questions ?? [],
        active: service?.active ?? true,
    };
}

const num = (v: string, min = 0) => (v === '' ? min : Math.max(min, Math.round(Number(v)) || 0));

/**
 * El editor de un servicio (0.59.0), en un cajón y por partes como en Cal.com: lo básico (nombre, duración, precio y
 * color), para quién es y si se paga (0.79.0), dónde es la cita, cuándo se puede reservar (tiempos libres, aviso, días hacia adelante, cada cuánto y tope
 * por día), quién atiende y las preguntas propias al agendar.
 */
export function ServiceEditor({ data, service, onClose }: { data: BookingOverview; service: Service | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveService } = useAgendaMutations(workspace.id);
    const [form, setForm] = useState<Form>(() => initial(service));
    const [rules, setRules] = useState<RulesForm>(() => initialRules(service));
    // Lo que respondió el servidor sobre el anticipo (0.82.0): sale junto a su campo, no en un aviso que se va.
    const [depositError, setDepositError] = useState<string | null>(null);
    const [customDuration, setCustomDuration] = useState(() => !(DURATIONS as readonly number[]).includes(form.duration_min));
    const set = <K extends keyof Form>(k: K, v: Form[K]) => setForm((f) => ({ ...f, [k]: v }));
    const place = useRadioGroup({ value: form.location, options: LOCATIONS.map((l) => l.value), onChange: (location) => set('location', location) });
    const id = useId();
    const staff = data.staff.filter((s) => s.active || form.staff_ids.includes(s.id));
    const missingOptions = questionWithoutOptions(form.questions) >= 0;
    const auto = colorFor(service?.id ?? form.name, null);

    const submit = () => {
        if (missingOptions) {
            toast.error(t('agenda.editor.questions.needsOptions'));
            return;
        }
        setDepositError(null);
        saveService.mutate(
            {
                id: service?.id ?? null,
                data: {
                    name: form.name.trim(),
                    description: form.description.trim() || null,
                    duration_min: form.duration_min,
                    price: form.price === '' ? null : form.price,
                    plus_tax: form.plus_tax,
                    color: form.color,
                    location: form.location,
                    location_detail: form.location_detail.trim() || null,
                    meeting_provider: meetingFor(form.location, form.meeting_provider),
                    buffer_before_min: form.buffer_before_min,
                    buffer_min: form.buffer_min,
                    min_notice_hours: form.min_notice_hours,
                    max_days_ahead: Math.max(1, form.max_days_ahead),
                    slot_interval_min: form.slot_interval_min,
                    max_per_day: form.max_per_day === '' ? null : num(form.max_per_day, 1),
                    staff_ids: form.staff_ids,
                    questions: cleanQuestions(form.questions),
                    active: form.active,
                    ...rulesPayload(rules, service),
                },
            },
            {
                onSuccess: () => {
                    toast.success(t('agenda.services.saved'));
                    onClose();
                },
                onError: (e) => {
                    const deposit = isApiError(e) ? e.fieldErrors.deposit_value : undefined;
                    if (deposit !== undefined && rules.deposit_type !== 'full') setDepositError(deposit);
                    else toast.error(errorMessage(e, t));
                },
            },
        );
    };

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" dirty={JSON.stringify([form, rules]) !== JSON.stringify([initial(service), initialRules(service)]) || undefined} className="igr:sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{service ? t('agenda.services.edit') : t('agenda.services.new')}</SheetTitle>
                    <SheetDescription>{t('agenda.editor.description')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-6 igr:overflow-y-auto">
                    <Section title={t('agenda.editor.basics')}>
                        <Field label={t('agenda.services.name')} htmlFor={`${id}-name`}>
                            <Input
                                id={`${id}-name`}
                                value={form.name}
                                maxLength={160}
                                placeholder={t('agenda.editor.namePlaceholder')}
                                onChange={(e) => set('name', e.target.value)}
                                autoFocus={service === null}
                            />
                        </Field>
                        <Field label={t('agenda.services.descriptionLabel')} htmlFor={`${id}-desc-field`} hint={t('agenda.editor.descriptionHint')}>
                            <Textarea id={`${id}-desc-field`} rows={2} value={form.description} maxLength={2000} onChange={(e) => set('description', e.target.value)} />
                        </Field>
                        <fieldset>
                            <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.services.durationLabel')}</legend>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                {DURATIONS.map((d) => (
                                    <Pill
                                        key={d}
                                        pressed={!customDuration && form.duration_min === d}
                                        onClick={() => {
                                            setCustomDuration(false);
                                            set('duration_min', d);
                                        }}
                                    >
                                        {t('agenda.services.minutes', { n: d })}
                                    </Pill>
                                ))}
                                <Pill pressed={customDuration} onClick={() => setCustomDuration(true)}>
                                    {t('agenda.editor.otherDuration')}
                                </Pill>
                                {customDuration ? (
                                    <div className="igr:flex igr:items-center igr:gap-1.5">
                                        <Input
                                            type="number"
                                            min={5}
                                            max={600}
                                            step={5}
                                            className="igr:h-8 igr:w-20"
                                            aria-label={t('agenda.editor.minutesLabel')}
                                            value={form.duration_min}
                                            onChange={(e) => set('duration_min', num(e.target.value, 5))}
                                        />
                                        <span className="igr:text-support igr:text-muted-foreground">{t('agenda.editor.min')}</span>
                                    </div>
                                ) : null}
                            </div>
                        </fieldset>
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                            <Field label={t('agenda.services.priceLabel', { currency: workspace.currency })} htmlFor={`${id}-price`}>
                                <MoneyInput
                                    id={`${id}-price`}
                                    currency={workspace.currency}
                                    locale={workspace.locale}
                                    value={form.price}
                                    placeholder={t('agenda.services.pricePlaceholder')}
                                    onValueChange={(v) => set('price', v)}
                                />
                                <PlusTaxCheck price={form.price} currency={workspace.currency} checked={form.plus_tax} onChange={(v) => set('plus_tax', v)} />
                            </Field>
                            <fieldset>
                                <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.editor.color')}</legend>
                                <ColorPicker value={form.color} auto={auto} onChange={(c) => set('color', c)} />
                            </fieldset>
                        </div>
                    </Section>

                    <Section title={t('agenda.rules.title')}>
                        <ServiceRules
                            form={rules}
                            price={form.price}
                            depositError={depositError}
                            onChange={(next) => {
                                setRules(next);
                                setDepositError(null);
                            }}
                        />
                    </Section>

                    <Section title={t('agenda.editor.where')}>
                        <div {...place.group} aria-label={t('agenda.services.location')} className="igr:grid igr:grid-cols-2 igr:gap-2 igr:sm:grid-cols-4">
                            {LOCATIONS.map(({ value, icon: Icon }) => {
                                const on = form.location === value;
                                return (
                                    <button
                                        key={value}
                                        {...place.option(value)}
                                        className={cn(
                                            'igr:flex igr:h-9 igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:px-2.5 igr:text-support igr:font-medium igr:whitespace-nowrap igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-3 igr:focus-visible:ring-ring/30',
                                            on ? 'igr:border-primary/50 igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:bg-card igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                                        )}
                                    >
                                        <Icon className="igr:size-4 igr:shrink-0" aria-hidden />
                                        <span className="igr:truncate">{t(`agenda.editor.locations.${value}`)}</span>
                                    </button>
                                );
                            })}
                        </div>
                        {form.location === 'online' ? (
                            <MeetingPicker
                                value={form.meeting_provider}
                                choices={meetingChoices(data.calendars, service?.meeting_provider ?? null)}
                                warnings={meetingWarnings(form.meeting_provider, form.staff_ids, data.staff, data.calendars)}
                                onChange={(m) => set('meeting_provider', m)}
                            />
                        ) : null}
                        <Field
                            label={form.location === 'online' && form.meeting_provider !== null ? t('agenda.editor.meeting.fallback') : t(`agenda.editor.detail.${form.location}`)}
                            htmlFor={`${id}-detail`}
                            hint={form.location === 'online' && form.meeting_provider !== null ? t('agenda.editor.meeting.fallbackHint') : t(`agenda.editor.detailHint.${form.location}`)}
                        >
                            <Input
                                id={`${id}-detail`}
                                value={form.location_detail}
                                maxLength={500}
                                inputMode={form.location === 'online' ? 'url' : form.location === 'onsite' ? 'text' : 'tel'}
                                placeholder={t(`agenda.editor.detailPlaceholder.${form.location}`)}
                                onChange={(e) => set('location_detail', e.target.value)}
                            />
                        </Field>
                    </Section>

                    <Section title={t('agenda.editor.limits')}>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-x-4 igr:gap-y-3">
                            <NumberField
                                label={t('agenda.editor.before')}
                                unit={t('agenda.editor.min')}
                                value={form.buffer_before_min}
                                max={240}
                                step={5}
                                onChange={(v) => set('buffer_before_min', v)}
                            />
                            <NumberField label={t('agenda.editor.after')} unit={t('agenda.editor.min')} value={form.buffer_min} max={240} step={5} onChange={(v) => set('buffer_min', v)} />
                            <NumberField
                                label={t('agenda.editor.notice')}
                                unit={t('agenda.editor.hours')}
                                value={form.min_notice_hours}
                                max={720}
                                onChange={(v) => set('min_notice_hours', v)}
                            />
                            <NumberField
                                label={t('agenda.editor.ahead')}
                                unit={t('agenda.editor.days')}
                                value={form.max_days_ahead}
                                min={1}
                                max={365}
                                onChange={(v) => set('max_days_ahead', v)}
                            />
                            <Field label={t('agenda.editor.interval')} htmlFor={`${id}-interval`}>
                                <Select
                                    id={`${id}-interval`}
                                    value={form.slot_interval_min === null ? '' : String(form.slot_interval_min)}
                                    onChange={(e) => set('slot_interval_min', e.target.value === '' ? null : Number(e.target.value))}
                                >
                                    <option value="">{t('agenda.editor.intervalAuto')}</option>
                                    {INTERVALS.map((n) => (
                                        <option key={n} value={n}>
                                            {t('agenda.editor.every', { n })}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field label={t('agenda.editor.perDay')} htmlFor={`${id}-cap`}>
                                <Input
                                    id={`${id}-cap`}
                                    type="number"
                                    min={1}
                                    max={200}
                                    value={form.max_per_day}
                                    placeholder={t('agenda.editor.noCap')}
                                    onChange={(e) => set('max_per_day', e.target.value)}
                                />
                            </Field>
                        </div>
                    </Section>

                    <Section title={t('agenda.services.whoAttends')} help={staff.length > 0 ? t('agenda.services.whoAttendsHelp') : undefined}>
                        {staff.length === 0 ? (
                            <p className="igr:text-support igr:text-muted-foreground">{t('agenda.editor.noStaff')}</p>
                        ) : (
                            <ul className="igr:divide-y igr:rounded-lg igr:border">
                                {staff.map((s) => (
                                    <li key={s.id}>
                                        <label className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2.5 igr:px-3 igr:py-2 igr:text-support">
                                            <Checkbox
                                                checked={form.staff_ids.includes(s.id)}
                                                onChange={(e) => set('staff_ids', e.target.checked ? [...form.staff_ids, s.id] : form.staff_ids.filter((x) => x !== s.id))}
                                            />
                                            <Avatar name={s.name} seed={s.id} size="sm" />
                                            <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:font-medium">{s.name}</span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>

                    <Section title={t('agenda.editor.questions.title')} help={t('agenda.editor.questions.help')}>
                        <QuestionsEditor value={form.questions} onChange={(q) => set('questions', q)} />
                    </Section>

                    <Switch checked={form.active} onCheckedChange={(v) => set('active', v)} label={t('agenda.services.activeLabel')} description={t('agenda.editor.activeHelp')} />
                </SheetBody>
                <SheetFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={saveService.isPending} disabled={form.name.trim() === ''}>
                        {service ? t('agenda.services.saveExisting') : t('agenda.services.create')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

function Section({ title, help, children }: { title: string; help?: string | undefined; children: ReactNode }) {
    return (
        <section className="igr:space-y-3">
            <div>
                <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</h3>
                {help ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{help}</p> : null}
            </div>
            {children}
        </section>
    );
}

function Field({ label, htmlFor, hint, children }: { label: string; htmlFor: string; hint?: string; children: ReactNode }) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {hint ? <p className="igr:text-caption igr:text-muted-foreground">{hint}</p> : null}
        </div>
    );
}

function NumberField({ label, unit, value, onChange, min = 0, max, step = 1 }: { label: string; unit: string; value: number; onChange: (v: number) => void; min?: number; max: number; step?: number }) {
    const id = useId();
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <div className="igr:flex igr:items-center igr:gap-2">
                <Input id={id} type="number" min={min} max={max} step={step} value={value} className="igr:w-24" onChange={(e) => onChange(Math.min(max, num(e.target.value, min)))} />
                <span className="igr:text-support igr:text-muted-foreground">{unit}</span>
            </div>
        </div>
    );
}

/**
 * Google Meet o Microsoft Teams en un servicio en línea (0.60.0): cada cita crea su reunión en el calendario de quien
 * atiende. Solo se ofrecen las de los calendarios configurados; los avisos dicen quién no la podría crear.
 */
function MeetingPicker({ value, choices, warnings, onChange }: { value: MeetingProvider | null; choices: MeetingProvider[]; warnings: MeetingWarning[]; onChange: (m: MeetingProvider | null) => void }) {
    const { t, i18n } = useTranslation();
    if (choices.length === 0) return null;
    const list = (names: string[]) => new Intl.ListFormat(i18n.language, { style: 'long', type: 'conjunction' }).format(names);
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:font-medium">{t('agenda.editor.meeting.label')}</p>
            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                <Pill pressed={value === null} onClick={() => onChange(null)}>
                    {t('agenda.editor.meeting.none')}
                </Pill>
                {choices.map((m) => (
                    <Pill key={m} pressed={value === m} onClick={() => onChange(m)}>
                        {meetingLabel(m)}
                    </Pill>
                ))}
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.editor.meeting.help')}</p>
            {value !== null && warnings.length > 0 ? (
                <Callout tone="warning">
                    <ul className="igr:space-y-1">
                        {warnings.map((w) => (
                            <li key={w.issue}>
                                {t(`agenda.editor.meeting.issue.${w.issue}`, {
                                    names: list(w.names),
                                    meeting: meetingLabel(value),
                                    calendar: t(`agenda.staff.provider.${MEETING_CALENDAR[value]}`),
                                })}
                            </li>
                        ))}
                    </ul>
                </Callout>
            ) : null}
        </div>
    );
}

function Pill({ pressed, onClick, children }: { pressed: boolean; onClick: () => void; children: ReactNode }) {
    return (
        <button
            type="button"
            aria-pressed={pressed}
            onClick={onClick}
            className={cn(
                'igr:h-8 igr:rounded-full igr:border igr:px-3 igr:text-support igr:font-medium igr:whitespace-nowrap igr:tabular-nums igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-3 igr:focus-visible:ring-ring/30',
                pressed ? 'igr:border-primary/50 igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:bg-card igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
            )}
        >
            {children}
        </button>
    );
}

/** Los colores de la paleta y «Automático» (uno fijo según el ID), para un servicio o una persona. */
export function ColorPicker({ value, auto, onChange }: { value: string | null; auto: string; onChange: (color: string | null) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
            <Swatch color={auto} selected={value === null} label={t('agenda.editor.colorAuto')} onClick={() => onChange(null)} auto />
            {PALETTE.map((c) => (
                <Swatch key={c} color={c} selected={value?.toLowerCase() === c} label={c} onClick={() => onChange(c)} />
            ))}
        </div>
    );
}

function Swatch({ color, selected, label, onClick, auto = false }: { color: string; selected: boolean; label: string; onClick: () => void; auto?: boolean }) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            aria-label={label}
            title={label}
            onClick={onClick}
            className={cn(
                'igr:grid igr:size-6 igr:place-items-center igr:rounded-full igr:ring-offset-2 igr:ring-offset-popover igr:transition-shadow igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                selected ? 'igr:ring-2 igr:ring-foreground/70' : '',
                auto ? 'igr:border igr:border-dashed igr:border-muted-foreground/60' : '',
            )}
            style={{ background: auto ? `color-mix(in oklab, ${color} 25%, transparent)` : color }}
        >
            {selected ? <Check className={cn('igr:size-3.5', auto ? 'igr:text-foreground' : 'igr:text-white')} aria-hidden /> : null}
        </button>
    );
}

/** Las preguntas propias del servicio: hasta 10, de texto corto, texto largo o lista de opciones, en el orden que quieras. */
function QuestionsEditor({ value, onChange }: { value: Question[]; onChange: (q: Question[]) => void }) {
    const { t } = useTranslation();
    const update = (i: number, patch: Partial<Question>) => onChange(value.map((q, j) => (j === i ? { ...q, ...patch } : q)));
    const move = (i: number, dir: -1 | 1) => {
        const next = [...value];
        const [q] = next.splice(i, 1);
        if (q) next.splice(i + dir, 0, q);
        onChange(next);
    };
    return (
        <div className="igr:space-y-2">
            {value.map((q, i) => (
                <div key={q.id ?? `new-${i}`} className="igr:space-y-2 igr:rounded-lg igr:border igr:p-3">
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <Input
                            value={q.label}
                            maxLength={160}
                            placeholder={t('agenda.editor.questions.placeholder')}
                            aria-label={t('agenda.editor.questions.label', { n: i + 1 })}
                            onChange={(e) => update(i, { label: e.target.value })}
                            className="igr:min-w-0 igr:flex-1"
                        />
                        <Select
                            value={q.type}
                            aria-label={t('agenda.editor.questions.type')}
                            className="igr:w-36 igr:shrink-0"
                            onChange={(e) => {
                                const type = e.target.value as QuestionType;
                                update(i, { type, options: type === 'select' && q.options.length === 0 ? [''] : q.options });
                            }}
                        >
                            {TYPES.map((type) => (
                                <option key={type} value={type}>
                                    {t(`agenda.editor.questions.types.${type}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                    {q.type === 'select' ? (
                        <div className="igr:space-y-1.5 igr:pl-3">
                            {q.options.map((o, k) => (
                                <div key={k} className="igr:flex igr:items-center igr:gap-1.5">
                                    <span aria-hidden className="igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-muted-foreground/50" />
                                    <Input
                                        value={o}
                                        maxLength={80}
                                        className="igr:h-8"
                                        placeholder={t('agenda.editor.questions.option', { n: k + 1 })}
                                        aria-label={t('agenda.editor.questions.option', { n: k + 1 })}
                                        onChange={(e) => update(i, { options: q.options.map((x, m) => (m === k ? e.target.value : x)) })}
                                    />
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="igr:size-8 igr:shrink-0"
                                        aria-label={t('agenda.editor.questions.removeOption')}
                                        onClick={() => update(i, { options: q.options.filter((_, m) => m !== k) })}
                                    >
                                        <Trash2 />
                                    </Button>
                                </div>
                            ))}
                            {q.options.length < 12 ? (
                                <Button variant="ghost" size="sm" onClick={() => update(i, { options: [...q.options, ''] })}>
                                    <Plus />
                                    {t('agenda.editor.questions.addOption')}
                                </Button>
                            ) : null}
                        </div>
                    ) : null}
                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <Switch size="sm" checked={q.required} onCheckedChange={(v) => update(i, { required: v })} label={t('agenda.editor.questions.required')} />
                        <div className="igr:flex igr:items-center">
                            <Button variant="ghost" size="icon" className="igr:size-8" aria-label={t('agenda.editor.questions.up')} disabled={i === 0} onClick={() => move(i, -1)}>
                                <ArrowUp />
                            </Button>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="igr:size-8"
                                aria-label={t('agenda.editor.questions.down')}
                                disabled={i === value.length - 1}
                                onClick={() => move(i, 1)}
                            >
                                <ArrowDown />
                            </Button>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="igr:size-8"
                                aria-label={t('agenda.editor.questions.remove')}
                                onClick={() => onChange(value.filter((_, j) => j !== i))}
                            >
                                <Trash2 />
                            </Button>
                        </div>
                    </div>
                </div>
            ))}
            {value.length < 10 ? (
                <Button variant="outline" size="sm" onClick={() => onChange([...value, { label: '', type: 'text', required: false, options: [] }])}>
                    <Plus />
                    {t('agenda.editor.questions.add')}
                </Button>
            ) : null}
        </div>
    );
}
