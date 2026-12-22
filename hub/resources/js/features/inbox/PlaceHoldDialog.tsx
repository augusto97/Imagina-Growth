import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { SlotPicker } from '@/features/agenda/SlotPicker';
import type { BookingHold } from '@/features/agenda/types';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { dayKey } from './lib';
import type { ConversationDetail } from './types';

/** «Elegir yo» (0.79.0): la hora de una cita que ya se pagó, con los mismos horarios de la agenda. */
export function PlaceHoldDialog({ c, hold, name, open, onOpenChange }: { c: ConversationDetail; hold: BookingHold; name: string; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { place } = useChatTaskActions(workspace.id, c.id);
    const [chosen, setChosen] = useState<{ start: string; staff: string | null; other: boolean }>({ start: '', staff: null, other: false });
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-sm:p-4">
                <DialogHeader>
                    <DialogTitle>{t('chatActions.hold.placeTitle')}</DialogTitle>
                    <DialogDescription>{t('chatActions.hold.placeHelp', { name, service: hold.service?.name ?? '' })}</DialogDescription>
                </DialogHeader>
                <SlotPicker
                    ws={workspace.id}
                    serviceId={hold.service?.id ?? ''}
                    staffId=""
                    tz={workspace.timezone}
                    today={dayKey(new Date().toISOString(), workspace.timezone)}
                    value={chosen.start}
                    onChange={(start, staff, other) => setChosen({ start, staff, other })}
                />
                {place.isError ? (
                    <Callout tone="danger" className="igr:mt-3">
                        {errorMessage(place.error, t)}
                    </Callout>
                ) : null}
                <DialogFooter>
                    <Button
                        type="button"
                        disabled={chosen.start === ''}
                        loading={place.isPending}
                        onClick={() =>
                            place.mutate(
                                { holdId: hold.id, start: chosen.start, staff_id: chosen.staff, ...(chosen.other ? { other_time: true } : {}) },
                                {
                                    onSuccess: () => {
                                        toast.success(t('chatActions.hold.placed'));
                                        onOpenChange(false);
                                    },
                                },
                            )
                        }
                    >
                        {t('chatActions.hold.placeSubmit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
