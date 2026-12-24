import { CheckCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeading } from '@/components/ui/card';
import type { CampaignDetail } from '@/features/campaigns/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { ApprovalProofSheet } from './ApprovalProofSheet';
import { dayAndTime } from './status';

/** En la ficha de una campaña que ya se aprobó (0.94.0): quién y cuándo, y lo que vio exactamente. Un borrador lo dice en su aviso. */
export function ApprovalCard({ campaign: c }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const a = c.approval;
    if (!a || a.status !== 'approved' || c.status === 'draft') return null;
    return (
        <Card>
            <CardHeading
                className="igr:items-center igr:pb-0 igr:sm:pb-0"
                title={
                    <span className="igr:flex igr:items-center igr:gap-2">
                        <CheckCheck className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                        {t('approvals.proof.title')}
                    </span>
                }
                action={
                    <Button type="button" size="sm" variant="ghost" onClick={() => setOpen(true)}>
                        {t('approvals.notice.seeApproved')}
                    </Button>
                }
            />
            {/* Debajo y a todo el ancho: al lado del botón quedaba en tres renglones. */}
            <CardContent className="igr:text-support igr:text-muted-foreground">{t('approvals.notice.approvedAt', { who: a.who, when: a.answered_at ? dayAndTime(t, a.answered_at, workspace.locale, workspace.timezone) : '' })}</CardContent>
            {open ? <ApprovalProofSheet campaign={c.id} onClose={() => setOpen(false)} /> : null}
        </Card>
    );
}
