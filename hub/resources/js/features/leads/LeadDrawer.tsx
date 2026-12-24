import { Banknote, CalendarPlus, CircleCheck, CircleX, CreditCard, FileText, Send, UserRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { DescriptionList, ErrorState, FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { MoreMenu } from '@/components/ui/more-menu';
import { PickMenu } from '@/components/ui/pick-menu';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SIDE_SECTIONS, SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { serverProblems } from '@/lib/forms';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useContactServices } from '@/features/contacts/api';
import { errorMessage } from '@/features/contacts/errors';
import type { NonBusiness } from '@/features/contacts/relationship';
import { APPOINTMENT_TONE, AppointmentDue } from '@/features/contacts/profile/ServicesTab';
import { localDate } from '@/features/agenda/model';
import { ChatPeek } from '@/features/inbox/ChatPeek';
import { ContactPackagesCard } from '@/features/packages/ContactPackagesCard';
import { ChargesCard } from '@/features/payments/ChargesCard';
import { LazyChargeDialog } from '@/features/payments/LazyChargeDialog';
import { useQuoteSheet } from '@/features/sales-quotes/open';
import { QuotesSection } from '@/features/sales-quotes/QuotesSection';
import { useAddNote, useLead, useLeadReviewActions, useLeadSettings, useMoveLead, useTeam, useUpdateLead } from './api';
import { useLeadNotices } from '@/features/notices/api';
import { NoticeLogList } from '@/features/notices/NoticeLogList';
import { blockedByError } from '@/lib/staleQuery';
import { BriefCard } from './BriefCard';
import { asksFrom, listOf } from './close/asks';
import { LeadFilesCard } from './close/LeadFilesCard';
import { LeadNow } from './close/LeadNow';
import { lostLine } from './close/lost';
import { LostWhy } from './close/LostWhy';
import { useAskSheet } from './close/useAskSheet';
import { FormAnswers } from './FormAnswers';
import { MoveFunnelDialog } from './FunnelFields';
import { importedLine } from './import/importedLine';
import { QualificationCard } from './QualificationCard';
import { TasksCard } from './TasksCard';
import { TemperatureTag } from './TemperatureTag';
import { NotLeadItems } from './NotLeadMenu';
import { PaidSoFar } from './PaidSoFar';
import type { Activity, LeadDetail, ScoreReason, Stage } from './types';
import { useStageMove } from './useStageMove';

/**
 * La ficha de un lead en un cajón lateral (a pantalla completa en el celular): quién es y qué pide, las acciones
 * (ganado, perdido, agendar, ver su perfil), etapa y vendedor, el siguiente paso, el resumen automático de la
 * conversación, las preguntas de calificación, sus citas y cotizaciones, tareas, de dónde vino, el puntaje con sus
 * razones, la historia y las notas.
 */
export function LeadDrawer({ id, onClose }: { id: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const lead = useLead(workspace.id, id);
    return (
        <Sheet open={id !== null} onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <SheetContent side="right" className="igr:max-w-xl" aria-describedby={undefined}>
                <StaleLine query={lead} className="igr:m-3 igr:mb-0" />
                {blockedByError(lead) ? (
                    <SheetBody>
                        <SheetTitle className="igr:sr-only">{t('leads.drawer.loading')}</SheetTitle>
                        <ErrorState error={lead.error} onRetry={() => void lead.refetch()} />
                    </SheetBody>
                ) : lead.isPending ? (
                    <>
                        <SheetHeader>
                            <SheetTitle>{t('leads.drawer.loading')}</SheetTitle>
                        </SheetHeader>
                        <SheetBody>
                            <Skeleton className="igr:h-96" />
                        </SheetBody>
                    </>
                ) : (
                    <Detail lead={lead.data} onClose={onClose} />
                )}
            </SheetContent>
        </Sheet>
    );
}

/** Los datos que sí se saben: sin valor no hay renglón. */
function facts(rows: { label: string; value: string | null | undefined }[]): { label: string; value: string }[] {
    return rows.filter((r): r is { label: string; value: string } => typeof r.value === 'string' && r.value !== '');
}

function Detail({ lead, onClose }: { lead: LeadDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seeAll = useCan('viewAllContacts');
    const move = useMoveLead(workspace.id);
    const update = useUpdateLead(workspace.id);
    const review = useLeadReviewActions(workspace.id);
    const stages = lead.pipeline_stages;
    const stageMove = useStageMove(stages);
    const { ask, sheet } = useAskSheet();
    const [charging, setCharging] = useState(false);
    const quotes = useQuoteSheet();
    const pipelines = useLeadSettings(workspace.id).data?.pipelines ?? [];
    const pipeline = pipelines.find((p) => p.id === lead.pipeline_id) ?? pipelines.find((p) => p.is_default);
    const [moving, setMoving] = useState(false);
    // Quien lo tiene a cargo aparece aunque ya no esté en el equipo.
    const team = (useTeam(workspace.id).data?.data ?? []).map((m) => ({ value: m.id, label: m.name }));
    const people = lead.owner && !team.some((m) => m.value === lead.owner?.id) ? [...team, { value: lead.owner.id, label: lead.owner.name }] : team;
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    const open = lead.won_at === null && lead.lost_at === null;
    // De un lead cerrado se cotiza otra cosa a la misma persona (0.92.0): al mandarla se abre su lead nuevo.
    const quoteFor = lead.contact === null ? null : open ? { lead: lead.id } : { contact: lead.contact.id };
    // Lo que pagó por fuera se anota aquí (0.85.0), salvo si lo ganó un pedido: esa venta y sus pagos están en la tienda.
    const pays = lead.won_order !== true && lead.charges !== null && lead.charges !== undefined;
    const won = stages.find((s) => s.kind === 'won');
    const lost = stages.find((s) => s.kind === 'lost');
    const ads = [lead.source.has_gclid ? 'Google' : null, lead.source.has_fbclid ? 'Meta' : null].filter(Boolean).join(', ');
    const form = lead.source.form_name ?? null;
    // Solo se dice «Enviado» si salió para algún anuncio (0.85.0): sin ninguno conectado, la historia dice que no se avisó.
    const told = lead.activities.find((a) => a.kind === 'conversion' && a.data.kind !== 'qualified');
    const adsTold = lead.offline_conversion_at !== null && (told === undefined || told.data.status === 'queued') ? lead.offline_conversion_at : null;
    // Lo que se sabe de su llegada; lo que no se sabe no deja un renglón con una raya.
    const source = facts([
        { label: t('leads.drawer.channel'), value: lead.channel ? t(`leads.channels.${lead.channel}`, { defaultValue: lead.channel_label ?? lead.channel }) : null },
        { label: t('leads.drawer.campaign'), value: lead.source.utm_campaign },
        { label: t('leads.drawer.page'), value: lead.source.page },
        {
            label: t('leads.drawer.form'),
            value: lead.source.is_test ? t('leads.drawer.formTest', { form: form ?? '—' }) : lead.source.is_recovered ? t('leads.drawer.formRecovered', { form: form ?? '—' }) : form,
        },
        { label: t('leads.drawer.adClick'), value: ads },
        {
            label: t('leads.drawer.offline'),
            value: adsTold !== null ? t('leads.drawer.offlineSent', { at: formatDateTime(adsTold, workspace.locale, workspace.timezone) }) : ads !== '' && open ? t('leads.drawer.offlinePending') : null,
        },
    ]);
    const bookings = (workspace.modules ?? null) === null || (workspace.modules ?? []).includes('bookings');
    // «No es un lead» (lote 0.4.2): sale del embudo sin contar como perdido; con una relación, también la marca.
    const notALead = (relationship: NonBusiness | null) =>
        review.notALead.mutate(
            { id: lead.id, relationship },
            {
                onSuccess: () => {
                    toast.success(relationship ? t(`contacts.relationship.saved.${relationship}`) : t('leads.notLead.done'), relationship ? t('leads.notLead.doneHelp') : undefined);
                    onClose();
                },
                onError: fail,
            },
        );
    return (
        <>
            <SheetHeader className="igr:gap-2">
                <div className="igr:flex igr:items-center igr:gap-3">
                    <Avatar name={lead.contact?.name ?? null} seed={lead.contact?.id} size="lg" />
                    <div className="igr:min-w-0">
                        <SheetTitle className="igr:truncate">{lead.contact?.name ?? t('leads.noName')}</SheetTitle>
                        <SheetDescription>{[lead.service ?? lead.need ?? t('leads.noService'), lead.contact?.city].filter(Boolean).join(' · ')}</SheetDescription>
                    </div>
                </div>
                {/* La etapa y el valor no se repiten aquí: están abajo, en los campos que los cambian (0.84.0). */}
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                    {open ? <TemperatureTag value={lead.temperature}>{t('leads.drawer.temperature', { temperature: t(`leads.temperature.${lead.temperature}`), score: lead.score })}</TemperatureTag> : null}
                    <span>{t(`leads.origins.${lead.origin}`)}</span>
                </div>
            </SheetHeader>
            <SheetBody className={cn(SIDE_SECTIONS, 'igr:p-0 igr:text-support igr:[&>*]:px-5')}>
                <div className="igr:space-y-4">
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {open && won ? (
                            <Button size="sm" onClick={() => stageMove.request(lead, won)} disabled={stageMove.busy}>
                                <CircleCheck />
                                {t('leads.drawer.markWon')}
                            </Button>
                        ) : null}
                        {lead.charges?.ready ? (
                            <Button size="sm" variant="outline" onClick={() => setCharging(true)}>
                                <CreditCard />
                                {t('payments.card.charge')}
                            </Button>
                        ) : null}
                        {quoteFor ? (
                            <Button size="sm" variant="outline" onClick={() => quotes.start(quoteFor)}>
                                <FileText />
                                {t('quoteStrip.quote')}
                            </Button>
                        ) : null}
                        {bookings && lead.contact ? (
                            <Button size="sm" variant="outline" asChild>
                                <Link to={`/w/${workspace.id}/agenda?nueva=${lead.contact.id}`}>
                                    <CalendarPlus />
                                    {t('leads.drawer.book')}
                                </Link>
                            </Button>
                        ) : null}
                        {lead.contact ? (
                            <Button size="sm" variant="outline" asChild>
                                <Link to={`/w/${workspace.id}/contactos/${lead.contact.id}`}>
                                    <UserRound />
                                    {t('leads.drawer.profileShort')}
                                </Link>
                            </Button>
                        ) : null}
                        {open || pays ? (
                            // «Anotar un pago», «No continuó» y «No es un lead» en «Más»: las acciones caben en una línea (0.59.0).
                            <MoreMenu label={t('leads.more')} align="start" size="sm">
                                {pays ? (
                                    <DropdownMenuItem onSelect={() => stageMove.pay(lead)}>
                                        <Banknote />
                                        {t('payments.record.open')}
                                    </DropdownMenuItem>
                                ) : null}
                                {open && lost ? (
                                    <DropdownMenuItem onSelect={() => stageMove.request(lead, lost)} disabled={stageMove.busy}>
                                        <CircleX />
                                        {t('leads.drawer.markLost')}
                                    </DropdownMenuItem>
                                ) : null}
                                {open ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <NotLeadItems onPick={(relationship) => notALead(relationship)} onOnlyThis={() => notALead(null)} />
                                    </>
                                ) : null}
                            </MoreMenu>
                        ) : null}
                    </div>

                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <PickMenu
                            label={t('leads.drawer.stage')}
                            value={lead.stage}
                            disabled={stageMove.busy}
                            options={stages.map((s) => ({ value: s.key, label: s.label }))}
                            onPick={(key) => {
                                const stage = stages.find((s) => s.key === key);
                                if (stage) stageMove.request(lead, stage);
                            }}
                        />
                        {/* Con más de un embudo (0.78.0): en cuál está y «Cambiar» para pasarlo a otro con su etapa de llegada. */}
                        {pipelines.length > 1 && pipeline ? (
                            <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:sm:col-span-2">
                                <span className="igr:min-w-0 igr:truncate igr:text-muted-foreground">{t('leads.funnel.in', { name: pipeline.name })}</span>
                                {open ? (
                                    <Button type="button" variant="ghost" size="sm" onClick={() => setMoving(true)}>
                                        {t('leads.funnel.change')}
                                    </Button>
                                ) : null}
                            </p>
                        ) : null}
                        <PickMenu
                            label={t('leads.drawer.owner')}
                            value={lead.owner?.id ?? ''}
                            disabled={!seeAll || update.isPending}
                            options={[{ value: '', label: t('leads.unassigned') }, ...people]}
                            onPick={(owner) => update.mutate({ id: lead.id, owner_id: owner || null }, { onError: fail })}
                        />
                    </div>
                    {/* En qué quedó y qué le falta de lo que pide su etapa (0.92.0). */}
                    <LeadNow lead={lead} name={lead.contact?.name ?? null} onComplete={(asks) => stageMove.complete(lead, asks)} />
                    {lead.lost_at !== null ? <LostWhy lead={lead} /> : null}
                </div>

                {/* K2 (0.27.0): los últimos mensajes y «Abrir chat», con los permisos de la bandeja. */}
                {lead.contact ? <ChatPeek chat={lead.chat} contactId={lead.contact.id} ns="leads.chat" /> : null}

                <EditableFields lead={lead} />

                <BriefCard key={lead.brief_updated_at ?? 'empty'} leadId={lead.id} brief={lead.brief} editable />

                <QualificationCard qualification={lead.qualification} />

                {lead.contact ? <ServicesBlock contactId={lead.contact.id} /> : null}

                <TasksCard leadId={lead.id} tasks={lead.tasks} />

                {/* Sus cotizaciones (0.92.0): en qué va cada una y lo que sigue; no sale si nunca se le ha cotizado. */}
                {lead.contact && quoteFor ? <QuotesSection contact={lead.contact.id} target={quoteFor} /> : null}

                <LeadFilesCard leadId={lead.id} />

                {/* Cobros (0.51.0): «Cobrar» con Mercado Pago o Wompi, los pagos de la persona y cuánto falta de este negocio (0.85.0). */}
                {lead.charges ? (
                    <ChargesCard source={{ kind: 'lead', id: lead.id }} charges={lead.charges} hasChat={!!lead.chat?.conversation_id} onRecord={pays ? () => stageMove.pay(lead) : undefined}>
                        <PaidSoFar lead={lead} />
                    </ChargesCard>
                ) : null}

                {/* Sus paquetes de sesiones (0.83.0): no sale si el negocio no los usa. */}
                {lead.contact ? <ContactPackagesCard key={lead.contact.id} contact={lead.contact} /> : null}

                <SideSection title={t('leads.drawer.contact')}>
                    <DescriptionList
                        items={facts([
                            { label: t('leads.drawer.email'), value: lead.email },
                            { label: t('leads.drawer.phone'), value: lead.phone },
                            {
                                label: t('leads.drawer.firstResponse'),
                                // Del que vino de otro programa (0.92.0) no se sabe cuándo le respondieron allá.
                                value: lead.origin === 'import' ? null : lead.first_response_at ? formatDateTime(lead.first_response_at, workspace.locale, workspace.timezone) : t('leads.noResponse'),
                            },
                        ])}
                    />
                </SideSection>

                <FormAnswers forms={lead.form_answers} />

                {source.length > 0 ? (
                    <SideSection title={t('leads.drawer.source')}>
                        <DescriptionList items={source} />
                    </SideSection>
                ) : null}

                {lead.score_reasons.length > 0 ? (
                    <SideSection title={t('leads.drawer.score', { score: lead.score })}>
                        <ul className="igr:space-y-1.5">
                            {lead.score_reasons.map((r, i) => (
                                <ReasonRow key={`${r.signal}-${i}`} reason={r} />
                            ))}
                        </ul>
                    </SideSection>
                ) : null}

                <NoticesBlock leadId={lead.id} />
                <Timeline activities={lead.activities} stages={[...stages, ...pipelines.flatMap((p) => p.stages)]} currency={lead.currency} />
                <NoteForm id={lead.id} />
            </SheetBody>

            {moving ? (
                <MoveFunnelDialog
                    pipelines={pipelines.filter((p) => p.id !== pipeline?.id)}
                    loading={move.isPending}
                    onCancel={() => setMoving(false)}
                    onConfirm={(to, stage) => {
                        const body = { id: lead.id, stage, pipeline: to.id };
                        const done = () => {
                            setMoving(false);
                            toast.success(t('leads.funnel.done', { name: to.name }));
                        };
                        move.mutate(body, {
                            onSuccess: done,
                            onError: (e) => {
                                // La etapa de llegada también puede pedir datos (0.92.0).
                                const asks = asksFrom(e);
                                if (asks === null) return fail(e);
                                setMoving(false);
                                ask({ asks, name: lead.contact?.name ?? null, mode: 'move', send: (answer) => move.mutateAsync({ ...body, ...answer }), done });
                            },
                        });
                    }}
                />
            ) : null}
            {sheet}
            {stageMove.dialog}
            {lead.charges?.ready ? (
                <LazyChargeDialog
                    open={charging}
                    onOpenChange={setCharging}
                    source={{ kind: 'lead', id: lead.id }}
                    provider={lead.charges.provider}
                    currency={lead.charges.currency}
                    hasChat={!!lead.chat?.conversation_id}
                />
            ) : null}
        </>
    );
}

/** Qué se le avisó al equipo por este lead y al cliente por sus citas (lote 0.4.0, docs/avisos.md §4). */
function NoticesBlock({ leadId }: { leadId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const notices = useLeadNotices(workspace.id, leadId);
    const failed = blockedByError(notices);
    if (!failed && (notices.data?.data ?? []).length === 0) return null;
    return (
        <SideSection title={t('notices.title')}>
            <NoticeLogList rows={notices.data?.data} loading={false} error={failed} withCustomerCheck={false} />
        </SideSection>
    );
}

/** Las citas de la persona del lead y lo que calculó en el cotizador de la página (lo mismo que ve su perfil, sin pedir dos veces). */
function ServicesBlock({ contactId }: { contactId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const services = useContactServices(workspace.id, contactId);
    const data = services.data;
    if (data === undefined || (data.appointments.length === 0 && data.quotes.length === 0)) return null;
    return (
        <SideSection title={t(data.quotes.length > 0 ? 'leads.drawer.appointmentsAndCalculator' : 'leads.drawer.appointments')}>
            <ul className="igr:divide-y">
                {data.appointments.slice(0, 5).map((a) => (
                    <li key={a.id} className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:py-2">
                        <span className="igr:min-w-0">
                            <span className="igr:block igr:font-medium igr:tabular-nums">{formatDateTime(a.starts_at, workspace.locale, workspace.timezone)}</span>
                            <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{a.service ?? '—'}</span>
                            <AppointmentDue appointment={a} />
                        </span>
                        <Badge variant={APPOINTMENT_TONE[a.status]}>{t(`contacts.appointmentStatus.${a.status}`)}</Badge>
                    </li>
                ))}
                {data.quotes.slice(0, 3).map((q) => (
                    <li key={q.id} className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:py-2">
                        <span className="igr:min-w-0">
                            <span className="igr:block igr:truncate igr:font-medium">{q.calculator ?? t('leads.drawer.quote')}</span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{formatDateTime(q.created_at, workspace.locale, workspace.timezone)}</span>
                        </span>
                        <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">{formatMoney(q.estimate_max ?? q.estimate_min, q.currency, workspace.locale)}</span>
                    </li>
                ))}
            </ul>
        </SideSection>
    );
}

export function EditableFields({ lead }: { lead: LeadDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateLead(workspace.id);
    const [value, setValue] = useState((lead.value ?? '').replace(/\.00$/, ''));
    const [service, setService] = useState(lead.service ?? '');
    const [nextStep, setNextStep] = useState(lead.next_step ?? '');
    // El día en la zona del negocio (0.78.0): solo se manda si cambió, así no pierde la hora que traía de otra app.
    const savedAt = lead.next_step_at ? localDate(lead.next_step_at, workspace.timezone) : '';
    const [nextAt, setNextAt] = useState(savedAt);
    const dirty = value !== (lead.value ?? '').replace(/\.00$/, '') || service !== (lead.service ?? '') || nextStep !== (lead.next_step ?? '') || nextAt !== savedAt;
    const submit = () =>
        update.mutate(
            { id: lead.id, value: value === '' ? null : value, service: service.trim() || null, next_step: nextStep.trim() || null, ...(nextAt !== savedAt ? { next_step_at: nextAt || null } : {}) },
            { onSuccess: () => toast.success(t('leads.drawer.saved')) },
        );
    const problems = serverProblems(update.error, ['value', 'service', 'next_step', 'next_step_at'], t('errors.generic'));
    // Un enlace del cajón («Abrir el chat») lleva a otra pantalla; cerrarlo ya pregunta solo (`SheetContent`).
    useUnsaved(dirty, submit);
    return (
        <form
            className="igr:grid igr:gap-3 igr:sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                submit();
            }}
        >
            <div className="igr:space-y-1">
                <Label htmlFor="lead-value">{t('leads.drawer.value')}</Label>
                <MoneyInput id="lead-value" currency={workspace.currency} locale={workspace.locale} value={value} onValueChange={setValue} />
                <FieldError message={problems.field.value} />
            </div>
            <div className="igr:space-y-1">
                <Label htmlFor="lead-service">{t('leads.drawer.service')}</Label>
                <Input id="lead-service" maxLength={160} value={service} onChange={(e) => setService(e.target.value)} />
                <FieldError message={problems.field.service} />
            </div>
            <div className="igr:space-y-1">
                <Label htmlFor="lead-next">{t('leads.drawer.nextStep')}</Label>
                <Input id="lead-next" maxLength={255} value={nextStep} onChange={(e) => setNextStep(e.target.value)} placeholder={t('leads.drawer.nextStepPlaceholder')} />
                <FieldError message={problems.field.next_step} />
            </div>
            <div className="igr:space-y-1">
                <Label htmlFor="lead-next-at">{t('leads.drawer.nextStepAt')}</Label>
                <Input id="lead-next-at" type="date" value={nextAt} onChange={(e) => setNextAt(e.target.value)} />
                <FieldError message={problems.field.next_step_at} />
            </div>
            {dirty ? (
                <div className="igr:space-y-2 igr:sm:col-span-2">
                    <FieldError message={problems.general} />
                    <Button type="submit" size="sm" loading={update.isPending}>
                        {t('common.save')}
                    </Button>
                </div>
            ) : null}
        </form>
    );
}

function ReasonRow({ reason }: { reason: ScoreReason }) {
    const { t } = useTranslation();
    const detail = reason.detail ?? {};
    const extra =
        reason.signal === 'pricing_page'
            ? t('leads.reasons.views', { count: Number(detail.views ?? 1) })
            : reason.signal === 'decay'
              ? t('leads.reasons.weeks', { count: Number(detail.weeks ?? 1) })
              : reason.signal === 'service_area' && typeof detail.city === 'string'
                ? detail.city
                : reason.signal === 'ai'
                  ? reason.reason
                  : reason.signal === 'qualification'
                    ? t('leads.reasons.answered', { count: Number(detail.answered ?? 0) })
                    : null;
    return (
        <li className="igr:flex igr:items-start igr:justify-between igr:gap-3">
            <span>
                {t(`leads.reasons.${reason.signal}`, { defaultValue: reason.signal })}
                {extra ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{extra}</span> : null}
            </span>
            <span className="igr:shrink-0 igr:font-medium igr:tabular-nums">
                {reason.points > 0 ? '+' : ''}
                {reason.points}
            </span>
        </li>
    );
}

function Timeline({ activities, stages, currency }: { activities: Activity[]; stages: Stage[]; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const str = (v: unknown, fallback = ''): string => (typeof v === 'string' || typeof v === 'number' ? String(v) : fallback);
    const label = (k: unknown) => stages.find((s) => s.key === k)?.label ?? str(k);
    const text = (a: Activity): string => {
        const d = a.data;
        switch (a.kind) {
            case 'created':
                if (d.origin === 'import') return importedLine({ ...d, outcome: 'born' }, t); // 0.92.0: se creó allá
                return t('leads.timeline.created', { origin: t(`leads.origins.${str(d.origin, 'form')}`), score: Number(d.score ?? 0) });
            case 'intake':
                return t('leads.timeline.intake', { origin: t(`leads.origins.${str(d.origin, 'form')}`) });
            case 'stage_undone':
                // 0.84.0: «Deshacer» después de moverlo.
                return t('leads.timeline.stageUndone', { from: label(d.from), to: label(d.to) });
            case 'stage': {
                if (d.reopened) return t('leads.timeline.reopened');
                if (typeof d.funnel === 'object' && d.funnel !== null) return t('leads.timeline.funnel', { name: str((d.funnel as Record<string, unknown>).to), stage: label(d.to) });
                // 0.41.0: pasó solo a ganado porque pagó un pedido en la tienda.
                const order = d.order === undefined ? '' : ` · ${str(d.order) !== '' ? t('leads.timeline.order', { number: str(d.order) }) : t('leads.timeline.orderPaid')}`;
                // El porqué (`why`): lo deja la IA cuando lo pasa de etapa (0.46.0) o el pago que lo ganó o que se deshizo.
                const why = d.why ? ` · ${a.actor === 'ai' ? t('leads.timeline.why', { why: str(d.why) }) : str(d.why)}` : '';
                // 0.92.0: por qué se perdió, y lo que quedó sin anotar al pasarlo.
                const lost = lostLine({ lost_label: str(d.reason_label), lost_reason: str(d.reason) });
                const without = Array.isArray(d.without) && d.without.length > 0 ? ` · ${t('leadClose.history.without', { fields: listOf(d.without.map(String), workspace.locale) })}` : '';
                return t('leads.timeline.stage', { from: label(d.from), to: label(d.to) }) + (lost ? ` · ${lost}` : '') + without + order + why;
            }
            case 'filled':
                return t('leadClose.history.filled', { fields: listOf(Array.isArray(d.fields) ? d.fields.map(String) : [], workspace.locale) });
            case 'lost_reason': {
                const reason = lostLine({ lost_label: str(d.reason_label), lost_reason: str(d.reason) });
                return reason ? t('leadClose.history.lostReason', { reason }) : t('leadClose.history.lostReasonNone');
            }
            case 'score':
                return d.signal === 'ai' ? t('leads.timeline.ai', { points: Number(d.points ?? 0), reason: str(d.reason) }) : t('leads.timeline.score', { from: Number(d.from ?? 0), to: Number(d.to ?? 0) });
            case 'alert':
                return t(`leads.timeline.alert_${str(d.channel, 'none')}`, { defaultValue: t('leads.timeline.alert_none') });
            case 'owner':
                return t('leads.timeline.owner', { name: str(d.to_name, t('leads.unassigned')) });
            case 'value':
                // 0.76.0: el pedido pagado se enlazó a este lead que ya estaba ganado y le puso su total.
                return (
                    t('leads.timeline.value', { value: d.value ? formatMoney(str(d.value), currency, workspace.locale) : '—' }) +
                    (d.order === undefined ? '' : ` · ${str(d.order) !== '' ? t('leads.timeline.order', { number: str(d.order) }) : t('leads.timeline.orderPaid')}`)
                );
            case 'payment': {
                // 0.85.0: un pago más de un lead que ya estaba ganado, o uno que salió.
                const amount = formatMoney(str(d.back ?? d.amount), currency, workspace.locale);
                if (d.back !== undefined) return t(d.undone ? 'leads.timeline.paymentUndone' : 'leads.timeline.paymentBack', { amount });
                return [t(d.concept ? 'leads.timeline.paymentFor' : 'leads.timeline.payment', { amount, concept: str(d.concept) }), d.method ? `(${str(d.method)})` : ''].filter(Boolean).join(' ');
            }
            case 'message':
                return d.from === 'today' ? t('leads.timeline.fromToday', { channel: t(`today.channels.${str(d.channel, 'none')}`) }) : t('leads.timeline.firstResponse');
            case 'task':
                return t(d.kind === 'call' ? 'leads.timeline.call' : 'leads.timeline.task');
            case 'outcome': {
                // 0.92.0: cómo le fue y qué sigue.
                const what = str(d.title) || t(d.kind === 'call' ? 'leadClose.history.outcomeCall' : 'leadClose.history.outcomeTask');
                const how = d.outcome ? t(`leadClose.outcome.keys.${str(d.outcome)}`, { defaultValue: '' }) : '';
                const next = d.next && d.next !== 'none' ? t(`leadClose.history.next.${str(d.next)}`, { defaultValue: '', when: d.due_at ? formatDateTime(str(d.due_at), workspace.locale, workspace.timezone) : '' }).trim() : '';
                return [how ? t('leadClose.history.outcome', { title: what, outcome: how }) : what, str(d.note), next].filter(Boolean).join(' · ');
            }
            case 'file': {
                const count = Number(d.count ?? 1);
                return t(d.from === 'chat' ? 'leadClose.history.fileChat' : 'leadClose.history.file', { count, formatted: formatNumber(count, workspace.locale) });
            }
            case 'file_removed':
                return t('leadClose.history.fileRemoved');
            case 'followup':
                return d.denied ? t('leads.timeline.followupDenied', { step: Number(d.step ?? 1) }) : t('leads.timeline.followup', { step: Number(d.step ?? 1), channel: t(`today.channels.${str(d.channel, 'none')}`) });
            case 'conversion':
                // 0.46.0: el lead llegó a la etapa calificada y se avisó (o no) a Meta; desde la 0.80.0, también a Google Ads y LinkedIn.
                if (d.kind === 'qualified') {
                    const status = str(d.status, 'queued');
                    const platforms = (Array.isArray(d.platforms) && d.platforms.length > 0 ? (d.platforms as string[]) : ['meta']).map((p) => t(`leads.timeline.platform.${p}`, { defaultValue: p })).join(', ');
                    return t(status === 'skipped' ? `leads.timeline.qualified_skipped_${str(d.reason, 'consent')}` : `leads.timeline.qualified_${status}`, { platforms, defaultValue: t('leads.timeline.qualified_queued', { platforms }) });
                }
                return t(`leads.timeline.conversion_${str(d.status, 'queued')}`);
            case 'brief': {
                const fields = (Array.isArray(d.fields) ? (d.fields as string[]) : []).map((f) => t(`leads.brief.fields.${f}`, { defaultValue: f })).join(', ');
                return a.actor === 'ai' ? t('leads.timeline.briefAi', { fields }) : t('leads.timeline.briefUser', { fields });
            }
            case 'qualification':
                return d.disqualified ? t('leads.timeline.qualificationOut') : t('leads.timeline.qualification');
            case 'routed':
                return t(`leads.timeline.routed_${str(d.action, 'agent')}`, { defaultValue: t('leads.timeline.routed_agent') });
            case 'proposal':
                // 0.80.0: avisos de Imagina Proposals. El total va con su moneda, que puede no ser la del negocio.
                return t(`leads.timeline.proposal_${str(d.step, 'viewed')}`, { number: str(d.number) }).trim() + (d.total ? ` · ${formatMoney(str(d.total), str(d.currency, currency), workspace.locale)}` : '');
            case 'note':
                return str(d.body);
            case 'imported':
                // 0.92.0: vino en el embudo que se trajo de otro programa.
                return importedLine(d, t);
            default:
                return a.kind;
        }
    };
    return (
        <SideSection title={t('leads.drawer.timeline')}>
            <ol className="igr:space-y-2 igr:border-l igr:pl-3">
                {activities.map((a) => (
                    <li key={a.id}>
                        <p className={a.kind === 'note' ? 'igr:whitespace-pre-wrap igr:rounded-md igr:bg-muted/50 igr:p-2' : undefined}>{text(a)}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {formatDateTime(a.at, workspace.locale, workspace.timezone)} · {a.actor === 'user' ? (a.actor_name ?? t('leads.timeline.someone')) : t(`leads.timeline.actors.${a.actor}`)}
                        </p>
                    </li>
                ))}
            </ol>
        </SideSection>
    );
}

function NoteForm({ id }: { id: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddNote(workspace.id);
    const [body, setBody] = useState('');
    const submit = () => {
        if (body.trim() === '') return;
        add.mutate({ id, body }, { onSuccess: () => setBody(''), onError: (err) => toast.error(errorMessage(err, t)) });
    };
    useUnsaved(body.trim() !== '', submit);
    return (
        <form
            className="igr:space-y-2"
            onSubmit={(e) => {
                e.preventDefault();
                submit();
            }}
        >
            <Label htmlFor="lead-note">{t('leads.drawer.note')}</Label>
            <Textarea id="lead-note" rows={3} maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)} placeholder={t('leads.drawer.notePlaceholder')} />
            <Button type="submit" size="sm" variant="outline" loading={add.isPending} disabled={body.trim() === ''}>
                <Send />
                {t('leads.drawer.addNote')}
            </Button>
        </form>
    );
}
