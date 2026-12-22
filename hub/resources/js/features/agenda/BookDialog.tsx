import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { wsPath } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { toast } from '@/stores/toast';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { useAgendaMutations, useSlots } from './api';
import { localDate, localTime } from './model';
import { SlotPicker } from './SlotPicker';
import type { BookingOverview } from './types';

/** ¿El espacio libre empieza en la hora que se tocó o en la hora siguiente? */
export function slotInHour(slot: string, at: string): boolean {
    const diff = Date.parse(slot) - Date.parse(at);
    return diff >= 0 && diff < 3_600_000;
}

/**
 * Nueva cita desde el panel: para quién (o una persona nueva ahí mismo), el servicio, quién atiende, el día y la hora
 * libres y una nota interna. Al tocar un espacio del calendario llega con esa hora elegida si está libre.
 */
export function BookDialog({
    data,
    tz,
    today,
    initialContactId,
    initialStart = null,
    onClose,
}: {
    data: BookingOverview;
    tz: string;
    today: string;
    initialContactId: string | null;
    initialStart?: string | null;
    onClose: () => void;
}) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const { book } = useAgendaMutations(workspace.id);
    const active = data.services.filter((s) => s.active);
    const [service, setService] = useState(active[0]?.id ?? '');
    const [staff, setStaff] = useState('');
    const [start, setStart] = useState('');
    const [chosenStaff, setChosenStaff] = useState<string | null>(null);
    const [other, setOther] = useState(false);
    const [contact, setContact] = useState<ContactHit | null>(null);
    const [notLoaded, setNotLoaded] = useState(false);
    const canAddPerson = workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads');
    const [notes, setNotes] = useState('');
    const firstDate = initialStart === null ? today : localDate(initialStart, tz);
    const preferredSlots = useSlots(workspace.id, service, firstDate, staff, initialStart !== null);
    const preferred = initialStart === null ? null : (preferredSlots.data?.data.find((s) => slotInHour(s.start, initialStart)) ?? null);
    const chosenStart = start !== '' || other ? start : (preferred?.start ?? '');
    const chosenStaffId = start !== '' ? chosenStaff : (preferred?.staff_id ?? null);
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
            },
            {
                onSuccess: () => {
                    toast.success(t('agenda.book.done'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:top-[5dvh] igr:max-h-[90dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('agenda.book.title')}</DialogTitle>
                    <DialogDescription>{t('agenda.book.description')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3.5">
                    <div>
                        <Label htmlFor="book-contact">{t('agenda.book.contact')}</Label>
                        <ContactPicker id="book-contact" value={contact} onChange={setContact} canAdd={canAddPerson} />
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
                    <div>
                        <p className="igr:mb-1.5 igr:text-[13px] igr:font-medium">{t('agenda.book.when')}</p>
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
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={book.isPending} disabled={contact === null || chosenStart === ''}>
                        {t('agenda.book.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
