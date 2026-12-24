import { Bell, BotMessageSquare, Building2, CalendarClock, CheckCheck, FileText, LifeBuoy, Megaphone, MessagesSquare, PlugZap, UserRoundPlus, Workflow } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import type { Workspace } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { EmptyState } from '@/components/ui/empty-state';
import { Field } from '@/components/ui/field';
import { FieldGroup } from '@/components/ui/field-group';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type NoticeGroupSettings,
    type NoticeItem,
    type NoticePreferencesData,
    type NoticeSection,
    useMarkNoticesRead,
    useNoticePreferences,
    useNotices,
    useSaveNoticePreferences,
} from './api';
import { useNoticeCenter } from './model';

// «Resumen de cada mañana» (0.15.0): cómo fue ayer y los puntos de «Para hoy», por correo, celular o WhatsApp (solo dueños y administradores).
// «Clientes de tu agencia» (0.87.0): lo que se les cae a los clientes de la agencia de la persona; quien no es de una no la recibe.
// «Cobros a tus clientes» (0.94.0): a quién le toca cobrarle hoy; solo para quien es dueño de la agencia.
// «Casos» (0.91.0): solo en un negocio que los usa, para no preguntar por algo que todavía no pasa.
const GROUPS: NoticeSection[] = ['appointments', 'leads', 'conversations', 'cases', 'campaigns', 'connections', 'agency', 'agency_charges', 'daily_summary'];
/** Los de la agencia: valen para todos sus clientes y se eligen también desde el negocio de uno. */
const AGENCY: readonly NoticeSection[] = ['agency', 'agency_charges'];
/** Los que se pueden pedir de todo el negocio o solo de lo de uno. */
const SCOPED: readonly NoticeSection[] = ['appointments', 'leads', 'conversations', 'cases'];

/** Por dónde entra quien no es del equipo de este negocio: los avisos de aquí no le llegan (0.87.0). */
function visitsVia(workspace: Pick<Workspace, 'support' | 'support_via'>): 'agency' | 'platform' | null {
    return workspace.support === true ? (workspace.support_via ?? 'agency') : null;
}

function kindIcon(kind: string) {
    if (kind.startsWith('appointment.')) return CalendarClock;
    if (kind.startsWith('lead.')) return UserRoundPlus;
    if (kind.startsWith('conversation.')) return MessagesSquare;
    if (kind.startsWith('case.')) return LifeBuoy;
    if (kind.startsWith('quote.')) return FileText;
    if (kind.startsWith('campaign.')) return Megaphone;
    if (kind.startsWith('connection.')) return PlugZap;
    if (kind.startsWith('agent.')) return BotMessageSquare;
    if (kind.startsWith('agency.')) return Building2;
    if (kind.startsWith('flow.')) return Workflow;
    return Bell;
}

/** El centro de avisos (lote 0.4.0): los avisos de la persona y «Mis avisos». Se baja perezoso con sus textos. */
export function NoticeCenter() {
    const { t } = useTranslation();
    const open = useNoticeCenter((s) => s.open);
    const setOpen = useNoticeCenter((s) => s.setOpen);
    const tab = useNoticeCenter((s) => s.tab);
    const setTab = useNoticeCenter((s) => s.setTab);

    return (
        <Sheet open={open} onOpenChange={setOpen}>
            <SheetContent side="right" className="igr:sm:max-w-md" aria-describedby="igr-notices-desc">
                <SheetHeader>
                    <SheetTitle className="igr:flex igr:items-center igr:gap-2">
                        <Bell className="igr:size-4 igr:text-primary" aria-hidden />
                        {t('notices.title')}
                    </SheetTitle>
                    <SheetDescription id="igr-notices-desc">{t('notices.description')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:overflow-y-auto">
                    <Tabs value={tab} onValueChange={(v) => setTab(v === 'preferences' ? 'preferences' : 'inbox')}>
                        <TabsList>
                            <TabsTrigger value="inbox">{t('notices.tabs.inbox')}</TabsTrigger>
                            <TabsTrigger value="preferences">{t('notices.tabs.preferences')}</TabsTrigger>
                        </TabsList>
                        <TabsContent value="inbox">{open && tab === 'inbox' ? <NoticeInbox onNavigate={() => setOpen(false)} /> : null}</TabsContent>
                        <TabsContent value="preferences">{tab === 'preferences' ? <NoticePreferencesForm /> : null}</TabsContent>
                    </Tabs>
                </SheetBody>
            </SheetContent>
        </Sheet>
    );
}

function NoticeInbox({ onNavigate }: { onNavigate: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const now = useNow();
    const list = useNotices(workspace.id, true);
    const read = useMarkNoticesRead(workspace.id);
    const items = list.data?.data ?? [];
    const unread = list.data?.unread ?? 0;

    const openItem = (item: NoticeItem) => {
        if (!item.read) read.mutate([item.id]);
        if (item.url) {
            onNavigate();
            void navigate(item.url);
        }
    };

    if (list.isPending) {
        return (
            <div className="igr:space-y-2" aria-busy>
                {[0, 1, 2].map((i) => (
                    <Skeleton key={i} className="igr:h-16" />
                ))}
            </div>
        );
    }
    if (blockedByError(list)) {
        return <Callout tone="danger" title={t('notices.error')} />;
    }
    if (items.length === 0) {
        const via = visitsVia(workspace);
        const body = via === null ? t('notices.empty.body') : t(`notices.empty.${via}`, { name: workspace.name });
        return <EmptyState icon={Bell} title={t('notices.empty.title')} description={body} size="compact" />;
    }

    return (
        <div className="igr:space-y-3">
            {unread > 0 ? (
                <div className="igr:flex igr:justify-end">
                    <Button size="sm" variant="ghost" onClick={() => read.mutate(null)} loading={read.isPending}>
                        <CheckCheck />
                        {t('notices.markAll')}
                    </Button>
                </div>
            ) : null}
            <ul className="igr:divide-y igr:rounded-lg igr:border">
                {items.map((item) => {
                    const Icon = kindIcon(item.kind);
                    return (
                        <li key={item.id}>
                            <button
                                type="button"
                                onClick={() => openItem(item)}
                                className={cn(
                                    'igr:flex igr:w-full igr:items-start igr:gap-3 igr:px-3 igr:py-3 igr:text-left igr:hover:bg-accent',
                                    !item.read && 'igr:bg-brand-soft/40',
                                )}
                            >
                                <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className={cn('igr:block igr:text-support', !item.read && 'igr:font-semibold')}>{item.title}</span>
                                    {item.body ? <span className="igr:mt-0.5 igr:line-clamp-2 igr:block igr:text-caption igr:text-muted-foreground">{item.body}</span> : null}
                                    {item.created_at ? (
                                        <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{formatRelative(item.created_at, i18n.language, now)}</span>
                                    ) : null}
                                </span>
                                {!item.read ? (
                                    <span className="igr:mt-1.5 igr:size-2 igr:shrink-0 igr:rounded-full igr:bg-primary" role="img" aria-label={t('notices.unread')} />
                                ) : null}
                            </button>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

/** «Mis avisos»: qué avisos le llegan a esta persona y por dónde. */
export function NoticePreferencesForm() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const prefs = useNoticePreferences(workspace.id);
    if (prefs.isPending) {
        return <Skeleton className="igr:h-64" />;
    }
    if (blockedByError(prefs)) {
        return <Callout tone="danger" title={t('notices.error')} />;
    }
    // Al guardar llega lo guardado: el formulario vuelve a empezar desde ahí.
    return <PreferencesFields key={JSON.stringify([prefs.data.settings, prefs.data.phone])} data={prefs.data} />;
}

function PreferencesFields({ data }: { data: NoticePreferencesData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const setOpen = useNoticeCenter((s) => s.setOpen);
    const save = useSaveNoticePreferences(workspace.id);
    const [draft, setDraft] = useState<NoticePreferencesData['settings']>(data.settings);
    const [phone, setPhone] = useState(data.phone ?? '');
    const set = (group: NoticeSection, patch: NoticeGroupSettings) => setDraft({ ...draft, [group]: { ...draft[group], ...patch } });
    const via = visitsVia(workspace);
    const groups = via === null ? GROUPS : AGENCY.filter((g) => data.channels[g] !== undefined);
    const canAddSelf = useCan('manageMembers') && via === 'agency';
    const wantsWhatsapp = groups.some((g) => draft[g]?.whatsapp === true);
    const phoneError = isApiError(save.error) ? save.error.fieldErrors.phone : undefined;
    // Quien viene a cambiar un aviso (0.89.0: el resumen de la mañana, desde su correo) llega a ese grupo, no al principio.
    const at = useNoticeCenter((s) => s.at);
    const asked = useRef<HTMLFieldSetElement>(null);
    useEffect(() => {
        asked.current?.scrollIntoView({ block: 'center' });
        asked.current?.querySelector<HTMLElement>('[role="switch"]')?.focus({ preventScroll: true });
    }, [at]);

    const visiting =
        via === null ? null : (
            <Callout title={t('notices.prefs.visiting.title', { name: workspace.name })}>
                {t(via === 'platform' ? 'notices.prefs.visiting.platform' : groups.length > 0 ? 'notices.prefs.visiting.agency' : 'notices.prefs.visiting.other')}
                {canAddSelf ? (
                    <>
                        {' '}
                        {t('notices.prefs.visiting.addSelf')}{' '}
                        <Link to={`/w/${workspace.id}/equipo?invitar=1`} onClick={() => setOpen(false)} className="igr:font-medium igr:text-primary igr:hover:underline">
                            {t('nav.team')}
                        </Link>
                        .
                    </>
                ) : null}
            </Callout>
        );
    if (groups.length === 0) return visiting;

    return (
        <form
            className="igr:space-y-5"
            onSubmit={(e) => {
                e.preventDefault();
                const mine = via === null ? { settings: draft, phone: phone.trim() === '' ? null : phone.trim() } : { settings: Object.fromEntries(groups.map((g) => [g, draft[g]])) };
                save.mutate(mine, { onSuccess: () => toast.success(t('notices.prefs.saved')) });
            }}
        >
            {visiting ?? <p className="igr:text-support igr:text-muted-foreground">{t('notices.prefs.intro')}</p>}
            {groups.map((group) => {
                const channels = data.channels[group];
                if (channels === undefined) return null;
                const scope = data.can_choose_scope && SCOPED.includes(group) ? draft[group]?.scope : undefined;
                if ((group === 'connections' || group === 'daily_summary') && !data.manager) return null;
                if (group === 'cases' && workspace.connections?.cases !== true) return null;
                return (
                    <FieldGroup key={group} ref={group === at ? asked : undefined} title={t(`notices.prefs.groups.${group}.title`)} contentClassName="igr:space-y-2">
                        <p className="igr:text-caption igr:text-muted-foreground">{t(`notices.prefs.groups.${group}.help`)}</p>
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                            {channels.map((channel) => (
                                <Switch
                                    key={channel}
                                    size="sm"
                                    checked={draft[group]?.[channel] === true}
                                    onCheckedChange={(checked) => set(group, { [channel]: checked })}
                                    label={t(`notices.prefs.channels.${channel}`)}
                                />
                            ))}
                        </div>
                        {group === 'conversations' && draft.conversations.push === true ? (
                            <Switch
                                size="sm"
                                checked={draft.conversations.preview !== false}
                                onCheckedChange={(checked) => set('conversations', { preview: checked })}
                                label={t('notices.prefs.preview.label')}
                                description={t('notices.prefs.preview.help')}
                            />
                        ) : null}
                        {group === 'daily_summary' && channels.some((channel) => draft.daily_summary[channel] === true) ? (
                            <SummaryTime value={draft.daily_summary} hours={data.hours} onChange={(patch) => set('daily_summary', patch)} />
                        ) : null}
                        {scope !== undefined ? (
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:pt-1">
                                <span className="igr:text-caption igr:text-muted-foreground">{t('notices.prefs.scope.label')}</span>
                                {(['all', 'mine'] as const).map((option) => (
                                    <label key={option} className="igr:flex igr:items-center igr:gap-1.5 igr:text-support">
                                        <input
                                            type="radio"
                                            name={`scope-${group}`}
                                            className="igr:size-4"
                                            checked={scope === option}
                                            onChange={() => set(group, { scope: option })}
                                        />
                                        {t(`notices.prefs.scope.${option}`)}
                                    </label>
                                ))}
                            </div>
                        ) : null}
                    </FieldGroup>
                );
            })}
            {wantsWhatsapp ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="igr-notice-phone">{t('notices.prefs.phone.label')}</Label>
                    <Input
                        id="igr-notice-phone"
                        type="tel"
                        inputMode="tel"
                        value={phone}
                        onChange={(e) => setPhone(e.target.value)}
                        placeholder={t('notices.prefs.phone.placeholder')}
                        aria-invalid={phoneError !== undefined}
                    />
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {t('notices.prefs.phone.help')}
                        {data.phone_hint ? ` ${t('notices.prefs.phone.fromSeller', { phone: data.phone_hint })}` : ''}
                    </p>
                    {phoneError ? <p className="igr:text-caption igr:text-destructive">{phoneError}</p> : null}
                </div>
            ) : null}
            <p className="igr:text-caption igr:text-muted-foreground">
                {t('notices.prefs.pushHelp')}{' '}
                <Link to={`/w/${workspace.id}/celular`} onClick={() => setOpen(false)} className="igr:font-medium igr:text-primary igr:hover:underline">
                    {t('nav.phoneLink')}
                </Link>
            </p>
            <Button type="submit" disabled={save.isPending}>
                {t('notices.prefs.save')}
            </Button>
        </form>
    );
}

/** A qué hora llega el resumen de cada mañana y qué días (0.89.0). */
function SummaryTime({ value, hours, onChange }: { value: NoticeGroupSettings; hours: number[]; onChange: (patch: NoticeGroupSettings) => void }) {
    const { t, i18n } = useTranslation();
    const time = dateTimeFormat(i18n.language, { hour: 'numeric', minute: '2-digit' });
    return (
        <div className="igr:space-y-3 igr:pt-1">
            <Field label={t('notices.prefs.hour.label')} hint={t('notices.prefs.hour.help')} className="igr:max-w-48">
                {(field) => (
                    <Select {...field} value={value.hour ?? 7} onChange={(e) => onChange({ hour: Number(e.target.value) })}>
                        {hours.map((hour) => (
                            <option key={hour} value={hour}>
                                {time.format(new Date(2026, 0, 1, hour))}
                            </option>
                        ))}
                    </Select>
                )}
            </Field>
            <Switch
                size="sm"
                checked={value.business_days === true}
                onCheckedChange={(checked) => onChange({ business_days: checked })}
                label={t('notices.prefs.businessDays.label')}
                description={t('notices.prefs.businessDays.help')}
            />
        </div>
    );
}
