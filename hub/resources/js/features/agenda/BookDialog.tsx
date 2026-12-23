import type { TFunction } from 'i18next';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { wsPath } from '@/api/queries';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { toast, useToasts } from '@/stores/toast';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { PackageChoice, pastPackage } from '@/features/packages/PackageChoice';
import { ShareLink } from '@/features/payments/ShareLink';
import { useAgendaMutations, useSlots } from './api';
import { localDate, localTime, money, untilLabel } from './model';
import { decisionText, holdLabel, serviceDeposit } from './rules';
import { useServicesFor } from './rulesApi';
import { SlotPicker } from './SlotPicker';
import type { Appointment, BookingDecision, BookingHold, BookingOverview, Service, ServiceForContact } from './types';

/** ¿El espacio libre empieza en la hora que se tocó o en la hora siguiente? */
export function slotInHour(slot: string, at: string): boolean {
    const diff = Date.parse(slot) - Date.parse(at);
    return diff >= 0 && diff < 3_600_000;
}

/**
 * Nueva cita desde el panel: para quién (o una persona nueva ahí mismo), el servicio, quién atiende, el día y la hora
 * libres y una nota interna. Al tocar un espacio del calendario llega con esa hora elegida si está libre.
 *
 * Con las reglas del servicio (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4.7): si se paga antes, aparta la hora y le
 * manda el enlace; agendar sin cobrar o a quien no cumple la regla es del dueño y los administradores.
 *
 * A quien tiene un paquete para ese servicio (0.83.0) se le descuenta una sesión, o se le cobra aparte.
 */
export function BookDialog({
    data,
    tz,
    today,
    initialContactId,
    initialServiceId = null,
    initialStart = null,
    inView,
    onShow,
    onClose,
}: {
    data: BookingOverview;
    tz: string;
    today: string;
    initialContactId: string | null;
    /** El servicio con que se abre: el de un paquete, desde su detalle. */
    initialServiceId?: string | null;
    initialStart?: string | null;
    /** ¿Ese momento está en lo que muestra el calendario? Si no, el aviso dice cuándo quedó y ofrece «Ver» (0.84.0). */
    inView?: (startsAt: string) => boolean;
    onShow?: (made: { id: string; starts_at: string }) => void;
    onClose: () => void;
}) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const { book } = useAgendaMutations(workspace.id);
    const active = data.services.filter((s) => s.active);
    const asked = active.find((s) => s.id === initialServiceId)?.id;
    const [service, setService] = useState(asked ?? active[0]?.id ?? '');
    const [chosen, setChosen] = useState(asked !== undefined);
    const [staff, setStaff] = useState('');
    const [start, setStart] = useState('');
    const [chosenStaff, setChosenStaff] = useState<string | null>(null);
    const [other, setOther] = useState(false);
    const [contact, setContact] = useState<ContactHit | null>(null);
    const [notLoaded, setNotLoaded] = useState(false);
    const canAddPerson = workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads');
    const [notes, setNotes] = useState('');
    const canManage = useCan('manageServices');
    const [waive, setWaive] = useState(false);
    const [reason, setReason] = useState('');
    const [apart, setApart] = useState(false);
    // La hora quedó apartada, pero el enlace no salió: se muestra para copiarlo.
    const [held, setHeld] = useState<BookingHold | null>(null);
    const rules = useServicesFor(workspace.id, contact?.id ?? null);
    // Se abrió para una persona con un paquete: empieza en un servicio que cubre, si todavía no se ha elegido nada.
    const covered = initialContactId === null || chosen || start !== '' || other ? undefined : rules.data?.data.find((r) => r.decision.allowed && r.decision.payment === 'package' && active.some((s) => s.id === r.service.id))?.service.id;
    if (covered !== undefined) {
        setChosen(true);
        setService(covered);
    }
    const picked = active.find((s) => s.id === service) ?? null;
    const rule = contact === null ? null : (rules.data?.data.find((r) => r.service.id === service) ?? null);
    const blocked = rule !== null && !rule.decision.allowed ? rule : null;
    const skip = blocked !== null && canManage && (blocked.decision.reason === 'restricted' || blocked.decision.reason === 'max_reached');
    // Con un paquete: usa una sesión y no paga nada, o se cobra aparte con lo que valga ese servicio sin él.
    const packaged = rule?.decision.payment === 'package' ? rule.decision : null;
    const payment = packaged === null ? rule?.decision.payment : apart ? (packaged.without_package?.payment ?? 'none') : 'package';
    const paid = picked?.payment_mode === 'before' && payment !== 'free' && payment !== 'package' && (blocked === null || skip);
    const firstDate = initialStart === null ? today : localDate(initialStart, tz);
    const preferredSlots = useSlots(workspace.id, service, firstDate, staff, initialStart !== null);
    const preferred = initialStart === null ? null : (preferredSlots.data?.data.find((s) => slotInHour(s.start, initialStart)) ?? null);
    const chosenStart = start !== '' || other ? start : (preferred?.start ?? '');
    const chosenStaffId = start !== '' ? chosenStaff : (preferred?.staff_id ?? null);
    const tooLate = packaged !== null && !apart && pastPackage(packaged, chosenStart);
    const busyHour = initialStart !== null && !other && start === '' && preferredSlots.isSuccess && preferred === null;
    const assignable = data.staff.filter((s) => s.active && (data.services.find((x) => x.id === service)?.staff_ids.length === 0 || data.services.find((x) => x.id === service)?.staff_ids.includes(s.id)));

    // Desde el perfil o la ficha del lead («Agendar cita»): la persona ya viene elegida.
    useEffect(() => {
        if (initialContactId === null) return;
        let alive = true;
        api.get<{ id: string; name: string; email: string | null; phone: string | null }>(`${wsPath(workspace.id)}/contacts/${encodeURIComponent(initialContactId)}`)
            .then((c) => {
                if (alive) setContact({ id: c.id, name: c.name, email: c.email, phone: c.phone });
            })
            // Antes no decía nada (0.78.0) y quedaba el buscador vacío, como si nadie se hubiera elegido.
            .catch(() => {
                if (alive) setNotLoaded(true);
            });
        return () => {
            alive = false;
        };
    }, [initialContactId, workspace.id]);

    const pickContact = (next: ContactHit | null) => {
        setContact(next);
        setApart(false);
    };

    const submit = () => {
        if (contact === null) return;
        book.mutate(
            {
                contact_id: contact.id,
                service_id: service,
                start: chosenStart,
                staff_id: other ? staff || null : chosenStaffId,
                notes: notes.trim() === '' ? undefined : notes.trim(),
                ...(other ? { other_time: true } : {}),
                ...(skip || tooLate ? { skip_rule: true } : {}),
                ...(packaged !== null && apart ? { use_package: false } : {}),
                ...(paid && waive ? { waive: true, waive_reason: reason.trim() } : {}),
            },
            {
                onSuccess: (made) => {
                    if ('hold' in made && made.hold !== undefined && 'sent_via' in made && made.sent_via === null) {
                        setHeld(made.hold);
                        return;
                    }
                    const via = 'sent_via' in made ? made.sent_via : null;
                    const title = t(via === 'chat' ? 'agenda.pay.book.sentChat' : via === 'email' ? 'agenda.pay.book.sentEmail' : packaged !== null && !apart ? 'packages.book.done' : 'agenda.book.done');
                    const at = 'hold' in made && made.hold !== undefined ? made.hold : (made as Appointment);
                    if (onShow === undefined || inView?.(at.starts_at) !== false) toast.success(title);
                    else {
                        const day = new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${localDate(at.starts_at, tz)}T12:00:00Z`));
                        useToasts.getState().push({
                            title,
                            description: t('agenda.book.doneAt', { day, time: localTime(at.starts_at, tz, i18n.language) }),
                            tone: 'success',
                            action: { label: t('agenda.book.see'), onClick: () => onShow({ id: at.id, starts_at: at.starts_at }) },
                        });
                    }
                    onClose();
                },
                // Lo que falló se dice en el diálogo (0.84.0): un aviso se iba antes de poder corregirlo.
                onError: () => void rules.refetch(), // pudo cambiar la etiqueta, el máximo o el precio
            },
        );
    };

    if (held !== null) return <LinkNotSent hold={held} tz={tz} onClose={onClose} />;

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent dirty={(contact !== null && contact.id !== initialContactId) || start !== '' || undefined} className="igr:top-[5dvh] igr:max-h-[90dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('agenda.book.title')}</DialogTitle>
                    <DialogDescription>{t('agenda.book.description')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3.5">
                    <div>
                        <Label htmlFor="book-contact">{t('agenda.book.contact')}</Label>
                        <ContactPicker id="book-contact" value={contact} onChange={pickContact} canAdd={canAddPerson} />
                        {notLoaded && contact === null ? (
                            <p role="alert" className="igr:mt-1.5 igr:text-support igr:text-warning">
                                {t('agenda.book.contactNotLoaded')}
                            </p>
                        ) : null}
                    </div>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div>
                            <Label htmlFor="book-service">{t('agenda.book.service')}</Label>
                            <Select
                                id="book-service"
                                className="igr:mt-1"
                                value={service}
                                onChange={(e) => {
                                    setService(e.target.value);
                                    setChosen(true);
                                    setApart(false);
                                    setStart('');
                                    setOther(false);
                                }}
                            >
                                {active.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {assignable.length > 1 ? (
                            <div>
                                <Label htmlFor="book-staff">{t('agenda.book.staff')}</Label>
                                <Select
                                    id="book-staff"
                                    className="igr:mt-1"
                                    value={staff}
                                    onChange={(e) => {
                                        setStaff(e.target.value);
                                        setStart('');
                                        setOther(false);
                                    }}
                                >
                                    <option value="">{t('agenda.book.anyStaff')}</option>
                                    {assignable.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : null}
                    </div>
                    {blocked !== null && picked !== null ? (
                        <Callout tone="warning">
                            <p>{blockedText(blocked, picked, contact?.name ?? '', workspace, t)}</p>
                            {!canManage && (blocked.decision.reason === 'restricted' || blocked.decision.reason === 'max_reached') ? <p className="igr:mt-1">{t('agenda.pay.book.onlyAdmins')}</p> : null}
                        </Callout>
                    ) : null}
                    {picked?.payment_mode === 'before' && rule?.decision.allowed && rule.decision.payment === 'free' ? (
                        <p className="igr:text-support igr:text-success">{t('agenda.pay.book.free', { because: rule.decision.because ?? '' })}</p>
                    ) : null}
                    {packaged !== null && (blocked === null || skip) ? <PackageChoice decision={packaged} apart={apart} onApart={setApart} tooLate={tooLate} canManage={canManage} /> : null}
                    {paid ? <PaidChoice service={picked} decision={packaged === null ? (rule?.decision ?? null) : null} canWaive={canManage} waive={waive} onWaive={setWaive} reason={reason} onReason={setReason} /> : null}
                    <div>
                        <p className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.book.when')}</p>
                        {busyHour ? <p className="igr:mb-2 igr:text-support igr:text-warning">{t('agenda.book.hourBusy', { time: localTime(initialStart, tz, i18n.language) })}</p> : null}
                        <SlotPicker
                            key={`${service}:${staff}`}
                            ws={workspace.id}
                            serviceId={service}
                            staffId={staff}
                            tz={tz}
                            today={today}
                            initialDate={firstDate}
                            value={chosenStart}
                            onChange={(s, st, o) => {
                                setStart(s);
                                setChosenStaff(st);
                                setOther(o);
                            }}
                        />
                    </div>
                    <div>
                        <Label htmlFor="book-notes">{t('agenda.book.notes')}</Label>
                        <Textarea id="book-notes" className="igr:mt-1" rows={2} value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} />
                    </div>
                    <FieldError message={book.isError ? errorMessage(book.error, t) : undefined} />
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        loading={book.isPending}
                        disabled={contact === null || chosenStart === '' || (blocked !== null && !skip) || (tooLate && !canManage) || (paid && waive && reason.trim() === '')}
                    >
                        {t(skip || tooLate ? 'agenda.pay.book.submitAnyway' : paid && !waive ? 'agenda.pay.book.submitHold' : 'agenda.book.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Por qué esa persona no puede agendar ese servicio, con la etiqueta que le falta si es una sola regla. */
function blockedText(row: ServiceForContact, service: Service, fullName: string, ws: { timezone: string; locale: string }, t: TFunction): string {
    if (row.decision.reason !== 'restricted') return decisionText(row, ws, t);
    const name = fullName.trim().split(/\s+/)[0] || t('agenda.pay.book.someone');
    const tags = service.access_rule?.tags ?? [];
    if (tags.length > 0 && (service.access_rule?.segments ?? []).length === 0) return t('agenda.pay.book.noTag', { name, tags: tags.map((x) => `«${x}»`).join(', ') });
    return t('agenda.pay.book.notAllowed', { name, service: service.name });
}

/** Un servicio que se paga antes: qué va a pasar y, para dueño y administradores, agendar sin cobrar con su motivo. */
function PaidChoice({
    service,
    decision,
    canWaive,
    waive,
    onWaive,
    reason,
    onReason,
}: {
    service: Service;
    /** Lo que le toca pagar a esa persona, si ya se eligió. */
    decision: BookingDecision | null;
    canWaive: boolean;
    waive: boolean;
    onWaive: (next: boolean) => void;
    reason: string;
    onReason: (next: string) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const show = (value: string | null) => money(value, workspace.currency, workspace.locale);
    const time = holdLabel(service.hold_minutes ?? 30, t);
    // Con un anticipo (0.82.0): cuánto paga ahora, de cuánto, y lo que queda.
    const part = decision?.payment === 'before' ? (Number(decision.balance ?? 0) > 0 ? { amount: decision.amount, balance: decision.balance ?? null } : null) : serviceDeposit(service);
    const title = part !== null ? t('agenda.pay.book.titlePart', { amount: show(part.amount), total: show(decision?.total ?? service.price) }) : t('agenda.pay.book.title', { amount: show(service.price) });
    const rest = part !== null ? t('agenda.pay.book.rest', { balance: show(part.balance) }) : null;
    if (!canWaive) {
        return (
            <Callout tone="info" title={title}>
                {t('agenda.pay.book.info', { time })}
                {rest !== null ? ` ${rest}` : ''}
            </Callout>
        );
    }
    return (
        <fieldset className="igr:space-y-2">
            <legend className="igr:mb-2 igr:text-support igr:font-medium">
                {title}
                {rest !== null ? <span className="igr:block igr:text-support igr:font-normal igr:text-muted-foreground">{rest}</span> : null}
            </legend>
            <ChoiceCard name="book-pay" size="sm" value="hold" checked={!waive} onChange={() => onWaive(false)} title={t('agenda.pay.book.hold')} description={t('agenda.pay.book.holdHelp', { time })} />
            <ChoiceCard name="book-pay" size="sm" value="waive" checked={waive} onChange={() => onWaive(true)} title={t('agenda.pay.book.waive')} description={t('agenda.pay.book.waiveHelp')} />
            {waive ? (
                <div>
                    <Label htmlFor="book-waive-reason">{t('agenda.pay.book.reason')}</Label>
                    <Input id="book-waive-reason" className="igr:mt-1" maxLength={200} required value={reason} placeholder={t('agenda.pay.book.reasonPlaceholder')} onChange={(e) => onReason(e.target.value)} />
                </div>
            ) : null}
        </fieldset>
    );
}

/** La hora quedó apartada y el enlace no salió ni por el chat ni por correo: se copia y se manda a mano. */
function LinkNotSent({ hold, tz, onClose }: { hold: BookingHold; tz: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const until = untilLabel(hold.pay_until, tz, workspace.locale);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agenda.pay.book.held')}</DialogTitle>
                    <DialogDescription>{t(until.today ? 'agenda.pay.book.heldHelp' : 'agenda.pay.book.heldHelpDay', { time: until.time })}</DialogDescription>
                </DialogHeader>
                <CopyField label={t('agenda.pay.link')} value={hold.payment_url ?? ''} />
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('agenda.pay.book.close')}
                    </Button>
                    {hold.payment_url !== null ? <ShareLink link={{ concept: hold.service?.name ?? '', amount: hold.price, currency: hold.currency }} url={hold.payment_url} /> : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
