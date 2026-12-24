import { Clock } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import type { CampaignDetail } from '@/features/campaigns/types';
import type { WizardStep } from '@/features/campaigns/wizard';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useApprovalActions } from './api';
import { ApprovalProofSheet } from './ApprovalProofSheet';
import { AskApprovalDialog } from './AskApprovalDialog';
import { SendAgainDialog } from './SendAgainDialog';
import { approvalLine, dayAndTime, stillAsked } from './status';
import type { CampaignApproval } from './types';

/**
 * Cómo va la aprobación (0.94.0), arriba del asistente y en la ficha de un borrador. En los pasos en que se cambia la campaña dice en qué
 * afecta; en la revisión y en la ficha (`step` sin poner), en qué va y qué se puede hacer. Con la campaña en camino no sale: manda su estado.
 */
export function ApprovalNotice({ campaign: c, canManage, step, className }: { campaign: CampaignDetail; canManage: boolean; step?: WizardStep; className?: string }) {
    const { t } = useTranslation();
    const a = c.approval ?? null;
    const full = step === undefined || step === 'review';
    if (c.status !== 'draft') return null;
    if (a === null) {
        // La regla del negocio: quién la aprueba lo dice el servidor.
        return full && c.approval_need === 'ask' && c.approval_why ? (
            <Callout tone="info" className={className} title={t('approvals.notice.required')}>
                {c.approval_why}
            </Callout>
        ) : null;
    }
    if (full) return <State campaign={c} approval={a} canManage={canManage} inWizard={step !== undefined} className={className} />;
    if (a.status === 'changes') {
        return (
            <Callout tone="warning" className={className} title={t('approvals.line.changes', { who: a.who })}>
                <Comment text={a.comment} />
            </Callout>
        );
    }
    if (a.status === 'expired' && step === 'schedule') {
        return (
            <Callout tone="warning" className={className} title={approvalLine(t, c)?.text}>
                {t('approvals.notice.expired')}
            </Callout>
        );
    }
    return a.status === 'waiting' || a.status === 'approved' ? (
        <Callout tone="info" className={className}>
            {t(`approvals.notice.${a.status === 'waiting' ? 'editWaiting' : 'editApproved'}`, { who: a.who })}
        </Callout>
    ) : null;
}

/** Lo que pidió cambiar, con sus palabras. */
export function Comment({ text }: { text: string | null }) {
    return text ? <span className="igr:block igr:break-words igr:whitespace-pre-line igr:text-foreground">«{text}»</span> : null;
}

type Open = 'again' | 'other' | 'remove' | 'proof' | null;

function State({ campaign: c, approval: a, canManage, inWizard, className }: { campaign: CampaignDetail; approval: CampaignApproval; canManage: boolean; inWizard: boolean; className: string | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState<Open>(null);
    const { cancel } = useApprovalActions(workspace.id);
    const line = approvalLine(t, c);
    const base = `/w/${workspace.id}`;
    const at = (iso: string | null) => (iso === null ? '' : dayAndTime(t, iso, workspace.locale, workspace.timezone));
    const close = () => setOpen(null);
    const waiting = a.status === 'waiting';
    const answers = waiting && c.approval_need === 'sign' && a.request !== null;
    const removable = canManage && stillAsked(a);
    // La que aprobó y después cambió también se puede volver a ver.
    const sent = t(`approvals.notice.${a.status !== 'changes' && a.answered_at !== null ? 'seeApproved' : 'seeSent'}`);

    return (
        <>
            <Callout
                tone={line?.tone ?? 'info'}
                icon={waiting ? Clock : undefined}
                className={className}
                title={a.status === 'approved' && a.outcome !== 'held' ? t('approvals.notice.approvedAt', { who: a.who, when: at(a.answered_at) }) : a.status === 'outdated' ? t('approvals.notice.outdated') : line?.text}
                action={
                    <>
                        {answers ? (
                            <Button asChild size="sm">
                                <Link to={`${base}/aprobar/${a.request ?? ''}`}>{t('approvals.notice.answer')}</Link>
                            </Button>
                        ) : waiting && canManage ? (
                            <Button type="button" size="sm" variant="outline" onClick={() => setOpen('again')}>
                                {t('approvals.notice.again')}
                            </Button>
                        ) : a.status === 'expired' && canManage && c.send_mode !== 'now' ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`${base}/campanas/${c.id}/editar?paso=schedule`}>{t('approvals.notice.otherDate')}</Link>
                            </Button>
                        ) : !inWizard && canManage ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`${base}/campanas/${c.id}/editar?paso=review`}>{t('approvals.notice.review')}</Link>
                            </Button>
                        ) : null}
                        {removable ? (
                            <MoreMenu size="sm" label={t('approvals.notice.more')}>
                                <DropdownMenuItem onSelect={() => setOpen('proof')}>{sent}</DropdownMenuItem>
                                {answers ? <DropdownMenuItem onSelect={() => setOpen('again')}>{t('approvals.notice.again')}</DropdownMenuItem> : null}
                                {waiting ? <DropdownMenuItem onSelect={() => setOpen('other')}>{t('approvals.notice.other')}</DropdownMenuItem> : null}
                                <DropdownMenuItem onSelect={() => setOpen('remove')}>{t(`approvals.notice.${waiting ? 'cancel' : 'remove'}`)}</DropdownMenuItem>
                            </MoreMenu>
                        ) : (
                            <Button type="button" size="sm" variant="ghost" onClick={() => setOpen('proof')}>
                                {sent}
                            </Button>
                        )}
                    </>
                }
            >
                {waiting ? (
                    <>
                        {a.due_at ? <span>{t('approvals.notice.until', { when: at(a.due_at) })} </span> : null}
                        <span>{t(`approvals.notice.${a.on_approve === 'notify' ? 'thenNotify' : c.send_mode === 'now' ? 'thenNow' : 'thenSend'}`)}</span>
                    </>
                ) : a.status === 'changes' ? (
                    <Comment text={a.comment} />
                ) : a.status === 'approved' ? (
                    (a.outcome_note ?? t(`approvals.notice.${a.outcome === null ? 'settling' : 'ready'}`))
                ) : a.status === 'expired' ? (
                    t(`approvals.notice.${c.send_mode === 'now' ? 'unanswered' : 'expired'}`)
                ) : (
                    a.message
                )}
            </Callout>
            {open === 'again' && a.request ? <SendAgainDialog request={a.request} who={a.who} onClose={close} /> : null}
            {open === 'other' ? <AskApprovalDialog campaigns={[c.id]} changingFrom={a.who} onClose={close} /> : null}
            {open === 'proof' ? <ApprovalProofSheet campaign={c.id} onClose={close} /> : null}
            <ConfirmDialog
                open={open === 'remove'}
                onOpenChange={(o) => !o && close()}
                title={t(`approvals.notice.${waiting ? 'cancelTitle' : 'removeTitle'}`)}
                description={t(`approvals.notice.${waiting ? 'cancelHelp' : 'removeHelp'}`, { who: a.who })}
                confirmLabel={t(`approvals.notice.${waiting ? 'cancel' : 'remove'}`)}
                loading={cancel.isPending}
                onConfirm={() => cancel.mutate({ id: a.request ?? '', campaign: c.id }, { onSuccess: close, onError: (e) => toast.error(errorMessage(e, t)) })}
            />
        </>
    );
}
