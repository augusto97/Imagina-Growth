import { BadgeCheck, Ban, BellRing, CalendarClock, Copy, Eye, FileDown, FileText, Link2, Pencil, Send, ThumbsDown, ThumbsUp, Wallet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { copyText } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { BoxFold } from '@/components/ui/fold';
import { MoreMenu } from '@/components/ui/more-menu';
import { SheetBody, SheetFooter } from '@/components/ui/sheet';
import { SIDE_LINK } from '@/components/ui/side-section';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { quotePdfUrl, useQuoteLink } from './api';
import { dayName, daysTo } from './dates';
import { fromData, totalsOf } from './form';
import { isNumber, shown } from './numbers';
import type { QuoteDialog } from './QuoteActions';
import { QuotePreview } from './SendStep';
import { chargeKey, timeToRemind } from './state';
import { StateBadge } from './StateText';
import { TotalsBlock } from './TotalsBlock';
import type { QuoteDetail, QuoteEvent } from './types';

/** Una cotización que el cliente ya tiene (0.92.0): en qué va, qué sigue y todo lo que ha pasado con ella. */
export function QuoteView({ quote, onDialog, onEdit, onSend, onCopy }: { quote: QuoteDetail; onDialog: (dialog: QuoteDialog) => void; onEdit: () => void; onSend: () => void; onCopy: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [seeing, setSeeing] = useState(false);
    const money = (value: string) => formatMoney(value, quote.currency, workspace.locale);
    const form = fromData(quote.input);
    const totals = totalsOf(form, quote.currency);
    const { can, money: due } = quote;
    const waiting = quote.state === 'sent' || quote.state === 'viewed';
    const charge = chargeKey(quote);
    const now = useNow();

    return (
        <>
            <SheetBody data-quote-read className="igr:space-y-6">
                <section aria-label={t('salesQuotes.view.now')} className="igr:space-y-4">
                    <div>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                            <StateBadge quote={quote} />
                        </div>
                        <p className="igr:mt-2 igr:text-figure igr:font-semibold igr:tabular-nums">{money(quote.total)}</p>
                        <Dates quote={quote} />
                        <Accepted accepted={quote.accepted} />
                        <Around quote={quote} />
                    </div>
                    {quote.decline !== null && (quote.decline.label !== null || quote.decline.note !== null) ? (
                        <Callout tone="neutral" title={quote.decline.label !== null ? t('salesQuotes.view.whyNotReason', { reason: quote.decline.label }) : t('salesQuotes.view.whyNot')}>
                            {quote.decline.note !== null ? `«${quote.decline.note}»` : null}
                        </Callout>
                    ) : null}
                    {due !== null && Number(due.paid) > 0 ? (
                        <dl className="igr:flex igr:flex-wrap igr:gap-x-8 igr:gap-y-2">
                            <div>
                                <dt className="igr:text-caption igr:text-muted-foreground">{t('salesQuotes.view.paid')}</dt>
                                <dd className="igr:text-section igr:font-semibold igr:text-success igr:tabular-nums">{money(due.paid)}</dd>
                            </div>
                            {Number(due.left) > 0 ? (
                                <div>
                                    <dt className="igr:text-caption igr:text-muted-foreground">{t('salesQuotes.view.left')}</dt>
                                    <dd className="igr:text-section igr:font-semibold igr:tabular-nums">{money(due.left)}</dd>
                                </div>
                            ) : null}
                        </dl>
                    ) : null}
                    {due?.processing ? <Callout tone="info">{t('salesQuotes.view.processing')}</Callout> : null}
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {quote.state === 'expired' && can.renew ? (
                            <Button onClick={() => onDialog('renew')}>
                                <CalendarClock aria-hidden />
                                {t('quoteStrip.do.renew')}
                            </Button>
                        ) : null}
                        {can.remind ? (
                            <Button variant={timeToRemind(quote, now) ? 'default' : 'outline'} onClick={() => onDialog('remind')}>
                                <BellRing aria-hidden />
                                {t('quoteStrip.do.remind')}
                            </Button>
                        ) : null}
                        {charge !== null ? (
                            <Button variant={waiting ? 'outline' : 'default'} onClick={() => onDialog('charge')}>
                                <Wallet aria-hidden />
                                {t(`quoteStrip.do.${charge}`)}
                            </Button>
                        ) : null}
                        {quote.state === 'declined' && can.edit ? (
                            <Button onClick={onEdit}>
                                <Pencil aria-hidden />
                                {t('salesQuotes.do.editAgain')}
                            </Button>
                        ) : null}
                        {quote.state === 'cancelled' ? (
                            <Button onClick={onCopy}>
                                <Copy aria-hidden />
                                {t('salesQuotes.do.another')}
                            </Button>
                        ) : null}
                        <Button variant="outline" onClick={() => setSeeing(true)}>
                            <Eye aria-hidden />
                            {t('salesQuotes.do.see')}
                        </Button>
                    </div>
                </section>

                <section aria-label={t('salesQuotes.lines')} className="igr:space-y-3 igr:border-t igr:pt-5">
                    <ul className="igr:divide-y">
                        {form.lines.map((line, i) => {
                            const net = totals.lines[i]?.net ?? null;
                            const off = line.optional && !line.chosen;
                            return (
                                <li key={line.key} className="igr:flex igr:items-start igr:justify-between igr:gap-4 igr:py-2.5 igr:first:pt-0">
                                    <div className="igr:min-w-0">
                                        <p className={cn('igr:text-body igr:font-medium igr:break-words', off && 'igr:font-normal igr:text-muted-foreground')}>{line.name}</p>
                                        {line.detail !== '' ? <p className="igr:mt-0.5 igr:text-support igr:break-words igr:whitespace-pre-line igr:text-muted-foreground">{line.detail}</p> : null}
                                        <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                            {[
                                                `${shown(line.quantity, workspace.locale)}${line.unit !== '' ? ` ${line.unit}` : ''} × ${isNumber(line.price) ? money(line.price) : '—'}`,
                                                ...(Number(line.discount) > 0 ? [`−${line.discount_type === 'percent' ? `${shown(line.discount, workspace.locale, 2)} %` : money(line.discount)}`] : []),
                                                ...(line.optional ? [t(line.chosen ? 'salesQuotes.view.optionalIn' : 'salesQuotes.view.optionalOut')] : []),
                                            ].join(' · ')}
                                        </p>
                                    </div>
                                    <p className={cn('igr:shrink-0 igr:text-body igr:tabular-nums', off ? 'igr:text-muted-foreground' : 'igr:font-medium')}>{net === null ? '—' : money(net)}</p>
                                </li>
                            );
                        })}
                    </ul>
                    <TotalsBlock totals={totals} taxes={form.taxes} currency={quote.currency} className="igr:ml-auto igr:border-t igr:pt-3 igr:sm:w-72" />
                    {form.terms !== '' ? (
                        <div className="igr:space-y-1">
                            <h3 className="igr:text-support igr:font-medium">{t('salesQuotes.terms.terms')}</h3>
                            <p className="igr:max-w-prose igr:text-support igr:break-words igr:whitespace-pre-line igr:text-muted-foreground">{form.terms}</p>
                        </div>
                    ) : null}
                </section>
                {quote.history.length > 0 ? (
                    <BoxFold label={t('salesQuotes.view.history')} aside={<span className="igr:text-caption igr:text-muted-foreground">{quote.history.length}</span>}>
                        <ol className="igr:space-y-2.5">
                            {quote.history.map((event, i) => (
                                <HistoryItem key={i} event={event} />
                            ))}
                        </ol>
                    </BoxFold>
                ) : null}
            </SheetBody>
            <SheetFooter>
                <ViewMenu quote={quote} onDialog={onDialog} onSend={onSend} onCopy={onCopy} />
                {can.edit && quote.state !== 'declined' ? (
                    <Button variant="outline" onClick={onEdit}>
                        <Pencil aria-hidden />
                        {t('salesQuotes.do.edit')}
                    </Button>
                ) : null}
            </SheetFooter>
            <Dialog open={seeing} onOpenChange={setSeeing}>
                <DialogContent className="igr:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>{t('salesQuotes.do.see')}</DialogTitle>
                        <DialogDescription>{t('salesQuotes.view.seeHelp')}</DialogDescription>
                    </DialogHeader>
                    <QuotePreview quote={quote} />
                </DialogContent>
            </Dialog>
        </>
    );
}

/** Su chat y su perfil, a un toque; donde ya se está viendo uno de los dos, no se repite. */
function Around({ quote }: { quote: QuoteDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    const chat = quote.conversation_id !== null && !pathname.includes(quote.conversation_id);
    const person = quote.contact?.can_open === true && !pathname.includes(quote.contact.id) ? quote.contact : null;
    if (!chat && person === null) return null;
    return (
        <p className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-4 igr:text-support">
            {chat ? (
                <Link className={SIDE_LINK} to={`/w/${workspace.id}/bandeja/${quote.conversation_id ?? ''}`}>
                    {t('salesQuotes.view.chat')}
                </Link>
            ) : null}
            {person !== null ? (
                <Link className={SIDE_LINK} to={`/w/${workspace.id}/contactos/${person.id}`}>
                    {t('salesQuotes.view.profile')}
                </Link>
            ) : null}
        </p>
    );
}

/** Hasta cuándo vale, mientras todavía importa. */
function Dates({ quote }: { quote: QuoteDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (quote.valid_until === null || !['sent', 'viewed'].includes(quote.state)) return null;
    const left = daysTo(quote.valid_until, workspace.timezone);
    return (
        <p className={cn('igr:text-support', left <= 1 ? 'igr:font-medium igr:text-warning' : 'igr:text-muted-foreground')}>
            {left <= 0 ? t('salesQuotes.view.untilToday') : left === 1 ? t('salesQuotes.view.untilTomorrow') : t('salesQuotes.view.until', { day: dayName(quote.valid_until, workspace.locale), count: left })}
        </p>
    );
}

/** Quién la aceptó, que puede no ser con quien se habla, y si confirmó el código. */
function Accepted({ accepted }: Pick<QuoteDetail, 'accepted'>) {
    const { t } = useTranslation();
    if (accepted === null) return null;
    const staff = accepted.by === 'staff' || accepted.by === 'payment';
    return (
        <p className="igr:text-support igr:break-words igr:text-muted-foreground">
            {[
                !staff && accepted.name !== null ? t('salesQuotes.view.acceptedBy', { name: accepted.name }) : t(`salesQuotes.history.accepted.${staff ? accepted.by : 'contact'}`),
                ...(accepted.verified !== null ? [t(`salesQuotes.view.verified.${accepted.verified}`)] : []),
            ].join('. ')}
        </p>
    );
}

function ViewMenu({ quote, onDialog, onSend, onCopy }: { quote: QuoteDetail; onDialog: (dialog: QuoteDialog) => void; onSend: () => void; onCopy: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { can } = quote;
    const share = useQuoteLink(workspace.id, quote.id);
    const copy = () => {
        if (quote.url === null) return share.mutate();
        void copyText(quote.url).then((ok) => (ok ? toast.success(t('salesQuotes.link.copied')) : undefined));
    };
    return (
        <MoreMenu label={t('salesQuotes.do.more')}>
            {can.send ? (
                <DropdownMenuItem onSelect={onSend}>
                    <Send aria-hidden />
                    {t('salesQuotes.do.sendAgain')}
                </DropdownMenuItem>
            ) : null}
            {quote.url !== null ? (
                <DropdownMenuItem onSelect={copy}>
                    <Link2 aria-hidden />
                    {t('salesQuotes.link.copy')}
                </DropdownMenuItem>
            ) : null}
            <DropdownMenuItem asChild>
                <a href={quotePdfUrl(workspace.id, quote.id)} target="_blank" rel="noreferrer">
                    <FileDown aria-hidden />
                    {t('salesQuotes.do.pdf')}
                </a>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem onSelect={onCopy}>
                <Copy aria-hidden />
                {t('salesQuotes.do.copy')}
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onDialog('template')}>
                <FileText aria-hidden />
                {t('salesQuotes.do.template')}
            </DropdownMenuItem>
            {can.accept || can.decline || can.renew || can.cancel || can.pay ? <DropdownMenuSeparator /> : null}
            {can.accept ? (
                <DropdownMenuItem onSelect={() => onDialog('accept')}>
                    <ThumbsUp aria-hidden />
                    {t('salesQuotes.do.accept')}
                </DropdownMenuItem>
            ) : null}
            {can.decline ? (
                <DropdownMenuItem onSelect={() => onDialog('decline')}>
                    <ThumbsDown aria-hidden />
                    {t('salesQuotes.do.decline')}
                </DropdownMenuItem>
            ) : null}
            {can.pay ? (
                <DropdownMenuItem onSelect={() => onDialog('pay')}>
                    <BadgeCheck aria-hidden />
                    {t('quoteStrip.do.pay')}
                </DropdownMenuItem>
            ) : null}
            {can.renew && quote.state !== 'expired' ? (
                <DropdownMenuItem onSelect={() => onDialog('renew')}>
                    <CalendarClock aria-hidden />
                    {t('salesQuotes.do.newDate')}
                </DropdownMenuItem>
            ) : null}
            {can.cancel ? (
                <DropdownMenuItem onSelect={() => onDialog('cancel')}>
                    <Ban aria-hidden />
                    {t('salesQuotes.do.cancel')}
                </DropdownMenuItem>
            ) : null}
        </MoreMenu>
    );
}

function HistoryItem({ event }: { event: QuoteEvent }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { kind, data } = event;
    const text =
        kind === 'accepted' ? t(`salesQuotes.history.accepted.${data.by === 'staff' || data.by === 'payment' ? data.by : 'contact'}`)
        : kind === 'declined' ? t(`salesQuotes.history.declined.${data.by === 'staff' ? 'staff' : 'contact'}`)
        : kind === 'sent' || kind === 'reminded' ? t(`salesQuotes.history.${kind}`, { channel: t(`salesQuotes.history.channel.${data.channel ?? 'link'}`) })
        : kind === 'renewed' ? t('salesQuotes.history.renewed', { day: data.until ? dayName(data.until, workspace.locale) : '' })
        : kind === 'changed' ? t('salesQuotes.history.changed', { version: event.version })
        : kind === 'asked' ? t('salesQuotes.history.asked', { what: data.what ?? '' })
        : t(`salesQuotes.history.${kind}`);
    return (
        <li className="igr:text-support">
            <p className="igr:break-words">{text}</p>
            <p className="igr:text-caption igr:text-muted-foreground" title={formatDateTime(event.at, workspace.locale)}>
                {[event.by, formatRelative(event.at, workspace.locale)].filter(Boolean).join(' · ')}
            </p>
        </li>
    );
}
