import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { decisionLine, shortName } from './chatActions';
import { dayKey } from './lib';
import { AfterStep, FirstMessage, StartGate, Step } from './StartParts';
import type { ChatActions, ConversationDetail, StartChatTask } from './types';

const PICK = 'pick';
const DATES = ['soon', 'week', 'other'] as const;
const PARTS = ['any', 'morning', 'afternoon', 'evening'] as const;

/**
 * «Agendar una cita» desde el chat (0.79.0, acciones-chat-citas-pago.md §4.2): qué, para cuándo, quién sigue y cómo le va a
 * llegar. Cada servicio dice qué pasa con esta persona; el que no puede agendar se ve, pero no se elige.
 */
export function StartBookingDialog({ c, open, onOpenChange, onSendLink }: { c: ConversationDetail; open: boolean; onOpenChange: (open: boolean) => void; onSendLink: () => void }) {
    const { t } = useTranslation();
    const name = shortName(c.contact?.name) ?? t('chatActions.somePerson');
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-sm:p-4">
                <DialogHeader>
                    <DialogTitle>{t('chatActions.names.booking')}</DialogTitle>
                    <DialogDescription>{t('chatActions.booking.description', { name })}</DialogDescription>
                </DialogHeader>
                <StartGate c={c} kind="booking">
                    {(data) => <BookingForm c={c} data={data} name={name} onClose={() => onOpenChange(false)} onSendLink={onSendLink} />}
                </StartGate>
            </DialogContent>
        </Dialog>
    );
}

function BookingForm({ c, data, name, onClose, onSendLink }: { c: ConversationDetail; data: ChatActions; name: string; onClose: () => void; onSendLink: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canBook = useCan('useLeads') && c.contact !== null;
    const { start } = useChatTaskActions(workspace.id, c.id);
    const free = data.services.filter((s) => s.decision.allowed);
    // «Que elija la persona» solo tiene sentido si hay de dónde elegir; con uno, ya queda puesto.
    const canPick = free.length > 1;
    const [service, setService] = useState(canPick ? PICK : (free[0]?.service.id ?? ''));
    const [date, setDate] = useState<(typeof DATES)[number]>('soon');
    const today = dayKey(new Date().toISOString(), workspace.timezone);
    const [day, setDay] = useState('');
    const [part, setPart] = useState<(typeof PARTS)[number]>('any');
    const [after, setAfter] = useState<StartChatTask['after']>('team');
    const chosen = service === PICK ? null : free.find((s) => s.service.id === service);
    const ready = (service === PICK || chosen !== undefined) && (date !== 'other' || day >= today);

    const submit = () =>
        start.mutate(
            { kind: 'booking', service: chosen?.service.id ?? null, date: date === 'other' ? day : date, part: part === 'any' ? null : part, after: data.ai ? after : 'team' },
            {
                onSuccess: () => {
                    toast.success(t('chatActions.booking.started', { name }));
                    onClose();
                },
            },
        );

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                if (ready && !start.isPending) submit();
            }}
        >
            {free.length === 0 ? <Callout tone="warning">{t('chatActions.booking.none', { name })}</Callout> : null}
            <Step title={t('chatActions.booking.what')}>
                {canPick ? (
                    <ChoiceCard name="booking-service" size="sm" value={PICK} checked={service === PICK} onChange={setService} title={t('chatActions.booking.pick', { name })} description={t('chatActions.booking.pickHelp')} />
                ) : null}
                {data.services.map(({ service: s, decision }) => {
                    const line = decisionLine(decision, workspace.locale);
                    return (
                        <ChoiceCard
                            key={s.id}
                            name="booking-service"
                            size="sm"
                            value={s.id}
                            checked={service === s.id}
                            disabled={!decision.allowed}
                            onChange={setService}
                            title={<span className="igr:break-words">{s.name}</span>}
                            description={[t('chatActions.service.minutes', { count: s.duration_min }), line ? t(line.key, line.values) : ''].filter((x) => x !== '').join(' · ')}
                        />
                    );
                })}
            </Step>
            {free.length > 0 ? (
                <>
                    <Step title={t('chatActions.booking.when')}>
                        <SegmentedControl size="sm" className="igr:flex-wrap" label={t('chatActions.booking.when')} value={date} onChange={setDate} options={DATES.map((d) => ({ value: d, label: t(`chatActions.booking.dates.${d}`) }))} />
                        {date === 'other' ? <Input type="date" aria-label={t('chatActions.booking.day')} min={today} required value={day} onChange={(e) => setDay(e.target.value)} /> : null}
                        <SegmentedControl size="sm" className="igr:flex-wrap" label={t('chatActions.booking.part')} value={part} onChange={setPart} options={PARTS.map((p) => ({ value: p, label: t(`chatActions.booking.parts.${p}`) }))} />
                    </Step>
                    <AfterStep ai={data.ai} value={after} onChange={setAfter} />
                    <FirstMessage text={chosen ? chosen.preview : data.pick_preview} />
                </>
            ) : null}
            {start.isError ? <Callout tone="danger">{errorMessage(start.error, t)}</Callout> : null}
            <DialogFooter>
                {canBook ? (
                    <>
                        <Button type="button" variant="ghost" onClick={onSendLink}>
                            {t('chatActions.booking.sendLink')}
                        </Button>
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/agenda?nueva=${c.contact?.id ?? ''}`}>{t('chatActions.booking.byMe')}</Link>
                        </Button>
                    </>
                ) : null}
                <Button type="submit" disabled={!ready} loading={start.isPending}>
                    {t('chatActions.start.submit')}
                </Button>
            </DialogFooter>
        </form>
    );
}
