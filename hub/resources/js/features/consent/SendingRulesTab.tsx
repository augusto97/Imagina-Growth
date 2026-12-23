import { CalendarOff, Clock, Hourglass, Repeat } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import { type SendingCountry, type SendingDay, type SendingRules, useSendingRules, useUpdateSendingRules } from './api';

/**
 * Reglas de envío (0.34.0, revisión de módulos M10; cumplimiento.md §4 a §7): cuándo pueden salir las promociones en
 * cada país con contactos (el horario legal y los próximos festivos, que no se cambian), cuántas recibe cada persona
 * (uno al día por ley; por semana y «un solo canal» se ajustan dentro de lo permitido) y lo aplazado esta semana con su
 * motivo, más lo que espera para salir. Lo transaccional y las respuestas del chat no cuentan.
 */
export function SendingRulesTab() {
    const { workspace } = useWorkspace();
    const rules = useSendingRules(workspace.id);

    if (blockedByError(rules)) {
        return <ErrorState error={rules.error} onRetry={() => void rules.refetch()} />;
    }
    if (rules.isPending) {
        return (
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2" aria-busy="true">
                <Skeleton className="igr:h-56" />
                <Skeleton className="igr:h-56" />
            </div>
        );
    }
    const alone = rules.data.countries.length === 1;
    const { week, waiting } = rules.data;
    return (
        <div className="igr:space-y-6">
            <StaleLine query={rules} />
            <div className={cn('igr:grid igr:gap-4', !alone && 'igr:lg:grid-cols-2')}>
                {rules.data.countries.map((c) => (
                    <CountryCard key={c.country} country={c} main={c.country === rules.data.country} wide={alone} />
                ))}
            </div>
            <FrequencyCard
                key={`${rules.data.frequency.per_week}-${String(rules.data.frequency.one_channel_per_week)}-${String(rules.data.frequency.skip_complaints)}-${String(rules.data.frequency.pause_active_chat)}`}
                rules={rules.data}
            />
            {/* Sin nada aplazado ni esperando no hay nada que contar (0.84.0, guía v5). */}
            {week.total > 0 || week.last_week_total > 0 || waiting.total > 0 ? <DeferredCard rules={rules.data} /> : null}
        </div>
    );
}

/** «Lunes a viernes · 7:00 a 19:00»: junta los días seguidos con el mismo horario. */
export function dayRanges(days: readonly SendingDay[]): { first: number; last: number; from: string | null; to: string | null }[] {
    const out: {
        first: number;
        last: number;
        from: string | null;
        to: string | null;
    }[] = [];
    for (const d of days) {
        const prev = out.at(-1);
        if (prev && prev.from === d.from && prev.to === d.to && prev.last === d.day - 1) {
            prev.last = d.day;
        } else {
            out.push({ first: d.day, last: d.day, from: d.from, to: d.to });
        }
    }
    return out;
}

/** «7:00» o «19:00» en el formato del país (sin ceros a la izquierda en la hora). */
function hour(value: string): string {
    const [h = '0', m = '00'] = value.split(':');
    return `${String(Number(h))}:${m}`;
}

function countryName(code: string, locale: string): string {
    try {
        return new Intl.DisplayNames([locale], { type: 'region' }).of(code) ?? code;
    } catch {
        return code;
    }
}

/** El horario de un país y sus próximos festivos: al lado si es el único (`wide`), uno debajo del otro si hay varios. */
function CountryCard({ country: c, main, wide }: { country: SendingCountry; main: boolean; wide: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const dayName = (d: number) => t(`consent.sending.days.${String(d)}`);
    const when = (iso: string) =>
        dateTimeFormat(workspace.locale, {
            weekday: 'long',
            day: 'numeric',
            month: 'short',
            hour: 'numeric',
            minute: '2-digit',
            timeZone: c.timezone,
        }).format(new Date(iso));
    const holiday = (date: string) =>
        new Intl.DateTimeFormat(workspace.locale, {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
            timeZone: 'UTC',
        }).format(new Date(`${date}T12:00:00Z`));

    return (
        <Card>
            <CardHeader className="igr:items-start igr:gap-2 igr:sm:flex-row igr:sm:justify-between">
                <div>
                    <CardTitle className="igr:flex igr:items-center igr:gap-2">
                        <Clock className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        {t('consent.sending.country.title', {
                            country: countryName(c.country, workspace.locale),
                        })}
                    </CardTitle>
                    <CardDescription>
                        {main
                            ? t('consent.sending.country.main')
                            : t('consent.sending.country.contacts', {
                                  count: c.contacts,
                                  n: formatNumber(c.contacts, workspace.locale),
                              })}
                        {c.own_rules ? null : ` ${t('consent.sending.country.standard')}`}
                    </CardDescription>
                </div>
                {c.open_now ? (
                    <Badge variant="success">{t('consent.sending.country.openNow')}</Badge>
                ) : (
                    <Badge variant="secondary">
                        {t(`consent.sending.closed.${c.closed_reason ?? 'outside_hours'}`, {
                            defaultValue: t('consent.sending.closed.outside_hours'),
                        })}
                    </Badge>
                )}
            </CardHeader>
            <CardContent className={wide ? 'igr:grid igr:gap-x-12 igr:gap-y-5 igr:md:grid-cols-2' : 'igr:space-y-5'}>
                <div className="igr:space-y-3">
                <ul className="igr:space-y-1.5 igr:text-support">
                    {dayRanges(c.days).map((r) => (
                        <li key={r.first} className="igr:flex igr:justify-between igr:gap-3">
                            <span className="igr:text-muted-foreground">
                                {r.first === r.last
                                    ? dayName(r.first)
                                    : t('consent.sending.dayRange', {
                                          from: dayName(r.first),
                                          to: dayName(r.last).toLowerCase(),
                                      })}
                            </span>
                            <span className="igr:font-medium igr:tabular-nums">
                                {r.from && r.to
                                    ? t('consent.sending.hours', {
                                          from: hour(r.from),
                                          to: hour(r.to),
                                      })
                                    : t('consent.sending.noSend')}
                            </span>
                        </li>
                    ))}
                    <li className="igr:flex igr:justify-between igr:gap-3">
                        <span className="igr:text-muted-foreground">{t('consent.sending.holidaysRow')}</span>
                        <span className="igr:font-medium">{t('consent.sending.noSend')}</span>
                    </li>
                </ul>
                {!c.open_now && c.next_open ? (
                    <p className="igr:text-support igr:font-medium">
                        {t('consent.sending.country.nextOpen', {
                            when: when(c.next_open),
                        })}
                    </p>
                ) : null}
                </div>
                <div className={wide ? 'igr:max-md:border-t igr:max-md:pt-4 igr:md:border-l igr:md:pl-12' : 'igr:border-t igr:pt-4'}>
                    <p className="igr:mb-1.5 igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                        <CalendarOff className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                        {t('consent.sending.holidays')}
                    </p>
                    {c.holidays.length === 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground">{t('consent.sending.noHolidays')}</p>
                    ) : (
                        <ul className="igr:space-y-1.5 igr:text-support">
                            {c.holidays.map((h) => (
                                <li key={h.date} className="igr:flex igr:justify-between igr:gap-3">
                                    <span className="igr:text-muted-foreground">{h.name}</span>
                                    <span className="igr:tabular-nums">{holiday(h.date)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}

function FrequencyCard({ rules }: { rules: SendingRules }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const update = useUpdateSendingRules(workspace.id);
    const f = rules.frequency;
    const [perWeek, setPerWeek] = useState(f.per_week);
    const [oneChannel, setOneChannel] = useState(f.one_channel_per_week);
    // 0.47.0 (`ChatGuard`): las dos reglas de los chats, encendidas de fábrica.
    const [skipComplaints, setSkipComplaints] = useState(f.skip_complaints ?? true);
    const [pauseActiveChat, setPauseActiveChat] = useState(f.pause_active_chat ?? true);
    const dirty = perWeek !== f.per_week || oneChannel !== f.one_channel_per_week || skipComplaints !== (f.skip_complaints ?? true) || pauseActiveChat !== (f.pause_active_chat ?? true);
    const options = Array.from({ length: f.max_per_week }, (_, i) => i + 1);
    const submit = () =>
        update.mutate(
            { marketing_per_week: perWeek, one_channel_per_week: oneChannel, skip_complaints: skipComplaints, pause_active_chat: pauseActiveChat },
            { onSuccess: () => toast.success(t('consent.sending.frequency.saved')) },
        );
    const discard = () => {
        setPerWeek(f.per_week);
        setOneChannel(f.one_channel_per_week);
        setSkipComplaints(f.skip_complaints ?? true);
        setPauseActiveChat(f.pause_active_chat ?? true);
        update.reset();
    };
    useUnsaved(dirty, submit, { within: ['seccion'] });

    return (
        <div>
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Repeat className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    {t('consent.sending.frequency.title')}
                </CardTitle>
                <CardDescription>{t('consent.sending.frequency.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:divide-y igr:*:py-4 igr:*:first:pt-0 igr:*:last:pb-0">
                <div className="igr:flex igr:items-start igr:justify-between igr:gap-4">
                    <div>
                        <p className="igr:text-support igr:font-medium">{t('consent.sending.frequency.perDay')}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('consent.sending.frequency.perDayHelp')}</p>
                    </div>
                    <span className="igr:shrink-0 igr:text-support igr:font-semibold igr:whitespace-nowrap igr:tabular-nums">
                        {t('consent.sending.frequency.perDayValue', {
                            count: f.per_day,
                        })}
                    </span>
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-4">
                    <div>
                        <Label htmlFor="sending-per-week">{t('consent.sending.frequency.perWeek')}</Label>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {t('consent.sending.frequency.perWeekHelp', {
                                max: f.max_per_week,
                                recommended: f.default_per_week,
                            })}
                        </p>
                    </div>
                    <Select
                        id="sending-per-week"
                        className="igr:w-full igr:sm:w-60"
                        value={String(perWeek)}
                        disabled={!canManage}
                        onChange={(e) => setPerWeek(Number(e.target.value))}
                    >
                        {options.map((n) => (
                            <option key={n} value={n}>
                                {t('consent.sending.frequency.perWeekOption', {
                                    count: n,
                                })}
                                {n === f.default_per_week ? ` · ${t('consent.sending.frequency.recommended')}` : ''}
                            </option>
                        ))}
                    </Select>
                </div>
                <Switch
                    checked={oneChannel}
                    onCheckedChange={setOneChannel}
                    disabled={!canManage}
                    label={t('consent.sending.frequency.oneChannel')}
                    description={t('consent.sending.frequency.oneChannelHelp')}
                />
                <Switch
                    checked={skipComplaints}
                    onCheckedChange={setSkipComplaints}
                    disabled={!canManage}
                    label={t('consent.sending.frequency.skipComplaints')}
                    description={t('consent.sending.frequency.skipComplaintsHelp')}
                />
                <Switch
                    checked={pauseActiveChat}
                    onCheckedChange={setPauseActiveChat}
                    disabled={!canManage}
                    label={t('consent.sending.frequency.pauseActiveChat')}
                    description={t('consent.sending.frequency.pauseActiveChatHelp')}
                />
            </CardContent>
        </Card>
        <FieldError className="igr:mt-2" message={update.isError ? errorMessage(update.error, t) : undefined} />
        <SaveBar dirty={dirty} saving={update.isPending} onSave={submit} onDiscard={discard} saveLabel={t('consent.sending.frequency.save')} />
        </div>
    );
}

function DeferredCard({ rules }: { rules: SendingRules }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { week, waiting } = rules;
    const n = (v: number) => formatNumber(v, workspace.locale);
    const when = (iso: string) =>
        dateTimeFormat(workspace.locale, {
            weekday: 'long',
            day: 'numeric',
            month: 'short',
            hour: 'numeric',
            minute: '2-digit',
            timeZone: rules.timezone,
        }).format(new Date(iso));

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Hourglass className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {t('consent.sending.week.title')}
                </CardTitle>
                <CardDescription>{t('consent.sending.week.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                <p className="igr:text-support">
                    {week.total === 0
                        ? t('consent.sending.week.none')
                        : t('consent.sending.week.total', {
                              count: week.total,
                              n: n(week.total),
                          })}
                    {week.last_week_total > 0 ? (
                        <span className="igr:text-muted-foreground">
                            {' '}
                            {t('consent.sending.week.lastWeek', {
                                count: week.last_week_total,
                                n: n(week.last_week_total),
                            })}
                        </span>
                    ) : null}
                </p>
                {week.reasons.length > 0 ? (
                    <ul className="igr:divide-y igr:border-y igr:text-support">
                        {week.reasons.map((r) => (
                            <li key={r.reason} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-2">
                                <span>
                                    {t(`consent.sending.reasons.${r.reason}`, {
                                        defaultValue: t('consent.sending.reasons.other'),
                                    })}
                                </span>
                                <span className="igr:font-semibold igr:tabular-nums">{n(r.n)}</span>
                            </li>
                        ))}
                    </ul>
                ) : null}
                <p className="igr:text-support igr:text-muted-foreground">
                    {waiting.total === 0
                        ? t('consent.sending.waiting.none')
                        : waiting.next_at
                          ? t('consent.sending.waiting.someAt', {
                                count: waiting.total,
                                n: n(waiting.total),
                                when: when(waiting.next_at),
                            })
                          : t('consent.sending.waiting.some', {
                                count: waiting.total,
                                n: n(waiting.total),
                            })}
                </p>
            </CardContent>
        </Card>
    );
}
