import { CalendarClock, RotateCcw } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import type { CampaignChannel } from '../types';
import { basisText, EVERY, forecastNotes, hoursProblem, MAX_CHATS, paceHeadline, type Pace, type PaceBasis, type PaceForecast, type PaceHours, resumeFor, samePace, sizeIndex, SIZES, startNote } from './pace';

/*
 * El control del ritmo (0.93.0): arriba, en una frase, cuándo termina; abajo, lo que se puede mover. Es el mismo en «¿Cuándo?» y en
 * «Cambiar el ritmo» de una campaña que ya está saliendo.
 */

export function PaceField({
    value,
    onChange,
    forecast,
    counting,
    proposal,
    chats,
    teamHours,
    channel,
    locale,
    timezone,
    running = false,
    disabled = false,
}: {
    value: Pace;
    onChange: (pace: Pace) => void;
    forecast: PaceForecast | null;
    /** Está llegando otra cuenta: se queda la anterior, atenuada. */
    counting: boolean;
    proposal: { pace: Pace; basis: PaceBasis } | null;
    chats: number;
    teamHours: string | null;
    channel: CampaignChannel;
    locale: string;
    timezone: string;
    /** La campaña ya va saliendo: se dice cuándo sale la siguiente tanda, no cuándo empieza. */
    running?: boolean;
    disabled?: boolean;
}) {
    const { t } = useTranslation();
    const id = useId();
    const n = (v: number) => formatNumber(v, locale);
    const set = (patch: Partial<Pace>) => onChange({ ...value, ...patch });
    const badHours = hoursProblem(value.hours);
    const kind = typeof value.hours === 'string' ? value.hours : 'between';
    const pickHours = (next: 'legal' | 'team' | 'between') => set({ hours: next === 'between' ? { from: '09:00', to: '18:00' } : next });
    const between = typeof value.hours === 'string' ? null : value.hours;

    return (
        <div className="igr:space-y-5">
            <Outcome pace={value} forecast={badHours ? null : forecast} counting={counting} waiting={counting && !badHours} locale={locale} timezone={timezone} running={running} onSize={disabled ? undefined : (size) => set({ size })} />
            <div className="igr:grid igr:gap-x-6 igr:gap-y-5 igr:sm:grid-cols-[minmax(0,1fr)_11rem]">
                <div className="igr:min-w-0 igr:space-y-1.5">
                    <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                        <Label htmlFor={`${id}-size`}>{t('campaignPace.size')}</Label>
                        <span className="igr:text-body igr:font-semibold igr:tabular-nums" aria-hidden>
                            {n(value.size)}
                        </span>
                    </div>
                    <input
                        id={`${id}-size`}
                        type="range"
                        min={0}
                        max={SIZES.length - 1}
                        step={1}
                        value={sizeIndex(value.size)}
                        onChange={(e) => set({ size: SIZES[Number(e.target.value)] ?? value.size })}
                        disabled={disabled}
                        aria-valuetext={t('campaignPace.sizeValue', { n: n(value.size) })}
                        className="igr:h-9 igr:w-full igr:cursor-pointer igr:accent-primary igr:disabled:cursor-not-allowed igr:pointer-coarse:h-10"
                    />
                    <p className="igr:flex igr:justify-between igr:text-caption igr:text-muted-foreground" aria-hidden>
                        <span>{t('campaignPace.slower')}</span>
                        <span>{t('campaignPace.faster')}</span>
                    </p>
                </div>
                <Field label={t('campaignPace.every')}>
                    {(field) => (
                        <Select {...field} value={String(value.every)} onChange={(e) => set({ every: Number(e.target.value) })} disabled={disabled}>
                            {EVERY.map((m) => (
                                <option key={m} value={m}>
                                    {t('campaignPace.everyPrefix', { every: t(`campaignPace.everyOption.${m}`) })}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>
            <div className="igr:space-y-2">
                <p className="igr:text-support igr:font-medium">{t('campaignPace.hours.label')}</p>
                {disabled ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t(`campaignPace.hours.${kind}`)}</p>
                ) : (
                    <SegmentedControl
                        value={kind}
                        onChange={pickHours}
                        label={t('campaignPace.hours.label')}
                        options={(['legal', 'team', 'between'] as const).map((v) => ({ value: v, label: t(`campaignPace.hours.${v}`) }))}
                    />
                )}
                {between ? <Between hours={between} onChange={(hours) => set({ hours })} bad={badHours} disabled={disabled} /> : null}
                <p className="igr:text-caption igr:text-muted-foreground">
                    {kind === 'team' ? (teamHours !== null ? t('campaignPace.hours.teamHelp', { hours: teamHours }) : t('campaignPace.hours.teamNone')) : t(`campaignPace.hours.${kind}Help`)}
                </p>
            </div>
            <ChatsRule value={value} proposed={proposal?.pace.pause_at ?? null} chats={chats} onChange={set} disabled={disabled} n={n} />
            <div className="igr:space-y-1.5 igr:text-caption igr:text-muted-foreground">
                {proposal && channel === 'whatsapp' ? <p>{basisText(t, proposal.basis, locale)}</p> : null}
                <p>{t('campaignPace.trial')}</p>
                {proposal && !disabled && !samePace(value, proposal.pace) ? (
                    <Button type="button" variant="link" size="sm" className="igr:h-auto igr:p-0 igr:pointer-coarse:h-10" onClick={() => onChange(proposal.pace)}>
                        <RotateCcw />
                        {t('campaignPace.basis.restore')}
                    </Button>
                ) : null}
            </div>
        </div>
    );
}

/** Cuándo termina, lo que ya cuenta y, si no alcanzan todas, cuántas faltan y con cuántas por tanda sí. */
export function Outcome({
    pace,
    forecast,
    counting,
    waiting = true,
    locale,
    timezone,
    running = false,
    onSize,
}: {
    pace: Pace;
    forecast: PaceForecast | null;
    counting: boolean;
    /** Todavía va a llegar una cuenta. */
    waiting?: boolean;
    locale: string;
    timezone: string;
    running?: boolean;
    onSize?: ((size: number) => void) | undefined;
}) {
    const { t } = useTranslation();
    if (forecast === null) return waiting ? <Skeleton className="igr:h-20 igr:rounded-xl" /> : null;
    const notes = [...startNote(t, forecast, locale, timezone, running), ...forecastNotes(t, forecast, locale)];
    const n = (v: number) => formatNumber(v, locale);
    const fits = forecast.fits_with;
    return (
        <div aria-live="polite" aria-busy={counting} className={cn('igr:space-y-2 igr:transition-opacity', counting && 'igr:opacity-60')}>
            <Callout tone={forecast.too_long ? 'warning' : 'brand'} icon={CalendarClock} title={paceHeadline(t, pace, forecast, locale, timezone)}>
                {forecast.too_long ? <p>{t('campaignPace.tooLongHelp')}</p> : null}
                {notes.map((note) => (
                    <p key={note}>{note}</p>
                ))}
                {!forecast.too_long && pace.pause_at !== null ? <p>{t('campaignPace.ifChats')}</p> : null}
                {forecast.estimated ? <p>{t('campaignPace.estimated')}</p> : null}
            </Callout>
            {forecast.left_out > 0 ? (
                <Callout
                    tone="warning"
                    title={t('campaignPace.leftOut', { count: forecast.left_out, n: n(forecast.left_out) })}
                    action={
                        fits !== null && onSize ? (
                            <Button type="button" size="sm" variant="outline" onClick={() => onSize(fits)}>
                                {t('campaignPace.useSize', { n: n(fits) })}
                            </Button>
                        ) : undefined
                    }
                >
                    {fits !== null ? t('campaignPace.fitsWith', { n: n(fits) }) : t('campaignPace.fitsNever')}
                </Callout>
            ) : null}
        </div>
    );
}

function Between({ hours, onChange, bad, disabled }: { hours: Exclude<PaceHours, string>; onChange: (hours: Exclude<PaceHours, string>) => void; bad: boolean; disabled: boolean }) {
    const { t } = useTranslation();
    return (
        <div>
            <div className="igr:grid igr:max-w-xs igr:grid-cols-2 igr:gap-3">
                {(['from', 'to'] as const).map((side) => (
                    <Field key={side} label={t(`campaignPace.hours.${side}`)}>
                        {(field) => <Input {...field} type="time" value={hours[side]} onChange={(e) => onChange({ ...hours, [side]: e.target.value })} disabled={disabled} aria-invalid={bad} />}
                    </Field>
                ))}
            </div>
            <FieldError message={bad ? t('campaignPace.hours.problem') : undefined} />
        </div>
    );
}

/** «Se detiene con más de 30 chats sin responder y sigue sola cuando quedan 20», con los dos números para cambiarlos. */
function ChatsRule({
    value,
    proposed,
    chats,
    onChange,
    disabled,
    n,
}: {
    value: Pace;
    proposed: number | null;
    chats: number;
    onChange: (patch: Partial<Pace>) => void;
    disabled: boolean;
    n: (v: number) => string;
}) {
    const { t } = useTranslation();
    const on = value.pause_at !== null;
    const pauseAt = value.pause_at ?? 0;
    return (
        <div className="igr:space-y-2">
            <Switch
                checked={on}
                disabled={disabled}
                onCheckedChange={(next) => onChange(next ? { pause_at: proposed ?? 30, resume_at: resumeFor(proposed ?? 30) } : { pause_at: null, resume_at: null })}
                label={t('campaignPace.chats.on')}
                description={chats > 0 ? t('campaignPace.chats.now', { count: chats, n: n(chats) }) : t('campaignPace.chats.none')}
            />
            {on ? (
                <p className="igr:text-support igr:leading-9 igr:text-foreground igr:sm:pl-14">
                    {t('campaignPace.chats.before')}
                    <Count label={t('campaignPace.chats.pauseAt')} value={pauseAt} min={1} max={MAX_CHATS} onChange={(next) => onChange({ pause_at: next, resume_at: resumeFor(next) })} disabled={disabled} />
                    {t('campaignPace.chats.middle')}
                    <Count label={t('campaignPace.chats.resumeAt')} value={value.resume_at ?? 0} min={0} max={pauseAt - 1} onChange={(next) => onChange({ resume_at: next })} disabled={disabled} />
                </p>
            ) : null}
        </div>
    );
}

/** Un número dentro de la frase: se puede borrar para escribir otro y, al salir, vuelve a uno que sirva. */
function Count({ label, value, min, max, onChange, disabled }: { label: string; value: number; min: number; max: number; onChange: (next: number) => void; disabled: boolean }) {
    const [draft, setDraft] = useState<string | null>(null);
    return (
        <Input
            type="number"
            inputMode="numeric"
            min={min}
            max={max}
            aria-label={label}
            className="igr:mx-1.5 igr:inline-flex igr:h-8 igr:w-16 igr:px-2 igr:text-center igr:align-middle igr:tabular-nums igr:pointer-coarse:h-10"
            value={draft ?? String(value)}
            onChange={(e) => {
                setDraft(e.target.value);
                const next = Math.round(Number(e.target.value));
                if (e.target.value !== '' && next >= min && next <= max) onChange(next);
            }}
            onBlur={() => setDraft(null)}
            disabled={disabled}
        />
    );
}
