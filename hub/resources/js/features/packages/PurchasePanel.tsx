import { CalendarClock, CalendarDays, CalendarPlus, NotebookPen, Plus, Receipt, Undo2, UserRound } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { localDate, statusTone } from '@/features/agenda/model';
import type { AppointmentStatus } from '@/features/agenda/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { usePurchase } from './api';
import { expiryText, leftText, linkWorks, movementText, paidText, purchaseBadge } from './logic';
import { PurchaseDialogs, type PurchaseStep } from './PurchaseDialogs';
import type { PurchaseDetail } from './types';

/**
 * Un paquete que compró alguien (0.83.0, docs/diseno/paquetes-sesiones.md §5): cuánto queda, hasta cuándo, sus citas y la historia de
 * cada sesión. Quien administra la agenda ajusta sesiones, cambia el vencimiento, devuelve una sesión o el paquete.
 */
export function PurchasePanel({ id, onClose }: { id: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const purchase = usePurchase(workspace.id, id);
    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" aria-describedby={undefined} className="igr:sm:max-w-lg">
                {blockedByError(purchase) || purchase.data === undefined ? (
                    <>
                        <SheetHeader>
                            <SheetTitle>{t('packages.detail.loading')}</SheetTitle>
                        </SheetHeader>
                        <SheetBody>{blockedByError(purchase) ? <ErrorState error={purchase.error} onRetry={() => void purchase.refetch()} /> : <Skeleton className="igr:h-80" />}</SheetBody>
                    </>
                ) : (
                    <Detail purchase={purchase.data} />
                )}
            </SheetContent>
        </Sheet>
    );
}

function Detail({ purchase: p }: { purchase: PurchaseDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canBook = useCan('useLeads');
    const [step, setStep] = useState<PurchaseStep>(null);
    const [now] = useState(() => Date.now());
    const base = `/w/${workspace.id}`;
    const money = (v: string | null) => formatMoney(v, p.currency, workspace.locale);
    const badge = purchaseBadge(p);
    const name = p.contact?.name ?? p.contact?.phone ?? p.contact?.email ?? t('packages.someone');
    const expiry = expiryText(p, workspace, t);
    const bookable = p.services.find((s) => s.active);
    const open = p.status === 'active' || p.status === 'used' || p.status === 'expired';
    const figures = [
        { key: 'total', value: p.total },
        { key: 'used', value: p.used },
        { key: 'available', value: p.available },
        ...(p.lost > 0 ? [{ key: 'lost', value: p.lost }] : []),
    ];

    return (
        <>
            <SheetHeader className="igr:gap-1.5">
                <SheetTitle className="igr:break-words">{p.name}</SheetTitle>
                <SheetDescription>
                    {p.contact ? (
                        <Link to={`${base}/contactos/${p.contact.id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                            {name}
                        </Link>
                    ) : (
                        name
                    )}
                </SheetDescription>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    <Badge variant={badge.tone}>{t(`packages.status.${badge.key}`)}</Badge>
                    {p.status === 'active' ? <Badge variant="outline">{leftText(p, t)}</Badge> : null}
                </div>
            </SheetHeader>
            <SheetBody className="igr:space-y-5">
                {p.status === 'pending' ? (
                    <div className="igr:space-y-3">
                        <Callout tone="info">{t(linkWorks(p, now) ? 'packages.detail.pending' : 'packages.detail.pendingOver')}</Callout>
                        {linkWorks(p, now) && p.link?.url ? (
                            <CopyField
                                label={t('packages.detail.link')}
                                value={p.link.url}
                                hint={p.link.expires_at !== null ? t('packages.detail.linkUntil', { when: formatDateTime(p.link.expires_at, workspace.locale, workspace.timezone) }) : undefined}
                            />
                        ) : null}
                    </div>
                ) : (
                    <dl className="igr:grid igr:grid-cols-[repeat(auto-fit,minmax(5rem,1fr))] igr:gap-2" data-testid="purchase-figures">
                        {figures.map((f) => (
                            <div key={f.key} className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2">
                                <dt className="igr:text-caption igr:text-muted-foreground">{t(`packages.detail.${f.key}`)}</dt>
                                <dd className="igr:text-section igr:font-semibold igr:tabular-nums">{f.value}</dd>
                            </div>
                        ))}
                    </dl>
                )}
                {p.refunded !== null ? (
                    <Callout tone="neutral">
                        {Number(p.refunded.amount ?? 0) > 0
                            ? t('packages.detail.refundedOn', { amount: money(p.refunded.amount), date: formatDate(p.refunded.at, workspace.locale, workspace.timezone) })
                            : t('packages.detail.refundedZero', { date: formatDate(p.refunded.at, workspace.locale, workspace.timezone) })}
                    </Callout>
                ) : null}

                <dl className="igr:space-y-2.5 igr:text-support" aria-label={t('packages.detail.facts')}>
                    {expiry !== null ? (
                        <Fact icon={CalendarClock} label={t('packages.detail.expiry')}>
                            {expiry}
                        </Fact>
                    ) : null}
                    {p.services.length > 0 ? (
                        <Fact icon={CalendarDays} label={t('packages.detail.servicesLabel')}>
                            {t('packages.detail.servicesLabel')}: {p.services.map((s) => s.name).join(', ')}
                        </Fact>
                    ) : null}
                    {p.status !== 'pending' ? (
                        <Fact icon={Receipt} label={t('packages.detail.paid')}>
                            {paidText(p, workspace, t)}
                            {p.counts ? null : <span className="igr:block igr:text-muted-foreground">{t('packages.detail.notCounted')}</span>}
                        </Fact>
                    ) : null}
                    <Fact icon={Undo2} label={t('packages.detail.returnRule')}>
                        {p.return_hours === null ? t('packages.detail.returnNever') : p.return_hours === 0 ? t('packages.detail.returnAlways') : t('packages.detail.returnHours', { count: p.return_hours })}
                    </Fact>
                    {p.sold_by !== null ? (
                        <Fact icon={UserRound} label={t('packages.detail.seller')}>
                            {t(p.manual ? 'packages.detail.registered' : 'packages.detail.seller')}: {p.sold_by}
                        </Fact>
                    ) : null}
                    {p.note !== null ? (
                        <Fact icon={NotebookPen} label={t('packages.detail.note')}>
                            <span className="igr:break-words igr:whitespace-pre-line">{p.note}</span>
                        </Fact>
                    ) : null}
                </dl>

                {p.status !== 'pending' ? (
                    <section aria-label={t('packages.detail.appointments')}>
                        <h3 className="igr:mb-2 igr:text-support igr:font-semibold">{t('packages.detail.appointments')}</h3>
                        {p.appointments.length === 0 ? (
                            <p className="igr:text-support igr:text-muted-foreground">{t('packages.detail.noAppointments')}</p>
                        ) : (
                            <ul className="igr:divide-y igr:rounded-lg igr:border">
                                {p.appointments.map((a) => (
                                    <li key={a.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5 igr:px-3 igr:py-2.5 igr:text-support">
                                        <div className="igr:min-w-0 igr:flex-1 igr:basis-40">
                                            <Link to={`${base}/agenda?fecha=${localDate(a.starts_at, workspace.timezone)}&cita=${a.id}`} className="igr:font-medium igr:tabular-nums igr:hover:underline" aria-label={`${t('packages.detail.openAppointment')}: ${formatDateTime(a.starts_at, workspace.locale, workspace.timezone)}`}>
                                                {formatDateTime(a.starts_at, workspace.locale, workspace.timezone)}
                                            </Link>
                                            <p className="igr:text-caption igr:text-muted-foreground">
                                                {[a.service, a.spent ? (a.returnable ? t('packages.detail.sessionLost') : null) : t('packages.detail.sessionBack')].filter(Boolean).join(' · ')}
                                            </p>
                                        </div>
                                        <Badge variant={statusTone(a.status as AppointmentStatus)}>{t(`agenda.status.${a.status}`)}</Badge>
                                        {a.returnable && p.can_manage ? (
                                            <Button size="sm" variant="outline" onClick={() => setStep({ giveBack: a.id })}>
                                                <Undo2 aria-hidden />
                                                {t('packages.detail.giveBack')}
                                            </Button>
                                        ) : null}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                ) : null}

                {p.movements.length > 0 ? (
                    <section aria-label={t('packages.detail.history')}>
                        <h3 className="igr:mb-2 igr:text-support igr:font-semibold">{t('packages.detail.history')}</h3>
                        <ol className="igr:space-y-2.5">
                            {p.movements.map((m) => (
                                <li key={m.id} className="igr:text-support">
                                    <p>{movementText(m, workspace, t)}</p>
                                    {m.reason !== null ? <p className="igr:break-words igr:text-muted-foreground">{m.reason}</p> : null}
                                    <p className="igr:text-caption igr:text-muted-foreground">{[formatDateTime(m.at, workspace.locale, workspace.timezone), m.by].filter(Boolean).join(' · ')}</p>
                                </li>
                            ))}
                        </ol>
                    </section>
                ) : null}
            </SheetBody>
            {(p.can_manage && open) || (canBook && p.status === 'active' && p.contact) ? (
                <SheetFooter className="igr:justify-start">
                    {canBook && p.status === 'active' && p.contact ? (
                        <Button asChild>
                            <Link to={`${base}/agenda?nueva=${p.contact.id}${bookable !== undefined ? `&servicio=${bookable.id}` : ''}`}>
                                <CalendarPlus aria-hidden />
                                {t('packages.detail.book')}
                            </Link>
                        </Button>
                    ) : null}
                    {p.can_manage && open ? (
                        <>
                            {/* A uno vencido primero se le cambia la fecha: así recupera las que había perdido. */}
                            {p.status !== 'expired' ? (
                                <Button variant="outline" onClick={() => setStep('adjust')}>
                                    <Plus aria-hidden />
                                    {t('packages.detail.adjust')}
                                </Button>
                            ) : null}
                            <Button variant="outline" onClick={() => setStep('expiry')}>
                                <CalendarClock aria-hidden />
                                {t('packages.detail.moveExpiry')}
                            </Button>
                            <Button variant="ghost" className="igr:text-destructive igr:hover:text-destructive" onClick={() => setStep('refund')}>
                                <Undo2 aria-hidden />
                                {t('packages.detail.refund')}
                            </Button>
                        </>
                    ) : null}
                </SheetFooter>
            ) : null}
            <PurchaseDialogs purchase={p} step={step} onClose={() => setStep(null)} />
        </>
    );
}

function Fact({ icon: Icon, label, children }: { icon: typeof Receipt; label: string; children: ReactNode }) {
    return (
        <div className="igr:flex igr:gap-3">
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <dt className="igr:sr-only">{label}</dt>
            <dd className="igr:min-w-0 igr:flex-1">{children}</dd>
        </div>
    );
}
