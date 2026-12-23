import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import type { ChannelAccount } from '../api';
import { breakersBody, breakersForm, breakersTooLong, type IceBreakersData, useIceBreakers, useSaveIceBreakers } from '../iceBreakers';

/* Preguntas sugeridas de Messenger e Instagram (0.53.0): lo que la persona ve al abrir el chat por primera vez. Se monta al abrirse. */

export default function IceBreakersDialog({ account, onClose }: { account: ChannelAccount | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useIceBreakers(workspace.id, account?.id ?? '', account !== null);
    const network = account?.channel === 'instagram' ? 'instagram' : 'messenger';

    return (
        <Dialog open={account !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('channels.iceBreakers.title', { name: account?.display_name ?? '' })}</DialogTitle>
                    <DialogDescription>{t(`channels.iceBreakers.description.${network}`)}</DialogDescription>
                </DialogHeader>
                {query.isPending ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-10" />
                        <Skeleton className="igr:h-10" />
                    </div>
                ) : blockedByError(query) || !account ? (
                    <Callout tone="danger" title={t('channels.iceBreakers.loadFailed')}>
                        {isApiError(query.error) ? query.error.message : null}
                    </Callout>
                ) : (
                    <BreakersForm key={account.id} account={account} data={query.data} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function BreakersForm({ account, data, onClose }: { account: ChannelAccount; data: IceBreakersData; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveIceBreakers(workspace.id, account.id);
    const [form, setForm] = useState<string[]>(() => breakersForm(data.questions, data.max));
    const tooLong = breakersTooLong(form, data.question_max);
    const questions = breakersBody(form);

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (tooLong.length > 0) return;
        save.mutate(questions, {
            onSuccess: () => {
                toast.success(t(questions.length > 0 ? 'channels.iceBreakers.saved' : 'channels.iceBreakers.cleared'));
                onClose();
            },
        });
    };

    return (
        <form onSubmit={submit} className="igr:space-y-4" noValidate>
            <div className="igr:space-y-3">
                {form.map((q, i) => (
                    <div key={`ib-${i}`} className="igr:space-y-1.5">
                        <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                            <Label htmlFor={`ib-${i}`}>{t('channels.iceBreakers.label', { n: i + 1 })}</Label>
                            <span className={q.trim().length > data.question_max ? 'igr:text-caption igr:text-destructive igr:tabular-nums' : 'igr:text-caption igr:text-muted-foreground igr:tabular-nums'}>
                                {q.trim().length}/{data.question_max}
                            </span>
                        </div>
                        <Input
                            id={`ib-${i}`}
                            value={q}
                            placeholder={t(`channels.iceBreakers.example${i + 1}`, { defaultValue: '' })}
                            onChange={(e) => setForm((f) => f.map((v, j) => (j === i ? e.target.value : v)))}
                        />
                        <FieldError message={tooLong.includes(i) ? t('channels.iceBreakers.tooLong', { max: data.question_max }) : undefined} />
                    </div>
                ))}
            </div>

            {questions.length > 0 ? (
                <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted igr:p-3" aria-label={t('channels.iceBreakers.preview')}>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('channels.iceBreakers.preview')}</p>
                    <div className="igr:flex igr:flex-col igr:items-center igr:gap-1.5">
                        {questions.map((q) => (
                            <span key={q} className="igr:rounded-full igr:border igr:border-border igr:bg-background igr:px-3 igr:py-1 igr:text-support">
                                {q}
                            </span>
                        ))}
                    </div>
                </div>
            ) : (
                <p className="igr:text-caption igr:text-muted-foreground">{t('channels.iceBreakers.none')}</p>
            )}

            <p className="igr:text-caption igr:text-muted-foreground">{t('channels.iceBreakers.howItWorks')}</p>

            {save.isError ? <Callout tone="danger">{isApiError(save.error) ? (save.error.fieldErrors.questions ?? save.error.message) : t('channels.iceBreakers.saveFailed')}</Callout> : null}

            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending}>
                    {t('channels.iceBreakers.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}
