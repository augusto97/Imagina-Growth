import { AlertTriangle, ChevronDown, FileWarning, ImageIcon, MailOpen, Users } from 'lucide-react';
import { lazy, type ReactNode, Suspense, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { cn } from '@/lib/cn';
import { safeHref } from '../bubble';
import { formatBytes } from '../lib';
import { useHasMark, useMarkedPieces } from '../search/Marked';
import type { ChatAttachment, ChatMessage, MailInfo } from '../types';
import { isLongMail, mailPieces, personName } from './mailText';

/*
 * Un correo dentro de su burbuja (0.96.0, docs/diseno/correo-que-entra.md §4): lo nuevo a la vista, y la firma, lo citado y a quién más le
 * llegó, plegados. Lo que se busca en el chat los abre.
 */

const MailOriginalDialog = lazy(() => import('./MailOriginalDialog'));

/** Lo de arriba de un correo en su burbuja; `inset`, si después viene un archivo que llega a los bordes. */
export function MailHead({ mail, out, inset }: { mail: MailInfo; out: boolean; inset: boolean }) {
    const people = out ? mail.cc : mail.others;
    if (!mail.guest && people.length === 0 && !mail.missed) return null;
    return (
        <div className={cn(inset && 'igr:px-2 igr:pt-1')}>
            <MailWriter mail={mail} />
            <MailPeople mail={mail} out={out} />
            <MailMissed who={mail.missed} />
        </div>
    );
}

/** Lo de abajo: la firma, lo citado y el original. */
export function MailFoot({ m, mail, conversationId }: { m: ChatMessage; mail: MailInfo; conversationId: string }) {
    const [original, setOriginal] = useState(false);
    return (
        <>
            <MailNothing mail={mail} />
            <MailMore mail={mail} onOriginal={() => setOriginal(true)} />
            {original ? (
                <Suspense fallback={null}>
                    <MailOriginalDialog conversationId={conversationId} messageId={m.id} mail={mail} onClose={() => setOriginal(false)} />
                </Suspense>
            ) : null}
        </>
    );
}

/** Quién lo escribió, si no fue la persona del chat: alguien que estaba copiado. */
function MailWriter({ mail }: { mail: MailInfo }) {
    if (!mail.guest || !mail.from) return null;
    return (
        <p className="igr:mb-0.5 igr:text-caption">
            <span className="igr:font-medium igr:break-words">{personName(mail.from)}</span>
            {mail.from.name ? <span className="igr-bubble-meta igr:break-all"> · {mail.from.email}</span> : null}
        </p>
    );
}

/** De los que iban en copia, a quién no le llegó. */
function MailMissed({ who }: { who: string[] | undefined }) {
    const { t } = useTranslation();
    if (!who || who.length === 0) return null;
    return (
        <p className="igr:mb-1 igr:flex igr:items-start igr:gap-1 igr:text-caption igr:font-medium">
            <AlertTriangle className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{t('inboxEmail.people.missed', { who: who.join(', ') })}</span>
        </p>
    );
}

/** «Copia a dos personas» y los demás archivos de un correo que sale más tarde. */
export function MailExtras({ files = 0, cc = [], inline = false }: { files?: number | undefined; cc?: readonly string[] | undefined; inline?: boolean }) {
    const { t } = useTranslation();
    const parts = [...(files > 0 ? [t('inboxEmail.reply.moreFiles', { count: files })] : []), ...(cc.length > 0 ? [t('inboxEmail.reply.copyTo', { who: cc.join(', ') })] : [])];
    if (parts.length === 0) return null;
    return inline ? <span className="igr:text-muted-foreground"> · {parts.join(' · ')}</span> : <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{parts.join(' · ')}</p>;
}

/** «Para Ventas y 2 más», que se abre. Solo si había alguien más: de un correo entre dos ya se sabe a quién le llegó. */
function MailPeople({ mail, out }: { mail: MailInfo; out: boolean }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const list = useId();
    const others = out ? mail.cc : mail.others;
    const first = others[0];
    if (first === undefined) return null;
    return (
        <div className="igr:mb-1 igr:text-caption">
            <button type="button" aria-expanded={open} aria-controls={list} onClick={() => setOpen(!open)} className={LINK}>
                <Users className="igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:min-w-0 igr:truncate">
                    {others.length === 1 ? t('inboxEmail.people.one', { name: personName(first) }) : t('inboxEmail.people.more', { name: personName(first), count: others.length - 1 })}
                </span>
                <Arrow open={open} />
            </button>
            <dl id={list} hidden={!open} className="igr-bubble-meta igr:mt-1 igr:space-y-0.5">
                <PeopleRow label={t('inboxEmail.people.to')} people={mail.to} />
                <PeopleRow label={t('inboxEmail.people.cc')} people={mail.cc} />
            </dl>
        </div>
    );
}

export function PeopleRow({ label, people }: { label: string; people: MailInfo['to'] }) {
    if (people.length === 0) return null;
    return (
        <div className="igr:flex igr:gap-1.5">
            <dt className="igr:shrink-0">{label}</dt>
            <dd className="igr:min-w-0 igr:break-words">{people.map((p) => (p.name ? `${p.name} <${p.email}>` : p.email)).join(', ')}</dd>
        </div>
    );
}

/** El texto como lo escribió, con los enlaces a la vista. Uno muy largo se pliega. */
export function MailText({ text, meta }: { text: string; meta?: ReactNode }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const pieces = mailPieces(text);
    const shown = useMarkedPieces(pieces.map((p) => p.text));
    const long = isLongMail(text);
    // Lo que se busca puede estar en la parte plegada.
    const found = useHasMark(text);
    const cut = long && !open && !found;
    return (
        <>
            <p className={cn('igr:flow-root igr:whitespace-pre-wrap igr:break-words', cut && 'igr:max-h-80 igr:overflow-hidden igr:[mask-image:linear-gradient(to_bottom,#000_75%,transparent)]')}>
                {pieces.map((p, i) => {
                    const href = safeHref(p.url);
                    return href ? (
                        <a key={i} href={href} title={p.url} target="_blank" rel="noopener noreferrer nofollow" className="igr:break-words igr:underline igr:underline-offset-2">
                            {shown[i]}
                        </a>
                    ) : (
                        <span key={i}>{shown[i]}</span>
                    );
                })}
                {meta ? <span className="igr:float-right igr:ml-2.5">{meta}</span> : null}
            </p>
            {long && !found ? (
                <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className={cn(LINK, 'igr:mt-1 igr:text-caption')}>
                    {t(open ? 'inboxEmail.text.less' : 'inboxEmail.text.more')}
                    <Arrow open={open} />
                </button>
            ) : null}
        </>
    );
}

/** Un correo sin nada escrito: es una imagen, o vino vacío. */
function MailNothing({ mail }: { mail: MailInfo }) {
    const { t } = useTranslation();
    if (mail.only === null) return null;
    return (
        <p className="igr-bubble-meta igr:flex igr:items-start igr:gap-1.5 igr:text-support igr:italic">
            {mail.only === 'image' ? <ImageIcon className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden /> : null}
            {t(`inboxEmail.only.${mail.only}`)}
        </p>
    );
}

/** «Ver lo anterior», «Firma» y «Ver el correo original», en un renglón. */
function MailMore({ mail, onOriginal }: { mail: MailInfo; onOriginal: () => void }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState<Partial<Record<'previous' | 'signature', boolean>>>({});
    const id = useId();
    const found = { previous: useHasMark(mail.previous), signature: useHasMark(mail.signature) };
    const parts = (['previous', 'signature'] as const).filter((k) => mail[k] !== null);
    const isOpen = (k: 'previous' | 'signature') => open[k] ?? found[k];
    if (parts.length === 0 && !mail.original) return null;
    return (
        <div className="igr:mt-1.5 igr:text-caption">
            <div className="igr:flex igr:flex-wrap igr:gap-x-3 igr:gap-y-1">
                {parts.map((k) => (
                    <button key={k} type="button" aria-expanded={isOpen(k)} aria-controls={`${id}-${k}`} onClick={() => setOpen((o) => ({ ...o, [k]: !isOpen(k) }))} className={LINK}>
                        {t(`inboxEmail.more.${k}`)}
                        <Arrow open={isOpen(k)} />
                    </button>
                ))}
                {mail.original ? (
                    <button type="button" aria-haspopup="dialog" onClick={onOriginal} className={LINK}>
                        <MailOpen className="igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('inboxEmail.original.open')}
                    </button>
                ) : null}
            </div>
            {parts.map((k) => (
                <div key={k} id={`${id}-${k}`} hidden={!isOpen(k)} className="igr:mt-1.5 igr:max-h-72 igr:overflow-y-auto igr:border-l-2 igr:border-black/15 igr:pl-2.5 igr:text-support igr:dark:border-white/25" tabIndex={isOpen(k) ? 0 : undefined} role="group" aria-label={t(`inboxEmail.more.${k}Label`)}>
                    <MailText text={mail[k] ?? ''} />
                </div>
            ))}
        </div>
    );
}

/** Un archivo que no se guardó: pesaba mucho o puede dañar un equipo. No hay nada que volver a intentar. */
export function MailFileGone({ a, code, locale }: { a: ChatAttachment; code: 'too_large' | 'unsafe'; locale: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:mt-1 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-caption igr:dark:bg-white/5">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                <FileWarning className="igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:min-w-0 igr:break-words">
                    {a.name ?? t('inbox.attachment.document')} · {formatBytes(a.size, locale)}
                </span>
            </p>
            <p className="igr-bubble-meta igr:mt-0.5">{t(`inboxEmail.file.${code}`)}</p>
        </div>
    );
}

export const isMailFileGone = (code: string | undefined): code is 'too_large' | 'unsafe' => code === 'too_large' || code === 'unsafe';

const LINK = cn(
    'igr:inline-flex igr:max-w-full igr:items-center igr:gap-1 igr:rounded-md igr:text-left igr:font-medium igr:underline-offset-2 igr:opacity-80 igr:outline-none igr:hover:underline igr:hover:opacity-100 igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
    TOUCH_AROUND,
);

function Arrow({ open }: { open: boolean }) {
    return <ChevronDown className={cn('igr:size-3.5 igr:shrink-0 igr:transition-transform igr:motion-reduce:transition-none', open && 'igr:rotate-180')} aria-hidden />;
}
