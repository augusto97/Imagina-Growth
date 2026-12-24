import {
    BookOpen,
    Bot,
    Brain,
    Calculator,
    CalendarDays,
    ClipboardList,
    CornerDownRight,
    CreditCard,
    FileText,
    Gift,
    Hourglass,
    Image,
    LifeBuoy,
    ListChecks,
    type LucideIcon,
    Megaphone,
    MessageCircleQuestion,
    Package,
    Paperclip,
    PlugZap,
    Repeat,
    SearchX,
    ShieldCheck,
    ShoppingBag,
    ShoppingCart,
    Star,
    Ticket,
    UsersRound,
} from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { TOUCH_LINE } from '@/components/ui/touch';
import { handoffReasonKey } from '@/features/inbox/lib';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { baseText, type BasisItem, basisKey, basisLink, type ReplyBasis } from './reply';

/*
 * «En qué se basó» una respuesta de la IA (0.87.0, inteligencia.md §6.25): lo que leyó, consultó y recordaba, en palabras y en orden. Lo
 * que el hub no sabe nombrar no llega aquí, y lo que este panel no conoce no se muestra.
 */

const TEXT_BUTTON = 'igr:rounded-sm igr:font-medium igr:underline-offset-2 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring';

/** Lo que escribió la persona y lo que respondió la IA, como en el chat. */
export function ReplySnippet({ basis, customer }: { basis: Pick<ReplyBasis, 'customer' | 'reply'>; customer: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2">
            {basis.customer ? <Said who={t('agentReply.customerSaid', { name: customer })} text={basis.customer} /> : null}
            {basis.reply ? <Said who={t('agentReply.aiSaid')} text={basis.reply} ai /> : null}
        </div>
    );
}

/** Desde cuántas letras o renglones un mensaje se muestra recortado. */
const LONG = { letters: 200, lines: 4 };

/** Un mensaje del chat, a su lado y con su color; uno largo se recorta. */
export function Said({ who, text, ai = false }: { who: string; text: string; ai?: boolean }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    const long = text.length > LONG.letters || text.split('\n').length > LONG.lines;
    return (
        <div className={cn('igr:flex igr:flex-col igr:gap-1', ai && 'igr:items-end')}>
            <p className={cn('igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium', ai ? 'igr:text-ai' : 'igr:text-muted-foreground')}>
                {ai ? <Bot className="igr:size-3.5" aria-hidden /> : null}
                {who}
            </p>
            <div className={cn('igr:max-w-[92%] igr:rounded-2xl igr:px-3 igr:py-2 igr:text-support', ai ? 'igr:rounded-tr-md igr:border igr:border-ai-line igr:bg-ai-soft' : 'igr:rounded-tl-md igr:bg-secondary')}>
                <p className={cn('igr:break-words igr:whitespace-pre-line', long && !all && 'igr:line-clamp-3')}>{text}</p>
                {long ? (
                    <button type="button" onClick={() => setAll((v) => !v)} aria-expanded={all} className={cn(TEXT_BUTTON, 'igr:mt-0.5 igr:text-caption', ai ? 'igr:text-ai' : 'igr:text-primary', TOUCH_LINE)}>
                        {t(all ? 'agentReply.seeLess' : 'agentReply.seeAll')}
                    </button>
                ) : null}
            </div>
        </div>
    );
}

const ICONS: Record<string, LucideIcon> = {
    source: BookOpen,
    not_found: SearchX,
    search: ShoppingBag,
    product: ShoppingBag,
    photos: Image,
    order: Package,
    order_change: Package,
    cart: ShoppingCart,
    points: Gift,
    system: PlugZap,
    own: ShieldCheck,
    services: CalendarDays,
    slots: CalendarDays,
    appointments: CalendarDays,
    appointment_cancelled: CalendarDays,
    balance: CreditCard,
    packages: Ticket,
    packages_for_sale: Ticket,
    package_link: Ticket,
    quote: Calculator,
    sales_quote: FileText,
    sales_quotes: FileText,
    case: LifeBuoy,
    cases: LifeBuoy,
    case_added: LifeBuoy,
    charge: CreditCard,
    qualification: ClipboardList,
    reviews: Star,
    file: Paperclip,
    asked_team: MessageCircleQuestion,
    team_answer: UsersRound,
    team_decision: UsersRound,
    team: UsersRound,
    identity: ShieldCheck,
    procedure: ListChecks,
    forms: ClipboardList,
    catalog_order: ShoppingBag,
    media: Image,
    ad: Megaphone,
    follow_up: Repeat,
    later: Repeat,
    moment: Hourglass,
};

/** Una línea por cosa, con el enlace a donde se cambia para quien administra el agente. */
export function BasisList({ basis: b }: { basis: ReplyBasis }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const items = b.items.map((item) => ({ item, key: basisKey(item) })).filter((x): x is { item: BasisItem; key: string } => x.key !== null);
    const { facts, forgotten } = b.memory;
    const always = baseText(b.base, t, workspace.locale);
    const used = items.length > 0 || facts.length > 0 || forgotten > 0 || b.handoff_reason !== null;
    return (
        <div className="igr:space-y-3 igr:border-t igr:pt-3">
            {b.fixed ? <p className="igr:text-support">{t('agentReply.basis.fixed')}</p> : null}
            {used ? (
                <ul className="igr:space-y-2.5" aria-label={t('agentReply.basis.listLabel')}>
                    {items.map(({ item, key }, i) => {
                        const said = t(`agentReply.items.${key}`, { name: item.name, count: item.count ?? 1 });
                        const text = item.gone ? t('agentReply.items.gone', { text: said }) : said;
                        const to = b.can_manage ? basisLink(item, workspace.id) : null;
                        return (
                            <Row key={i} icon={ICONS[item.kind] ?? BookOpen}>
                                {text}
                                {to !== null ? (
                                    <>
                                        {' '}
                                        <Link to={to} aria-label={t('agentReply.basis.seeLabel', { what: item.name ?? text })} className={cn(TEXT_BUTTON, 'igr:px-1 igr:text-primary', TOUCH_LINE)}>
                                            {t('agentReply.basis.see')}
                                        </Link>
                                    </>
                                ) : null}
                            </Row>
                        );
                    })}
                    {facts.length > 0 ? (
                        <Row icon={Brain}>
                            {t('agentReply.basis.remembered')}
                            <ul className="igr:mt-1 igr:space-y-0.5 igr:text-muted-foreground">
                                {facts.map((fact) => (
                                    <li key={fact}>{fact}</li>
                                ))}
                                {forgotten > 0 ? <li>{t('agentReply.basis.forgottenToo', { count: forgotten })}</li> : null}
                            </ul>
                        </Row>
                    ) : forgotten > 0 ? (
                        <Row icon={Brain}>{t('agentReply.basis.forgotten', { count: forgotten })}</Row>
                    ) : null}
                    {b.handoff_reason !== null ? (
                        <Row icon={CornerDownRight}>{t('agentReply.basis.handoff', { reason: t(`inbox.handoff.reasons.${handoffReasonKey(b.handoff_reason)}`) })}</Row>
                    ) : null}
                </ul>
            ) : b.fixed ? null : (
                <p className="igr:text-support">{b.base === null ? t('agentReply.basis.nothingOld') : always === null ? t('agentReply.basis.nothing') : t('agentReply.basis.onlyBase', { list: always })}</p>
            )}
            {used && always !== null ? <p className="igr:text-support igr:text-muted-foreground">{t('agentReply.basis.always', { list: always })}</p> : null}
        </div>
    );
}

function Row({ icon: Icon, children }: { icon: LucideIcon; children: ReactNode }) {
    return (
        <li className="igr:flex igr:gap-2.5 igr:text-support">
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:break-words">{children}</div>
        </li>
    );
}
