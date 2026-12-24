import { CircleAlert, FileText, Globe, Lock, type LucideIcon, Mail, MessageCircle, Send, X } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { Checkbox, Textarea } from '@/components/ui/input';
import { TOUCH_LINE, TOUCH_TALL } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { changedCase, useCaseStep, type CaseStepInput } from './api';
import { AttachButton, PickedList, usePickedFiles } from './CaseFiles';
import { caseDraft, clearCaseDraft, draftFiles, isOpen, keepCaseDraft, newsFrom, reaches, routeKey, toCustomer, type RouteKey } from './cases';
import { eventText, eventWho } from './history';
import type { CaseDetail, CaseEvent } from './types';
import { useCaseClock } from './words';

/*
 * Escribir en un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4). Al equipo y al cliente se les escribe por dos puertas distintas, cada una con
 * su color, su borrador y su botón, que dice a quién va: no hay un interruptor que se pueda quedar mal puesto. Antes de mandar se dice por dónde
 * le llega al cliente y, si no hay cómo, qué falta.
 */

/**
 * Un paso que se da desde una ventana o una caja: qué falló y qué pasó mientras se escribía. Si alguien más hizo algo primero, el hub no lo da
 * (`stopped`): se lee lo nuevo y se vuelve a tocar el botón, sin perder lo escrito.
 */
export function useCaseAction(c: CaseDetail) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const step = useCaseStep(workspace.id, c.id);
    // Lo último que había cuando se empezó.
    const [since] = useState(c.version);
    const stopped = changedCase(step.error) !== null;
    return {
        run: (input: CaseStepInput, done: (now: CaseDetail | null) => void) => step.mutate(input, { onSuccess: ({ data }) => done(data) }),
        busy: step.isPending,
        stopped,
        problem: step.error !== null && !stopped ? errorMessage(step.error, t) : undefined,
        news: newsFrom(c, since),
    };
}

/** Lo que hizo otra persona, el agente o el cliente mientras se escribía. */
export function WhileWriting({ c, news, stopped, className }: { c: CaseDetail; news: CaseEvent[]; stopped: boolean; className?: string }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    if (news.length === 0) return stopped ? <Callout tone="warning" title={t('cases.write.changed')} className={className} /> : null;
    return (
        <Callout tone="warning" title={t(stopped ? 'cases.write.stopped' : 'cases.write.meanwhile')} className={className}>
            <ul className="igr:space-y-1.5">
                {news.slice(-3).map((e) => (
                    <li key={e.id}>
                        <span className="igr:font-medium igr:text-foreground">{eventWho(e, c, t)}</span> · {eventText(e, c.via, clock)}
                        {e.body !== null ? <span className="igr:line-clamp-2 igr:break-words igr:text-foreground">«{e.body}»</span> : null}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

const ROUTE_ICONS: Partial<Record<RouteKey, LucideIcon>> = { chat: MessageCircle, away: Globe, whatsapp: MessageCircle, template: MessageCircle, email: Mail };

/**
 * Por dónde le llega al cliente lo que se le escriba, dicho antes de mandarlo. Si no hay cómo: por qué, dónde se arregla y el enlace para dárselo.
 * `stays`: qué pasa entonces con lo escrito, si no queda en la página de su caso (al abrir uno es para el equipo).
 */
export function RouteNote({ c, stays, className }: { c: Pick<CaseDetail, 'route' | 'link' | 'contact' | 'email'>; stays?: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canConnect = useCan('manageWorkspace');
    const canManage = useCan('manageInbox');
    const key = routeKey(c.route);
    const base = `/w/${workspace.id}`;
    if (reaches(c.route)) {
        const Icon = ROUTE_ICONS[key] ?? MessageCircle;
        const channel = t(`cases.route.channels.${c.route?.channel ?? 'whatsapp'}`, { defaultValue: 'WhatsApp' });
        const email = c.route?.to ?? c.email ?? '';
        return (
            <p className={cn('igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground', className)}>
                <Icon className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:min-w-0 igr:break-words">{key === 'email' && email !== '' ? t('cases.route.emailTo', { email }) : t(`cases.route.${key}`, { channel })}</span>
            </p>
        );
    }
    const fix: { to: string; label: string } | null =
        key === 'template_missing' && canManage
            ? { to: `${base}/casos/formulario`, label: t('cases.route.fix.template') }
            : key === 'email_account' && canConnect
              ? { to: `${base}/conexiones?tarjeta=email`, label: t('cases.route.fix.email') }
              : key === 'address' && c.contact?.can_open
                ? { to: `${base}/contactos/${c.contact.id}`, label: t('cases.route.fix.address') }
                : null;
    return (
        <div className={cn('igr:flex igr:items-start igr:gap-1.5 igr:text-caption', className)}>
            <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <p className="igr:min-w-0 igr:text-warning">
                {t(`cases.route.${key}`)} {key === 'erased' ? null : <span className="igr:text-muted-foreground">{stays ?? t('cases.route.stays')}</span>}
                {fix !== null ? (
                    <>
                        {' '}
                        <Link to={fix.to} className={cn(TOUCH_LINE, 'igr:font-medium igr:underline igr:underline-offset-2')}>
                            {fix.label}
                        </Link>
                    </>
                ) : null}
                {c.link !== null ? (
                    <CopyButton value={c.link} variant="link" size="sm" className="igr:ml-1.5 igr:h-auto igr:p-0 igr:align-bottom igr:text-caption">
                        {t('cases.route.copy')}
                    </CopyButton>
                ) : null}
            </p>
        </div>
    );
}

export type WriteDoor = 'note' | 'tell';

/** La caja de escribir, ya abierta por una de las dos puertas. */
export function CaseWrite({ c, door, onClose, onSent }: { c: CaseDetail; door: WriteDoor; onClose: () => void; onSent: () => void }) {
    const { t } = useTranslation();
    const id = useId();
    const box = useRef<HTMLTextAreaElement>(null);
    const [text, setText] = useState(() => caseDraft(c.id, door));
    const [wait, setWait] = useState(false);
    const picked = usePickedFiles(c.limits, draftFiles(c.id, door));
    const action = useCaseAction(c);
    const sent = useRef(false);
    const note = door === 'note';
    const who = toCustomer(c, t);
    const files = picked.files;
    const lands = reaches(c.route);
    const empty = text.trim() === '' && files.length === 0;

    // Cada letra queda guardada: cerrar por accidente, recargar o que el celular suelte la app no pierde nada.
    useEffect(() => {
        if (!sent.current) keepCaseDraft(c.id, door, text, files);
    }, [c.id, door, text, files]);
    useEffect(() => {
        const field = box.current;
        field?.focus();
        field?.setSelectionRange(field.value.length, field.value.length);
    }, []);

    const send = () => {
        if (empty || picked.busy || action.busy) return;
        action.run(note ? { do: 'note', body: text.trim(), files } : { do: 'tell', body: text.trim(), files, wait: wait && isOpen(c.status) }, () => {
            sent.current = true;
            clearCaseDraft(c.id, door);
            toast.success(note ? t('cases.write.note.saved') : lands ? t('cases.write.tell.sent', { who }) : t('cases.write.tell.left'));
            onSent();
        });
    };
    const onKeyDown = (e: KeyboardEvent) => {
        if (e.key === 'Enter' && (e.metaKey || e.ctrlKey) && !e.nativeEvent.isComposing) {
            e.preventDefault();
            send();
        }
    };

    return (
        <div data-case-write className={cn('igr:space-y-2.5 igr:border-t igr:px-5 igr:pt-3 igr:pb-3.5', note ? 'igr:border-warning-line igr:bg-warning-soft' : 'igr:bg-card')} {...picked.drop}>
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <label htmlFor={id} className={cn('igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-semibold', note && 'igr:text-warning')}>
                        {note ? <Lock className="igr:size-3.5" aria-hidden /> : <Send className="igr:size-3.5 igr:text-primary" aria-hidden />}
                        {note ? t('cases.write.note.open') : t('cases.write.tell.open', { who })}
                    </label>
                    {note ? <p className="igr:mt-0.5 igr:text-caption igr:text-warning">{t('cases.write.note.only')}</p> : <RouteNote c={c} className="igr:mt-0.5" />}
                </div>
                <Button type="button" variant="ghost" size="icon" className="igr:-mt-1 igr:-mr-2 igr:size-7 igr:shrink-0" aria-label={t('cases.write.close')} title={t('cases.write.close')} onClick={onClose}>
                    <X aria-hidden />
                </Button>
            </div>
            <WhileWriting c={c} news={note ? [] : action.news} stopped={action.stopped} />
            <Textarea
                ref={box}
                id={id}
                rows={3}
                maxLength={10_000}
                value={text}
                aria-describedby={action.problem !== undefined ? `${id}-problem` : undefined}
                aria-invalid={action.problem !== undefined || undefined}
                placeholder={t(note ? 'cases.write.note.placeholder' : 'cases.write.tell.placeholder')}
                className={cn('igr:max-h-48 igr:resize-none igr:[field-sizing:content]', note && 'igr:border-warning-line igr:focus-visible:border-warning-icon igr:focus-visible:ring-warning-icon/15')}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={onKeyDown}
            />
            <PickedList picked={picked} />
            {action.problem !== undefined ? (
                <p id={`${id}-problem`} role="alert" className="igr:text-support igr:text-destructive">
                    {action.problem}
                </p>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-2">
                <AttachButton picked={picked} disabled={picked.full} className="igr:-ml-2" />
                {!note && isOpen(c.status) ? (
                    <label className={cn(TOUCH_TALL, 'igr:flex igr:min-w-0 igr:items-center igr:gap-2 igr:text-support')}>
                        <Checkbox checked={wait} onChange={(e) => setWait(e.target.checked)} />
                        {t('cases.write.tell.wait')}
                    </label>
                ) : null}
                <Button
                    type="button"
                    variant={note ? 'outline' : 'default'}
                    className="igr:ml-auto"
                    loading={action.busy}
                    disabled={empty || picked.busy}
                    title={t('cases.write.shortcut')}
                    onClick={send}
                >
                    {note ? <Lock aria-hidden /> : <Send aria-hidden />}
                    {note ? t('cases.write.note.save') : action.stopped ? t('cases.write.tell.anyway') : lands ? t('cases.write.tell.send', { who }) : t('cases.write.tell.leave')}
                </Button>
            </div>
        </div>
    );
}

/** Las dos puertas, cerradas: dicen a quién va y si quedó algo a medias. `children` es la acción principal del caso. */
export function CaseDoors({ c, onOpen, children }: { c: CaseDetail; onOpen: (door: WriteDoor) => void; children?: ReactNode }) {
    const { t } = useTranslation();
    const left = (door: WriteDoor) => caseDraft(c.id, door) !== '' || draftFiles(c.id, door).length > 0;
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:bg-card igr:px-5 igr:py-3">
            {c.status !== 'cancelled' ? (
                <Button type="button" id="case-door-tell" variant="outline" className="igr:min-w-fit igr:flex-1 igr:sm:flex-none" onClick={() => onOpen('tell')}>
                    <Send className="igr:text-primary" aria-hidden />
                    {t('cases.write.tell.open', { who: toCustomer(c, t) })}
                    {left('tell') ? <Draft /> : null}
                </Button>
            ) : null}
            <Button
                type="button"
                id="case-door-note"
                variant="outline"
                className="igr:min-w-fit igr:flex-1 igr:border-warning-line igr:bg-warning-soft igr:text-warning igr:hover:border-warning-icon igr:hover:bg-warning-soft igr:hover:text-warning igr:sm:flex-none"
                onClick={() => onOpen('note')}
            >
                <Lock aria-hidden />
                {t('cases.write.note.open')}
                {left('note') ? <Draft /> : null}
            </Button>
            {children}
        </div>
    );
}

function Draft() {
    const { t } = useTranslation();
    return (
        <span className="igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-normal igr:text-muted-foreground">
            <FileText className="igr:size-3" aria-hidden />
            {t('cases.write.draft')}
        </span>
    );
}
