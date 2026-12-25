import { ExternalLink, MailX, MessageCircle } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type OtherMailDetail, type OtherMailRow, useMakeChat, useOtherMailOne } from './api';
import { domainOf, personName, ReasonBadge, useMailWords } from './words';

/**
 * Un correo de «Otros» (0.96.0): quién, por qué no fue un chat y lo que dice, sin nada de afuera ni archivos (los enlaces van aparte, con el nombre
 * del sitio). Desde aquí se vuelve un chat. `row`: lo que ya se sabe de él, para pintar la cabecera de una vez.
 */
export function OtherMailSheet({ id, row, onClose }: { id: string | null; row: OtherMailRow | undefined; onClose: () => void }) {
    return (
        <Sheet open={id !== null} onOpenChange={(open) => (open ? undefined : onClose())}>
            <SheetContent side="right" className="igr:max-w-xl" aria-describedby={undefined} dirty={false}>
                {id !== null ? <Reading key={id} id={id} row={row} onClose={onClose} /> : null}
            </SheetContent>
        </Sheet>
    );
}

function Reading({ id, row, onClose }: { id: string; row: OtherMailRow | undefined; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const mail = useOtherMailOne(workspace.id, id);
    const gone = isApiError(mail.error) && mail.error.status === 404;
    const known = mail.data ?? row;
    return (
        <>
            {known && !gone ? <Head row={known} /> : <SheetHeader><SheetTitle>{t('otherMail.title')}</SheetTitle></SheetHeader>}
            {gone ? (
                <SheetBody>
                    <EmptyState size="compact" bordered={false} icon={MailX} title={t('otherMail.read.gone')} description={t('otherMail.read.goneHelp')} />
                </SheetBody>
            ) : blockedByError(mail) ? (
                <SheetBody>
                    <ErrorState error={mail.error} onRetry={() => void mail.refetch()} />
                </SheetBody>
            ) : mail.data === undefined ? (
                <SheetBody className="igr:space-y-2.5" aria-busy aria-label={t('otherMail.read.loading')}>
                    <Skeleton className="igr:h-4 igr:w-3/4" />
                    <Skeleton className="igr:h-4 igr:w-full" />
                    <Skeleton className="igr:h-4 igr:w-2/3" />
                </SheetBody>
            ) : (
                <>
                    <SheetBody className="igr:space-y-4">
                        <StaleLine query={mail} />
                        <Body mail={mail.data} />
                    </SheetBody>
                    <Act mail={mail.data} onClose={onClose} />
                </>
            )}
        </>
    );
}

function Head({ row }: { row: OtherMailRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { who, email, subject } = useMailWords(row);
    return (
        <SheetHeader>
            <SheetTitle className="igr:break-words">{subject}</SheetTitle>
            <p className="igr:text-support igr:break-words">
                <span className="igr:font-medium">{who}</span>
                {email ? <span className="igr:text-muted-foreground"> {email}</span> : null}
            </p>
            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                <ReasonBadge reason={row.reason} />
                <span>{formatDateTime(row.at, workspace.locale, workspace.timezone)}</span>
                {row.mailbox ? <span>· {t('otherMail.read.to', { name: row.mailbox })}</span> : null}
            </p>
        </SheetHeader>
    );
}

function Body({ mail }: { mail: OtherMailDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { forwarded, reply_to: writer } = mail;
    return (
        <>
            <p className="igr:text-support igr:text-muted-foreground">{t(`otherMail.why.${mail.reason}`)}</p>
            {forwarded ? (
                <Callout tone="brand" title={t(forwarded.name ? 'otherMail.read.forwarded' : 'otherMail.read.forwardedPlain', { name: forwarded.name, email: forwarded.email })}>
                    {t('otherMail.read.forwardedHelp')}
                </Callout>
            ) : null}
            {writer && mail.from && mail.can.chat ? <p className="igr:text-support">{t('otherMail.read.reply', { email: mail.from.email, name: personName(writer) })}</p> : null}
            {mail.hidden === 'access' ? <Callout tone="neutral">{t('otherMail.read.access')}</Callout> : null}
            {mail.text !== null ? (
                <p className="igr:text-body igr:break-words igr:whitespace-pre-line">{mail.text}</p>
            ) : mail.hidden === null && mail.reason !== 'unreadable' && mail.reason !== 'duplicate' ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('otherMail.read.noText')}</p>
            ) : null}
            {mail.links.length > 0 ? (
                <InlineFold label={<span className="igr:font-medium">{t('otherMail.read.links', { count: mail.links.length })}</span>}>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('otherMail.read.linksHelp')}</p>
                    <ul className="igr:mt-1">
                        {mail.links.map(({ host, url }) => (
                            <li key={url}>
                                <a
                                    href={url}
                                    target="_blank"
                                    rel="noopener noreferrer nofollow"
                                    title={url}
                                    className="igr:inline-flex igr:min-h-8 igr:max-w-full igr:items-center igr:gap-1.5 igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:min-h-10"
                                >
                                    <span className="igr:truncate">{host}</span>
                                    <ExternalLink className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                </a>
                            </li>
                        ))}
                    </ul>
                </InlineFold>
            ) : null}
            <p className="igr:text-caption igr:text-muted-foreground">
                {mail.files > 0 ? `${t('otherMail.read.files', { count: mail.files })} ` : ''}
                {t('otherMail.read.deletes', { date: formatDate(mail.deletes_at, workspace.locale, workspace.timezone) })}
            </p>
        </>
    );
}

/** «Este sí es un chat», y si los que sigan llegando de esa dirección también. Uno que llegó como spam lo pregunta antes. */
function Act({ mail, onClose }: { mail: OtherMailDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const make = useMakeChat(workspace.id);
    const box = useId();
    const { chat, remember, confirm } = mail.can;
    // De un spam no se deja marcado: esa puerta la abre quien está seguro.
    const [always, setAlways] = useState(remember !== null && !confirm);
    const [asking, setAsking] = useState(false);
    const at = (id: string) => `/w/${workspace.id}/bandeja/${id}`;
    if (mail.chat !== null) {
        return (
            <SheetFooter>
                <Button asChild>
                    <Link to={at(mail.chat)}>
                        <MessageCircle aria-hidden />
                        {t('otherMail.act.see')}
                    </Link>
                </Button>
            </SheetFooter>
        );
    }
    if (!chat) return null;
    const go = () =>
        make.mutate(
            { id: mail.id, remember: remember !== null && always, confirm: asking },
            {
                onSuccess: ({ conversation_id: id, with: other, remembered }) => {
                    const next = remembered !== null ? t('otherMail.act.doneRemembered', { address: remembered }) : undefined;
                    setAsking(false);
                    if (id !== null) {
                        toast.success(t('otherMail.act.done'), next);
                        void navigate(at(id));
                        return;
                    }
                    toast.info(other !== null ? t('otherMail.act.withOther', { name: other }) : t('otherMail.act.withTeam'), next);
                    onClose();
                },
                onError: (e) => {
                    setAsking(false);
                    toast.error(errorMessage(e, t));
                },
            },
        );
    return (
        <SheetFooter className="igr:items-center igr:justify-between">
            {remember !== null ? (
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-56 igr:items-start igr:gap-2.5 igr:py-1">
                    <Checkbox id={box} checked={always} onChange={(e) => setAlways(e.target.checked)} className="igr:mt-0.5" />
                    <label htmlFor={box} className="igr:min-w-0 igr:text-support igr:break-words">
                        {t('otherMail.act.remember', { address: remember })}
                    </label>
                </div>
            ) : null}
            <Button className="igr:ml-auto igr:shrink-0" loading={make.isPending && !asking} onClick={() => (confirm ? setAsking(true) : go())} aria-haspopup={confirm ? 'dialog' : undefined}>
                <MessageCircle aria-hidden />
                {t(mail.forwarded ? 'otherMail.act.theirs' : 'otherMail.act.chat')}
            </Button>
            <ConfirmDialog open={asking} onOpenChange={setAsking} title={t('otherMail.spam.title')} description={t('otherMail.spam.body')} confirmLabel={t('otherMail.spam.confirm')} loading={make.isPending} onConfirm={go}>
                {!mail.signed && mail.from ? <Callout tone="warning">{t('otherMail.spam.unsigned', { domain: domainOf(mail.from.email) })}</Callout> : null}
            </ConfirmDialog>
        </SheetFooter>
    );
}
