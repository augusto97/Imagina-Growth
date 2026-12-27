import { AlertTriangle, Bold, Eye, Italic, Link2, List, type LucideIcon, Plus, UsersRound, X } from 'lucide-react';
import { lazy, type MouseEvent, type RefObject, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useAdministrators } from '@/app/NoAccess';
import { Button } from '@/components/ui/button';
import { TOUCH_AROUND, TOUCH_LINE, TOUCH_TALL } from '@/components/ui/touch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { ComposerFile } from '../ComposerFiles';
import { connectionPath } from '../lib';
import type { ConversationDetail, MailAddress, MailReplyInfo } from '../types';
import { addLink, type Edit, type Mark, toggleList, toggleMark } from './format';
import { addPeople, mailBytes, mailCopies, MAX_COPIES, MAX_MAIL_BYTES, readPeople, setMailCopies, useMailCopies } from './mailDraft';
import { personName } from './mailText';

const MailLinkDialog = lazy(() => import('./MailLinkDialog'));
const MailPreviewDialog = lazy(() => import('./MailPreviewDialog'));

/** Lo que el editor le presta a un correo. */
interface Box {
    text: string;
    /** Lo escrito ahora mismo. */
    latest: RefObject<string>;
    setText: (value: string) => void;
    field: RefObject<HTMLTextAreaElement | null>;
    files: ComposerFile[];
    /** Hay una nota interna abierta, o ahora no se puede escribir. */
    off: boolean;
    quoteId: string | null;
}

/**
 * Lo que el editor del chat tiene de más cuando se responde un correo (0.96.0, docs/diseno/correo-que-entra.md §4): a quién y desde qué
 * dirección sale, a quién va en copia, el formato, la firma y cómo le va a llegar. Todo lo demás es el editor de siempre.
 */
export function useMailComposer(c: ConversationDetail, box: Box) {
    const { t } = useTranslation();
    const info = c.channel === 'email' ? (c.account?.mail ?? null) : null;
    const cc = useMailCopies(c.id);
    const [open, setOpen] = useState(false);
    // Lo que se escribió en «Copia a» y no parece un correo: así no sale.
    const [bad, setBad] = useState<string | null>(null);
    const [link, setLink] = useState<Edit | null>(null);
    const [preview, setPreview] = useState(false);
    const on = c.channel === 'email';
    const shown = on && info !== null && !box.off;
    const heavy = on && mailBytes(box.files) > MAX_MAIL_BYTES;

    const edit = (change: (now: Edit) => Edit) => {
        const el = box.field.current;
        const now = box.latest.current;
        const next = change({ text: now, start: el?.selectionStart ?? now.length, end: el?.selectionEnd ?? now.length });
        box.setText(next.text);
        window.requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(next.start, next.end);
        });
    };
    const mark = (m: Mark) => edit((now) => toggleMark(now, m));
    const askLink = () => {
        const el = box.field.current;
        setLink({ text: box.latest.current, start: el?.selectionStart ?? 0, end: el?.selectionEnd ?? 0 });
    };
    const tools = [
        { key: 'bold', icon: Bold, label: t('inboxEmail.format.bold'), run: () => mark('*') },
        { key: 'italic', icon: Italic, label: t('inboxEmail.format.italic'), run: () => mark('_') },
        { key: 'list', icon: List, label: t('inboxEmail.format.list'), run: () => edit(toggleList) },
        { key: 'link', icon: Link2, label: t('inboxEmail.format.link'), run: askLink },
    ];

    return {
        on,
        /** ¿Puede salir? Sin con qué enviar, con una copia mal escrita o con archivos de más, no. */
        ready: !on || (info?.ready === true && bad === null && !heavy),
        cc,
        /** Las copias de este momento (al salir de la caja de «Copia a» se agrega lo que quedó escrito). */
        copies: () => mailCopies(c.id),
        clear: () => {
            setMailCopies(c.id, []);
            setOpen(false);
        },
        tools: on ? tools : [],
        /** Negrita y cursiva con el teclado. */
        onKey: (e: { key: string; ctrlKey: boolean; metaKey: boolean; altKey: boolean }) => {
            const m = !on || box.off || !(e.ctrlKey || e.metaKey) || e.altKey ? undefined : ({ b: '*', i: '_' } as const)[e.key.toLowerCase()];
            if (m) mark(m);
            return m !== undefined;
        },
        notice: shown ? <MailFrom info={info} /> : null,
        head: shown ? (
            <MailTo chat={c.id} info={info} cc={cc} open={open || cc.length > 0} onOpen={() => setOpen(true)} bad={bad} onBad={setBad} />
        ) : null,
        foot: shown ? (
            <>
                {heavy ? (
                    <p role="alert" className="igr:px-3 igr:pt-1 igr:text-caption igr:font-medium igr:text-destructive">
                        {t('inboxEmail.reply.heavy')}
                    </p>
                ) : null}
                <MailSignature signature={info.signature} chat={c.id} canPreview={box.text.trim() !== ''} onPreview={() => setPreview(true)} />
            </>
        ) : null,
        dialogs: (
            <Suspense fallback={null}>
                {link ? (
                    <MailLinkDialog
                        words={link.text.slice(link.start, link.end)}
                        onClose={() => setLink(null)}
                        onAdd={(words, url) => {
                            const at = link;
                            setLink(null);
                            edit((now) => (now.text === at.text ? addLink(at, words, url) : addLink({ text: now.text, start: now.text.length, end: now.text.length }, words, url)));
                        }}
                    />
                ) : null}
                {preview && info ? <MailPreviewDialog c={c} info={info} text={box.text} cc={cc} files={box.files} quoteId={box.quoteId} onClose={() => setPreview(false)} /> : null}
            </Suspense>
        ),
    };
}

/** Desde qué dirección le llega, si no es la del negocio, o que todavía no hay con qué enviar. Con a dónde ir o a quién pedírselo. */
function MailFrom({ info }: { info: MailReplyInfo }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canFix = useCan('manageWorkspace');
    const who = useAdministrators(workspace.id);
    if (info.ready && info.own) return null;
    return (
        <p role="status" className="igr:mb-2 igr:rounded-lg igr:bg-warning-soft igr:px-3 igr:py-2 igr:text-support igr:text-warning">
            <AlertTriangle className="igr:mr-1.5 igr:inline igr:size-4 igr:align-text-bottom" aria-hidden />
            {!info.ready
                ? t('inboxEmail.from.none')
                : info.public
                  ? t('inboxEmail.from.other', { from: info.from, address: info.public })
                  : t('inboxEmail.from.usual', { from: info.from })}{' '}
            {canFix ? (
                <Link to={connectionPath(workspace.id, 'email')} className="igr:font-medium igr:underline igr:underline-offset-2">
                    {t(info.ready ? 'inboxEmail.from.fix' : 'inboxEmail.from.connect')}
                </Link>
            ) : who === '' ? null : (
                t('inboxEmail.from.ask', { who })
            )}
        </p>
    );
}

const CHIP = cn('igr:inline-flex igr:max-w-full igr:items-center igr:gap-1 igr:rounded-full igr:border igr:px-2 igr:py-0.5 igr:text-caption', TOUCH_TALL);
const TEXT_BUTTON = cn(
    'igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:text-caption igr:font-medium igr:text-primary igr:underline-offset-2 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring/60',
    TOUCH_LINE,
);

/** «Para Luisa», «Copia a» con quienes ya estaban a un clic, y «Responder a todos». */
function MailTo({ chat, info, cc, open, onOpen, bad, onBad }: { chat: string; info: MailReplyInfo; cc: MailAddress[]; open: boolean; onOpen: () => void; bad: string | null; onBad: (bad: string | null) => void }) {
    const { t } = useTranslation();
    const [typed, setTyped] = useState('');
    const id = `inbox-composer-cc-${chat}`;
    const left = info.others.filter((o) => !cc.some((p) => p.email.toLowerCase() === o.email.toLowerCase()));
    const add = (people: MailAddress[]) => setMailCopies(chat, addPeople(mailCopies(chat), people.filter((p) => p.email.toLowerCase() !== info.to?.toLowerCase())));
    const take = (raw: string) => {
        const read = readPeople(raw);
        add(read.people);
        setTyped(read.bad ?? '');
        onBad(read.bad);
    };
    const focus = () => window.requestAnimationFrame(() => document.getElementById(id)?.focus());
    // Un botón que desaparece al usarlo deja sin lugar a quien va con el teclado: sigue en «Copia a». Con el dedo no, que abriría el teclado.
    const keep = (e: MouseEvent) => {
        if (e.detail === 0) focus();
    };
    return (
        <div className="igr:space-y-1.5 igr:border-b igr:px-3 igr:py-1.5 igr:text-caption">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                <p className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-muted-foreground" title={info.to ?? undefined}>
                    {t('inboxEmail.people.to')} <span className="igr:text-foreground">{info.to ?? t('inboxEmail.reply.noAddress')}</span>
                </p>
                {left.length > 0 ? (
                    <button
                        type="button"
                        className={TEXT_BUTTON}
                        onClick={(e) => {
                            add(info.others);
                            onOpen();
                            keep(e);
                        }}
                    >
                        <UsersRound className="igr:size-3.5" aria-hidden />
                        {t('inboxEmail.reply.all', { count: info.others.length })}
                    </button>
                ) : null}
                {open ? null : (
                    <button
                        type="button"
                        className={TEXT_BUTTON}
                        onClick={() => {
                            onOpen();
                            focus();
                        }}
                    >
                        <Plus className="igr:size-3.5" aria-hidden />
                        {t('inboxEmail.people.cc')}
                    </button>
                )}
            </div>
            {open ? (
                <div>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        <label htmlFor={id} className="igr:shrink-0 igr:text-muted-foreground">
                            {t('inboxEmail.people.cc')}
                        </label>
                        {cc.map((p) => (
                            <span key={p.email} className={cn(CHIP, 'igr:bg-muted')} title={p.email}>
                                <span className="igr:truncate">{personName(p)}</span>
                                <button
                                    type="button"
                                    onClick={(e) => {
                                        setMailCopies(chat, mailCopies(chat).filter((x) => x.email !== p.email));
                                        keep(e);
                                    }}
                                    aria-label={t('inboxEmail.reply.removeCopy', { name: personName(p) })}
                                    className={cn(TOUCH_AROUND, 'igr:shrink-0 igr:rounded-full igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring/60')}
                                >
                                    <X className="igr:size-3.5" aria-hidden />
                                </button>
                            </span>
                        ))}
                        {cc.length < MAX_COPIES ? (
                            <input
                                id={id}
                                type="text"
                                inputMode="email"
                                autoComplete="off"
                                autoCapitalize="none"
                                spellCheck={false}
                                maxLength={2000}
                                value={typed}
                                placeholder={t('inboxEmail.reply.copyPlaceholder')}
                                aria-invalid={bad !== null || undefined}
                                aria-describedby={bad !== null ? `${id}-bad` : undefined}
                                onChange={(e) => {
                                    const value = e.target.value;
                                    onBad(null);
                                    if (/[,;\n]\s*$/u.test(value)) take(value);
                                    else setTyped(value);
                                }}
                                onPaste={(e) => {
                                    const pasted = e.clipboardData.getData('text');
                                    if (!/[,;\n<]/u.test(pasted)) return;
                                    e.preventDefault();
                                    take(`${typed}${pasted}`);
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        take(typed);
                                    } else if (e.key === 'Backspace' && typed === '' && cc.length > 0) setMailCopies(chat, cc.slice(0, -1));
                                }}
                                onBlur={() => take(typed)}
                                className="igr:h-7 igr:min-w-40 igr:flex-1 igr:bg-transparent igr:text-support igr:outline-none igr:max-sm:text-base igr:pointer-coarse:h-10"
                            />
                        ) : (
                            <span className="igr:text-muted-foreground">{t('inboxEmail.reply.copyMax', { max: MAX_COPIES })}</span>
                        )}
                    </div>
                    {bad !== null ? (
                        <p id={`${id}-bad`} role="alert" className="igr:mt-1 igr:font-medium igr:text-destructive">
                            {t('inboxEmail.reply.badCopy', { typed: bad.length > 60 ? `${bad.slice(0, 60)}…` : bad })}
                        </p>
                    ) : null}
                    {left.length > 0 && cc.length < MAX_COPIES ? (
                        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5" role="group" aria-label={t('inboxEmail.reply.were')}>
                            <span className="igr:text-muted-foreground">{t('inboxEmail.reply.were')}</span>
                            {left.map((p) => (
                                <button
                                    key={p.email}
                                    type="button"
                                    title={p.email}
                                    onClick={(e) => {
                                        add([p]);
                                        keep(e);
                                    }}
                                    className={cn(CHIP, 'igr:border-dashed igr:outline-none igr:hover:bg-muted igr:focus-visible:ring-2 igr:focus-visible:ring-ring/60')}
                                >
                                    <Plus className="igr:size-3 igr:shrink-0" aria-hidden />
                                    <span className="igr:truncate">{personName(p)}</span>
                                </button>
                            ))}
                        </div>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

/** Con qué firma sale, y «Ver cómo llega». */
function MailSignature({ signature, chat, canPreview, onPreview }: { signature: string | null; chat: string; canPreview: boolean; onPreview: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const back = encodeURIComponent(`/w/${workspace.id}/bandeja/${chat}`);
    return (
        <div className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:pt-0.5 igr:pb-1.5 igr:text-caption igr:text-muted-foreground">
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:gap-1.5">
                <span className="igr:min-w-0 igr:truncate" title={signature ?? undefined}>
                    {signature === null ? t('inboxEmail.signature.none') : t('inboxEmail.signature.with', { signature: signature.split('\n').join(' · ') })}
                </span>
                <Link to={`/cuenta?next=${back}#firma`} className={cn('igr:shrink-0 igr:font-medium igr:text-foreground igr:underline igr:underline-offset-2', TOUCH_LINE)}>
                    {t(signature === null ? 'inboxEmail.signature.add' : 'inboxEmail.signature.change')}
                </Link>
            </div>
            <button type="button" disabled={!canPreview} onClick={onPreview} className={cn(TEXT_BUTTON, 'igr:disabled:opacity-50 igr:disabled:no-underline')}>
                <Eye className="igr:size-3.5" aria-hidden />
                {t('inboxEmail.preview.open')}
            </button>
        </div>
    );
}

/** Los botones de formato de la barra del editor; en el celular van en «Más». */
export function MailTools({ tools, disabled, className }: { tools: { key: string; icon: LucideIcon; label: string; run: () => void }[]; disabled: boolean; className: string }) {
    return tools.map(({ key, icon: Icon, label, run }) => (
        <Button key={key} size="sm" variant="ghost" className={className} disabled={disabled} onMouseDown={(e) => e.preventDefault()} onClick={run} title={label}>
            <Icon aria-hidden />
            <span className="igr:sr-only">{label}</span>
        </Button>
    ));
}
