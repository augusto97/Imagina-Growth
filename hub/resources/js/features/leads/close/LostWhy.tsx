import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { ApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import type { LeadRow } from '../types';
import { useChangeLostReason, useLostReasons } from './api';
import { type LostAnswer, lostLine } from './lost';
import { LostReasonField } from './LostReasonField';

/** Por qué se perdió, en la ficha de uno que ya está perdido, con «Cambiar» (0.92.0). */
export function LostWhy({ lead }: { lead: Pick<LeadRow, 'id' | 'lost_label' | 'lost_reason' | 'lost_reason_key'> }) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState(false);
    const why = lostLine(lead);
    return (
        <div className="igr:flex igr:items-start igr:gap-3 igr:text-support">
            <p className="igr:min-w-0 igr:flex-1">
                <span className="igr:text-muted-foreground">{t('leadClose.lost.why')}</span> <span className={why === null ? 'igr:text-muted-foreground' : 'igr:font-medium'}>{why ?? t('leadClose.lost.unknown')}</span>
            </p>
            <Button type="button" variant="outline" size="sm" className="igr:-my-1" onClick={() => setEditing(true)} aria-haspopup="dialog" aria-label={t('leadClose.lost.editTitle')}>
                {t(why === null ? 'leadClose.lost.say' : 'leadClose.lost.edit')}
            </Button>
            {editing ? <EditReason lead={lead} onClose={() => setEditing(false)} /> : null}
        </div>
    );
}

function EditReason({ lead, onClose }: { lead: Pick<LeadRow, 'id' | 'lost_reason' | 'lost_reason_key'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useChangeLostReason(workspace.id);
    const list = useLostReasons(workspace.id);
    const [value, setValue] = useState<LostAnswer>({ key: lead.lost_reason_key ?? null, detail: lead.lost_reason ?? '' });
    const problem = change.error instanceof ApiError ? change.error.fieldErrors.lost_reason_key : undefined;
    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        change.mutate(
                            { id: lead.id, lost_reason_key: value.key, lost_reason: value.detail.trim() || null },
                            {
                                onSuccess: () => {
                                    toast.success(t('leadClose.lost.changed'));
                                    onClose();
                                },
                            },
                        );
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('leadClose.lost.editTitle')}</DialogTitle>
                        <DialogDescription>{t(list.data?.on ? 'leadClose.lost.editHelp' : 'leadClose.lost.editHelpText')}</DialogDescription>
                    </DialogHeader>
                    <LostReasonField value={value} onChange={setValue} error={problem} autoFocus />
                    <FieldError message={change.isError && problem === undefined ? errorMessage(change.error, t) : undefined} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={change.isPending}>
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
