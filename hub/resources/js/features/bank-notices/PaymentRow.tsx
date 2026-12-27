import { Ban, Check, CopyX, MessageCircle, Search, TriangleAlert, Undo2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useDismissBankPayment, useReopenBankPayment, useUndoBankPayment } from './api';
import { AssignDialog } from './AssignDialog';
import { oneTouch, proposedOf } from './model';
import type { BankCandidate, BankPayment, BankPerson } from './types';
import { useConfirm } from './useConfirm';
import { useWhen, useWhy } from './useWhy';

/**
 * Un pago que avisó el banco (0.96.0): cuánto, de quién y cuándo, de qué parece ser y lo que se puede hacer. Uno claro se confirma con un toque;
 * con dos posibles se elige y nunca viene uno marcado.
 */
export function PaymentRow({ payment: p, seesAll }: { payment: BankPayment; seesAll: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = formatMoney(p.amount, p.currency ?? workspace.currency, workspace.locale);
    const when = useWhen();
    return (
        <li data-testid={`bank-${p.id}`} className="igr:grid igr:gap-x-4 igr:gap-y-2.5 igr:px-4 igr:py-3.5 igr:sm:px-5 igr:lg:grid-cols-[minmax(0,1fr)_auto] igr:lg:items-center">
            <div className="igr:min-w-0 igr:space-y-1">
                <p className="igr:text-body igr:break-words">
                    <span className="igr:font-semibold igr:tabular-nums">{money}</span> {p.payer !== null ? t('bankNotices.row.from', { payer: p.payer }) : null}
                </p>
                <p className="igr:text-caption igr:text-muted-foreground">{[p.bank, when(p.paid_at), p.reference !== null ? t('bankNotices.row.ref', { reference: p.reference }) : null].filter((x) => x !== null).join(' · ')}</p>
                {p.state === 'open' ? <Guess payment={p} /> : <Outcome payment={p} />}
                {p.state === 'open' && p.maybe_same !== null ? (
                    <Attention>
                        {t('bankNotices.row.same', { when: when(p.maybe_same.paid_at) })} {p.maybe_same.state === 'confirmed' ? t('bankNotices.row.sameDone') : null}
                    </Attention>
                ) : null}
            </div>
            {p.state === 'open' ? <OpenActions payment={p} seesAll={seesAll} /> : <DoneActions payment={p} seesAll={seesAll} money={money} />}
        </li>
    );
}

/** De qué parece ser, y por qué. */
function Guess({ payment: p }: { payment: BankPayment }) {
    const { t } = useTranslation();
    const why = useWhy(p);
    const one = proposedOf(p);
    if (p.candidates.length === 0) return <p className="igr:text-support igr:text-muted-foreground">{t('bankNotices.row.none')}</p>;
    const only = one ?? (p.candidates.length === 1 ? p.candidates[0] : undefined);
    if (only !== undefined) {
        return (
            <div className="igr:space-y-0.5">
                <p className="igr:text-support igr:break-words">
                    {one !== null ? t('bankNotices.row.one') : t('bankNotices.row.several', { count: 1 })} <Target candidate={only} />
                </p>
                <p className="igr:text-caption igr:text-muted-foreground">{why(only).join(' · ')}</p>
                {only.blocked !== null ? <Attention>{only.blocked}</Attention> : null}
            </div>
        );
    }
    return (
        <div className="igr:space-y-1 igr:text-support">
            <p>{t('bankNotices.row.several', { count: p.candidates.length })}</p>
            <ul className="igr:list-disc igr:space-y-1 igr:pl-5 igr:marker:text-muted-foreground">
                {p.candidates.slice(0, 3).map((c) => (
                    <li key={`${c.kind}-${c.id}`} className="igr:break-words">
                        <Target candidate={c} />
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{why(c).join(' · ')}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Target({ candidate: c }: { candidate: Pick<BankCandidate, 'kind' | 'label' | 'contact'> }) {
    const { t } = useTranslation();
    if (c.kind === 'contact' && c.contact?.name) return <Person person={c.contact} />;
    return (
        <>
            <span className="igr:font-medium">{c.label}</span>
            {c.contact?.name ? (
                <>
                    {' '}
                    {t('bankNotices.row.ofWho')} <Person person={c.contact} />
                </>
            ) : null}
        </>
    );
}

function Person({ person }: { person: BankPerson }) {
    const { workspace } = useWorkspace();
    return person.can_open ? (
        <Link to={`/w/${workspace.id}/contactos/${person.id}`} className="igr:font-medium igr:underline-offset-4 igr:hover:underline">
            {person.name}
        </Link>
    ) : (
        <span className="igr:font-medium">{person.name}</span>
    );
}

/** En qué quedó y quién lo dijo. */
function Outcome({ payment: p }: { payment: BankPayment }) {
    const { t } = useTranslation();
    const date = useWhen();
    const when = p.resolved_at !== null ? date(p.resolved_at) : '';
    return (
        <>
            <p className="igr:text-support igr:break-words">
                {p.target !== null ? (
                    <>
                        {t(`bankNotices.outcome.${p.outcome ?? 'paid'}`)} <Target candidate={{ kind: p.target.kind, label: p.target.label ?? '', contact: p.target.contact }} />
                    </>
                ) : p.reason !== null ? (
                    t(`bankNotices.row.reason.${p.reason}`)
                ) : null}
            </p>
            <p className="igr:text-caption igr:text-muted-foreground">
                {p.state === 'confirmed' ? t(p.auto ? 'bankNotices.row.auto' : p.by !== null ? 'bankNotices.row.by' : 'bankNotices.row.byTeam', { name: p.by ?? '', when }) : [p.by, when].filter((x) => x !== null).join(' · ')}
            </p>
        </>
    );
}

function OpenActions({ payment: p, seesAll }: { payment: BankPayment; seesAll: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [assigning, setAssigning] = useState<{ start: BankCandidate | null; tell: boolean } | null>(null);
    const confirm = useConfirm();
    const dismiss = useDismissBankPayment(workspace.id);
    const one = proposedOf(p);
    const quick = oneTouch(p);
    // La tienda no lo puede dar por pagado desde aquí: ya se dice por qué, y queda decir que es de otro.
    const stuck = one !== null && one.blocked !== null;
    const chat = one?.contact?.conversation_id ?? null;
    const leave = (reason: 'not_sale' | 'repeated') =>
        dismiss.mutate({ payment: p.id, reason }, { onSuccess: () => toast.success(t('bankNotices.done.dismissed')), onError: (e) => toast.error(errorMessage(e, t)) });
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1 igr:sm:gap-1.5 igr:lg:justify-end">
            {quick !== null ? (
                <>
                    <Button size="sm" variant="soft" loading={confirm.pending} onClick={() => confirm.run(p, quick)}>
                        <Check aria-hidden />
                        {t('bankNotices.row.confirm')}
                    </Button>
                    {quick.message !== null ? (
                        <Button size="sm" variant="ghost" onClick={() => setAssigning({ start: quick, tell: true })}>
                            <MessageCircle aria-hidden />
                            {t('bankNotices.row.confirmTell')}
                        </Button>
                    ) : null}
                </>
            ) : (
                <>
                    {p.maybe_same !== null && seesAll ? (
                        <Button size="sm" variant="soft" loading={dismiss.isPending} onClick={() => leave('repeated')}>
                            <CopyX aria-hidden />
                            {t('bankNotices.row.isSame')}
                        </Button>
                    ) : null}
                    <Button size="sm" variant={stuck || (p.maybe_same !== null && seesAll) ? 'ghost' : 'soft'} onClick={() => setAssigning({ start: stuck ? null : one, tell: false })}>
                        {stuck || p.candidates.length === 0 ? <Search aria-hidden /> : <Check aria-hidden />}
                        {t(`bankNotices.row.${stuck ? 'other' : one !== null || p.candidates.length === 1 ? 'review' : p.candidates.length > 0 ? 'pick' : 'search'}`)}
                    </Button>
                </>
            )}
            {one !== null || seesAll ? (
                <MoreMenu label={t('bankNotices.actions')} size="sm" className="igr:border-transparent igr:bg-transparent igr:shadow-none">
                    {one !== null && !stuck ? (
                        <DropdownMenuItem onSelect={() => setAssigning({ start: null, tell: false })}>
                            <Search aria-hidden />
                            {t('bankNotices.row.other')}
                        </DropdownMenuItem>
                    ) : null}
                    {chat !== null ? (
                        <DropdownMenuItem asChild>
                            <Link to={`/w/${workspace.id}/bandeja/${chat}`}>
                                <MessageCircle aria-hidden />
                                {t('bankNotices.row.chat')}
                            </Link>
                        </DropdownMenuItem>
                    ) : null}
                    {seesAll ? (
                        <DropdownMenuItem onSelect={() => leave('not_sale')}>
                            <Ban aria-hidden />
                            {t('bankNotices.row.notSale')}
                        </DropdownMenuItem>
                    ) : null}
                </MoreMenu>
            ) : null}
            {assigning !== null ? <AssignDialog payment={p} start={assigning.start} tell={assigning.tell} onClose={() => setAssigning(null)} /> : null}
        </div>
    );
}

function DoneActions({ payment: p, seesAll, money }: { payment: BankPayment; seesAll: boolean; money: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [undoing, setUndoing] = useState(false);
    const undo = useUndoBankPayment(workspace.id);
    const reopen = useReopenBankPayment(workspace.id);
    const failed = (e: unknown) => toast.error(errorMessage(e, t));
    if (p.state === 'dismissed') {
        return seesAll ? (
            <div className="igr:-ml-2.5 igr:lg:ml-0">
                <Button size="sm" variant="ghost" loading={reopen.isPending} onClick={() => reopen.mutate({ payment: p.id }, { onSuccess: () => toast.success(t('bankNotices.done.reopened')), onError: failed })}>
                    <Undo2 aria-hidden />
                    {t('bankNotices.row.reopen')}
                </Button>
            </div>
        ) : null;
    }
    if (!p.can_undo) return null;
    return (
        <div className="igr:-ml-2.5 igr:lg:ml-0">
            <Button size="sm" variant="ghost" onClick={() => setUndoing(true)}>
                <Undo2 aria-hidden />
                {t('bankNotices.row.undo')}
            </Button>
            <ConfirmDialog
                open={undoing}
                onOpenChange={setUndoing}
                title={t('bankNotices.undo.title', { amount: money })}
                description={t('bankNotices.undo.body', { label: (p.target?.kind === 'contact' ? p.target.contact?.name : null) ?? p.target?.label ?? '' })}
                confirmLabel={t('bankNotices.undo.confirm')}
                loading={undo.isPending}
                onConfirm={() =>
                    undo.mutate(
                        { payment: p.id },
                        {
                            onSuccess: () => {
                                setUndoing(false);
                                toast.success(t('bankNotices.done.undone'));
                            },
                            onError: failed,
                        },
                    )
                }
            >
                {p.stays !== null || p.auto ? (
                    <div className="igr:space-y-2">
                        {p.stays !== null ? <Attention>{t(`bankNotices.undo.${p.stays}`)}</Attention> : null}
                        {p.auto ? <Attention>{t('bankNotices.undo.auto')}</Attention> : null}
                    </div>
                ) : null}
            </ConfirmDialog>
        </div>
    );
}

export function Attention({ children }: { children: ReactNode }) {
    return (
        <p className="igr:flex igr:max-w-prose igr:gap-2 igr:text-support">
            <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0">{children}</span>
        </p>
    );
}
