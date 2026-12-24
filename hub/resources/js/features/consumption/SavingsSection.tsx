import { ArrowRight, ListChecks, Mail, MessageCircle, MessagesSquare, PiggyBank, UserMinus, type LucideIcon } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { InlineFold } from '@/components/ui/fold';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { countryName } from '@/lib/country';
import { formatDate, formatMoney, formatNumber, formatPeriod } from '@/lib/format';
import { toast } from '@/stores/toast';
import { formatRate, type GroupTip, type OpenChatTip, type Savings, type SavingTip, type SplitTip, useSavings, useSavingTip } from './savings';

/*
 * «Cómo pagar menos» (0.94.0): en Consumo, debajo de lo que va del mes. Cada consejo dice qué pasó, cuánto se ahorraría al mes, de dónde sale y
 * tiene un botón que lo hace. Sin nada que valga la pena no se ve, y no se suman entre ellos: cada mensaje cuenta en uno solo.
 */

const ICON: Record<SavingTip['key'], LucideIcon> = { open_chat: MessagesSquare, never_read: UserMinus, email_readers: Mail, split_replies: MessageCircle };

export function SavingsSection({ locale }: { locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const data = useSavings(workspace.id).data;
    const tips = data?.tips ?? [];
    // Los consejos completan la página: si no se pudieron calcular, lo demás se ve igual.
    if (data === undefined || tips.length === 0) {
        return null;
    }
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={
                    <span className="igr:flex igr:items-center igr:gap-2">
                        <PiggyBank className="igr:size-[18px] igr:shrink-0 igr:text-success-icon" aria-hidden />
                        {t('savings.title')}
                    </span>
                }
                description={t('savings.description', { days: data.days })}
            />
            <ul className={CARD_ROWS}>
                {tips.map((tip) => (
                    <TipRow key={tip.key} tip={tip} data={data} locale={locale} />
                ))}
            </ul>
        </Card>
    );
}

function TipRow({ tip, data, locale }: { tip: SavingTip; data: Savings; locale: string }) {
    const { t } = useTranslation();
    const Icon = ICON[tip.key];
    const n = (v: number) => formatNumber(v, locale);
    const money = (m: { usd: number; local: number | null }) => (m.local === null ? formatMoney(m.usd, 'USD', locale) : formatMoney(m.local, data.currency, locale));
    return (
        <li className="igr:grid igr:gap-x-6 igr:gap-y-3 igr:px-4 igr:py-4 igr:sm:px-5 igr:md:grid-cols-[minmax(0,1fr)_auto]">
            <div className="igr:min-w-0">
                <h3 className="igr:flex igr:items-start igr:gap-2 igr:text-body igr:font-semibold igr:text-balance">
                    <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    {t(`savings.${tip.key}.title`)}
                </h3>
                <p className="igr:mt-1 igr:max-w-prose igr:text-support igr:text-muted-foreground">
                    {t(`savings.${tip.key}.body`, { count: tip.messages, n: n(tip.messages), people: 'people' in tip ? n(tip.people) : '', cost: money(tip.cost), days: data.days })}
                    {tip.key === 'split_replies' && tip.agent > 0 ? ` ${t('savings.split_replies.agent', { count: tip.agent, n: n(tip.agent) })}` : null}
                </p>
                <InlineFold className="igr:mt-1.5 igr:text-muted-foreground" label={t('savings.source')}>
                    <Source tip={tip} data={data} cost={money(tip.cost)} locale={locale} />
                </InlineFold>
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2 igr:md:max-w-64 igr:md:flex-col igr:md:items-end igr:md:justify-start igr:md:text-right">
                <p>
                    <span className="igr:block igr:text-heading igr:font-semibold igr:tabular-nums">{t('savings.about', { amount: money(tip.saving) })}</span>
                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('savings.less')}</span>
                </p>
                {tip.key === 'open_chat' ? <OpenChatAction tip={tip} locale={locale} /> : tip.key === 'split_replies' ? <SplitAction tip={tip} locale={locale} /> : <GroupAction tip={tip} />}
            </div>
        </li>
    );
}

/** De dónde sale la cifra: lo que costaron, la tarifa de Meta en cada país y lo que cambia la cuenta. */
function Source({ tip, data, cost, locale }: { tip: SavingTip; data: Savings; cost: string; locale: string }) {
    const { t } = useTranslation();
    return (
        <ul className="igr:mt-1 igr:max-w-prose igr:list-disc igr:space-y-1 igr:pl-5 igr:text-caption igr:text-muted-foreground">
            <li>{t('savings.spent', { count: tip.messages, n: formatNumber(tip.messages, locale), cost, days: data.days })}</li>
            {tip.rates.map((r) => (
                <li key={r.country}>
                    {t(tip.key === 'open_chat' ? 'savings.rate.change' : tip.key === 'split_replies' ? 'savings.rate.chat' : 'savings.rate.promo', {
                        count: r.messages,
                        n: formatNumber(r.messages, locale),
                        country: countryName(r.country, locale),
                        from: formatRate(r.from, locale),
                        to: formatRate(r.to, locale),
                    })}
                    {r.since !== null ? ` ${t('savings.rate.since', { date: formatDate(r.since, locale, 'UTC') })}` : null}
                </li>
            ))}
            {data.meta_check !== null ? <li>{t('savings.meta', { month: formatPeriod(data.meta_check.month, locale), pct: data.meta_check.pct })}</li> : null}
            <li>{t(`savings.${tip.key}.note`)}</li>
        </ul>
    );
}

/** Quien no puede hacerlo sabe a quién pedírselo. */
function Ask({ children }: { children: ReactNode }) {
    return <p className="igr:text-caption igr:text-muted-foreground">{children}</p>;
}

/** Prender «Con el chat abierto…» en las automatizaciones, con la lista de cuáles antes de cambiar nada. */
function OpenChatAction({ tip, locale }: { tip: OpenChatTip; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const use = useSavingTip<'open_chat'>(workspace.id, 'open_chat');
    const ready = tip.flows.filter((f) => !f.draft);
    const drafts = tip.flows.filter((f) => f.draft);
    if (!useCan('manageMarketing')) {
        return <Ask>{t('savings.ask.marketing')}</Ask>;
    }
    const link = (f: OpenChatTip['flows'][number]) => (
        <Link to={`/w/${workspace.id}/flujos/${f.id}`} className="igr:font-medium igr:text-primary igr:hover:underline">
            {f.name}
        </Link>
    );
    // Con cambios sin publicar se prende allá: publicar desde aquí sacaría también esos cambios.
    if (ready.length === 0) {
        return (
            <Ask>
                {t('savings.open_chat.drafts', { count: drafts.length })} {drafts.map((f, i) => <span key={f.id}>{i > 0 ? ', ' : null}{link(f)}</span>)}
            </Ask>
        );
    }
    const confirm = () =>
        use.mutate(
            { flows: ready.map((f) => f.id) },
            {
                onSuccess: (done) => {
                    setOpen(false);
                    if (done.changed.length > 0) toast.success(t('savings.open_chat.done', { count: done.changed.length }));
                    else if (done.skipped.length === 0) toast.success(t('savings.open_chat.already'));
                    for (const f of done.skipped) toast.error(t('savings.open_chat.skipped', { name: f.name, reason: f.reason }));
                },
            },
        );
    return (
        <>
            <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>
                {t('savings.open_chat.do', { count: ready.length })}
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={t('savings.open_chat.confirm', { count: ready.length })}
                description={t('savings.open_chat.confirmHelp')}
                confirmLabel={t('savings.open_chat.confirmDo')}
                loading={use.isPending}
                onConfirm={confirm}
            >
                <ul className="igr:mt-4 igr:divide-y igr:rounded-lg igr:border igr:text-support">
                    {ready.map((f) => (
                        <li key={f.id} className="igr:flex igr:items-baseline igr:justify-between igr:gap-4 igr:px-3 igr:py-2">
                            <span className="igr:min-w-0 igr:font-medium igr:break-words">{f.name}</span>
                            <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('savings.open_chat.messages', { count: f.messages, n: formatNumber(f.messages, locale) })}</span>
                        </li>
                    ))}
                </ul>
                {drafts.length > 0 ? (
                    <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">
                        {t('savings.open_chat.drafts', { count: drafts.length })} {drafts.map((f, i) => <span key={f.id}>{i > 0 ? ', ' : null}{link(f)}</span>)}
                    </p>
                ) : null}
                <FieldError message={use.error ? errorMessage(use.error, t) : undefined} />
            </ConfirmDialog>
        </>
    );
}

/** Guarda el grupo y abre una campaña nueva que ya lo deja por fuera. */
function GroupAction({ tip }: { tip: GroupTip }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const use = useSavingTip<'group'>(workspace.id, tip.key);
    if (!useCan('manageMarketing')) {
        return <Ask>{t('savings.ask.marketing')}</Ask>;
    }
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:md:flex-col igr:md:items-end">
            <Button
                type="button"
                size="sm"
                variant="outline"
                loading={use.isPending}
                onClick={() =>
                    use.mutate(
                        {},
                        {
                            onSuccess: ({ group }) => void navigate(`/w/${workspace.id}/campanas/nueva?canal=whatsapp&sin=${group.id}`),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        },
                    )
                }
            >
                {t('savings.group.do')}
                <ArrowRight />
            </Button>
            {tip.group !== null ? (
                <Button asChild variant="link" size="sm">
                    <Link to={`/w/${workspace.id}/segmentos/${tip.group.id}`}>{t('savings.group.see')}</Link>
                </Button>
            ) : null}
        </div>
    );
}

/** Contárselo a quien contesta así; si solo es el agente con IA, sus instrucciones. */
function SplitAction({ tip, locale }: { tip: SplitTip; locale: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const use = useSavingTip<'split_replies'>(workspace.id, 'split_replies');
    if (!useCan('manageInbox')) {
        return <Ask>{t('savings.ask.inbox')}</Ask>;
    }
    if (tip.people === 0) {
        return (
            <Button asChild size="sm" variant="outline">
                <Link to={`/w/${workspace.id}/bandeja/agente`}>{t('savings.split_replies.agentDo')}</Link>
            </Button>
        );
    }
    if (tip.told_at !== null) {
        return (
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                <ListChecks className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                {t('savings.split_replies.told', { date: formatDate(tip.told_at, locale, workspace.timezone) })}
            </p>
        );
    }
    return (
        <Button
            type="button"
            size="sm"
            variant="outline"
            loading={use.isPending}
            onClick={() =>
                use.mutate(
                    {},
                    {
                        onSuccess: ({ told }) => (told > 0 ? toast.success(t('savings.split_replies.done', { count: told })) : undefined),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    },
                )
            }
        >
            {t('savings.split_replies.do')}
        </Button>
    );
}
