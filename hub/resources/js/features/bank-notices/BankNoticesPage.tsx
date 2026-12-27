import { Banknote, Check, Clock3, Mail, MailPlus, MailX } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { textList } from '@/features/guides/model';
import { useUpdateMailbox } from '@/features/mailboxes/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useBankPayment, useBankPayments, useBankSettings } from './api';
import { Banks } from './Banks';
import { ConnectDialog } from './ConnectDialog';
import { BANK_VIEWS, type BankView, viewOf, viewParam } from './model';
import { PaymentRow } from './PaymentRow';
import { TeachSheet } from './TeachSheet';
import type { BankSettings, WaitingNotice } from './types';
import { ToTeach, Unproven } from './Waiting';

/**
 * Cobros → «Avisos del banco» (0.96.0, docs/diseno/correo-que-entra.md §5): `cobros/banco?ver=&pago=`. Los pagos que avisó el banco, de quién
 * parecen ser y confirmarlos; los avisos que falta enseñar y los que no se pudieron comprobar; y los bancos que ya se reconocen. Sin conectar,
 * dice qué hace y qué no.
 */
export function BankNoticesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = useCan('useInbox');
    const settings = useBankSettings(workspace.id, allowed);
    const [connecting, setConnecting] = useState<{ start: string | null } | null>(null);
    const [teaching, setTeaching] = useState<WaitingNotice | null>(null);

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('bankNotices.title')} />
                <LockedState title={t('bankNotices.forbidden.title')} description={t('bankNotices.forbidden.body')} />
            </div>
        );
    }
    const s = settings.data;
    const connected = s !== undefined && (s.boxes.length > 0 || s.senders.length > 0 || s.waiting.length > 0);
    return (
        <div>
            <PageHeader title={t('bankNotices.title')} description={connected ? t('bankNotices.lead') : undefined} actions={connected && s.can.manage ? <Actions settings={s} onConnect={(start) => setConnecting({ start })} /> : null} />
            <StaleLine query={settings} />
            {blockedByError(settings) ? <ErrorState error={settings.error} onRetry={() => void settings.refetch()} /> : null}
            {settings.isPending ? <Skeleton className="igr:h-48 igr:w-full igr:rounded-xl" /> : null}
            {s === undefined ? null : connected ? (
                <div className="igr:space-y-5">
                    <ToTeach notices={s.waiting.filter((n) => n.state === 'unread')} canManage={s.can.manage} onTeach={setTeaching} />
                    <Payments settings={s} onSteps={s.can.manage && s.boxes[0] ? () => setConnecting({ start: s.boxes[0]?.id ?? null }) : null} />
                    <Unproven notices={s.waiting.filter((n) => n.state === 'unproven')} canManage={s.can.manage} />
                    <Banks senders={s.senders} currency={s.currency} canManage={s.can.manage} />
                </div>
            ) : (
                <EmptyState
                    icon={Banknote}
                    title={t('bankNotices.intro.title')}
                    description={
                        <>
                            <span className="igr:block">{t('bankNotices.intro.body')}</span>
                            <span className="igr:mt-2 igr:block">{t('bankNotices.intro.safe')}</span>
                        </>
                    }
                    action={
                        s.can.manage && s.ready ? (
                            <Button onClick={() => setConnecting({ start: null })}>{t('bankNotices.intro.start')}</Button>
                        ) : (
                            <p className="igr:text-support igr:text-muted-foreground">{t(s.can.manage ? 'bankNotices.intro.notReady' : 'bankNotices.intro.askAdmin')}</p>
                        )
                    }
                    steps={textList(t('bankNotices.intro.steps', { returnObjects: true }))}
                />
            )}
            {connecting !== null ? (
                <ConnectDialog
                    start={connecting.start}
                    onClose={() => setConnecting(null)}
                    onTeach={(notice) => {
                        setConnecting(null);
                        setTeaching(notice);
                    }}
                />
            ) : null}
            {teaching !== null ? <TeachSheet key={teaching.id} notice={teaching} onClose={() => setTeaching(null)} /> : null}
        </div>
    );
}

/** Por qué correos llegan: ver los pasos otra vez, sumar otro o dejar de usar uno. */
function Actions({ settings: s, onConnect }: { settings: BankSettings; onConnect: (start: string | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateMailbox(workspace.id);
    return (
        <MoreMenu label={t('bankNotices.actions')}>
            {s.boxes.map((b) => (
                <DropdownMenuItem key={b.id} onSelect={() => onConnect(b.id)}>
                    <Mail aria-hidden />
                    {t('bankNotices.empty.steps')}
                    {s.boxes.length > 1 ? ` (${b.email ?? ''})` : ''}
                </DropdownMenuItem>
            ))}
            {s.ready ? (
                <DropdownMenuItem onSelect={() => onConnect(null)}>
                    <MailPlus aria-hidden />
                    {t(s.boxes.length > 0 ? 'bankNotices.manage.connect' : 'bankNotices.intro.start')}
                </DropdownMenuItem>
            ) : null}
            {s.boxes.map((b) => (
                <DropdownMenuItem
                    key={`stop-${b.id}`}
                    onSelect={() =>
                        void update.mutateAsync({ id: b.id, bank_notices: false }).then(
                            () => toast.success(t('bankNotices.manage.stopped', { email: b.email ?? '' })),
                            (e: unknown) => toast.error(errorMessage(e, t)),
                        )
                    }
                >
                    <MailX aria-hidden />
                    {t('bankNotices.manage.stop', { email: b.email ?? '' })}
                </DropdownMenuItem>
            ))}
        </MoreMenu>
    );
}

function Payments({ settings: s, onSteps }: { settings: BankSettings; onSteps: (() => void) | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const view = viewOf(params.get('ver'));
    const wanted = params.get('pago');
    const opened = useBankPayment(workspace.id, wanted);
    const list = useBankPayments(workspace.id, view, true);
    const open = useBankPayments(workspace.id, 'open', view !== 'open');
    const one = opened.data?.data ?? null;
    const rows = (list.data?.pages.flatMap((p) => p.data) ?? []).filter((p) => p.id !== one?.id);
    const waiting = (view === 'open' ? list : open).data?.pages.flatMap((p) => p.data).length;
    const none = list.data !== undefined && rows.length === 0 && one === null;
    // Todavía no llega ninguno: no hay nada que filtrar.
    const first = none && view === 'open' && s.senders.length === 0;
    const go = (next: BankView) => {
        const p = new URLSearchParams(params);
        const value = viewParam(next);
        if (value !== null) p.set('ver', value);
        else p.delete('ver');
        p.delete('pago');
        setParams(p, { replace: true });
    };
    if (first) {
        if (s.waiting.some((n) => n.state === 'unread')) return null;
        return (
            <EmptyState
                icon={Clock3}
                title={t('bankNotices.empty.first')}
                description={t('bankNotices.empty.firstHint')}
                action={
                    onSteps !== null ? (
                        <Button variant="outline" onClick={onSteps}>
                            {t('bankNotices.empty.steps')}
                        </Button>
                    ) : null
                }
            />
        );
    }
    return (
        <section aria-label={t('bankNotices.views.label')} className="igr:space-y-3">
            {one !== null ? (
                <Card className="igr:overflow-hidden" data-testid="bank-opened">
                    <CardHeading title={t('bankNotices.opened')} className="igr:pb-0 igr:sm:pb-0" />
                    <ul>
                        <PaymentRow payment={one} seesAll={s.can.see_all} />
                    </ul>
                </Card>
            ) : null}
            {wanted !== null && opened.isLoadingError ? <EmptyState size="compact" icon={Banknote} title={t('bankNotices.gone.title')} description={t('bankNotices.gone.body')} /> : null}
            <ChipGroup label={t('bankNotices.views.label')} scroll>
                {BANK_VIEWS.filter((v) => v !== 'dismissed' || s.can.see_all).map((v) => (
                    <Chip key={v} pressed={view === v} count={v === 'open' && waiting ? formatNumber(waiting, workspace.locale) : undefined} onClick={() => go(v)}>
                        {t(`bankNotices.views.${v}`)}
                    </Chip>
                ))}
            </ChipGroup>
            <StaleLine query={list} />
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {list.isPending ? <Skeleton className="igr:h-32 igr:w-full igr:rounded-xl" /> : null}
            {none ? <EmptyState size="compact" icon={Check} title={t(`bankNotices.empty.${view}`)} description={view === 'open' ? t('bankNotices.empty.openHint') : undefined} /> : null}
            {rows.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <ul className="igr:divide-y" data-testid="bank-payments">
                        {rows.map((p) => (
                            <PaymentRow key={p.id} payment={p} seesAll={s.can.see_all} />
                        ))}
                    </ul>
                </Card>
            ) : null}
            {list.hasNextPage ? (
                <div className="igr:flex igr:justify-center">
                    <Button variant="ghost" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                        {t('bankNotices.more')}
                    </Button>
                </div>
            ) : null}
        </section>
    );
}
