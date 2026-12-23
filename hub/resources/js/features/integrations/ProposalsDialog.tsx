import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SkeletonText } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { PROPOSAL_STEPS, type ProposalsOverview, type ProposalStep, useProposalsActions, useProposalsConnection } from './api';

/**
 * Conectar Imagina Proposals (0.80.0): la dirección que se pega en Proposals, la clave que Proposals devuelve y a qué
 * etapa pasa el lead cuando el cliente ve, firma o paga la propuesta. Sin elegir etapa, solo queda anotado.
 */
export function ProposalsDialog({ ws, onClose }: { ws: string; onClose: () => void }) {
    const { t } = useTranslation();
    const query = useProposalsConnection(ws);
    const { start } = useProposalsActions(ws);
    const data = query.data;
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('integrations.proposals.title')}</DialogTitle>
                    <DialogDescription>{t('integrations.proposals.intro')}</DialogDescription>
                </DialogHeader>
                {!data ? (
                    blockedByError(query) ? <FieldError message={errorMessage(query.error, t)} /> : <SkeletonText />
                ) : data.connection === null ? (
                    <>
                        <FieldError message={start.error ? errorMessage(start.error, t) : undefined} />
                        <DialogFooter>
                            <Button variant="ghost" onClick={onClose}>
                                {t('integrations.cancel')}
                            </Button>
                            <Button onClick={() => start.mutate()} loading={start.isPending}>
                                {t('integrations.proposals.start')}
                            </Button>
                        </DialogFooter>
                    </>
                ) : (
                    <ProposalsForm key={data.connection.url} ws={ws} data={data} connection={data.connection} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function ProposalsForm({ ws, data, connection, onClose }: { ws: string; data: ProposalsOverview; connection: NonNullable<ProposalsOverview['connection']>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { save, leave } = useProposalsActions(ws);
    const [secret, setSecret] = useState('');
    const [stages, setStages] = useState<Partial<Record<ProposalStep, string>>>(connection.stages);
    const [leaving, setLeaving] = useState(false);
    const missing = !connection.ready && secret.trim() === '';
    return (
        <>
            <form
                id="proposals-form"
                className="igr:space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (missing) return;
                    save.mutate(
                        { secret: secret.trim() || undefined, stages },
                        {
                            onSuccess: () => {
                                toast.success(t('integrations.proposals.saved'));
                                onClose();
                            },
                        },
                    );
                }}
            >
                <CopyField label={t('integrations.proposals.url')} value={connection.url} hint={t('integrations.proposals.urlHint')} mono />
                <div className="igr:space-y-1.5">
                    <Label htmlFor="proposals-secret">{t('integrations.proposals.secret')}</Label>
                    <Input
                        id="proposals-secret"
                        type="password"
                        autoComplete="off"
                        value={secret}
                        onChange={(e) => setSecret(e.target.value)}
                        placeholder={connection.ready ? t('integrations.proposals.secretSaved') : ''}
                    />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('integrations.proposals.secretHint')}</p>
                </div>
                <fieldset className="igr:space-y-2">
                    <legend className="igr:text-support igr:font-medium">{t('integrations.proposals.stages')}</legend>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('integrations.proposals.stagesHint')}</p>
                    {PROPOSAL_STEPS.map((step) => (
                        <div key={step} className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <Label htmlFor={`proposals-${step}`} className="igr:w-40 igr:shrink-0 igr:font-normal">
                                {t(`integrations.proposals.step.${step}`)}
                            </Label>
                            <Select
                                id={`proposals-${step}`}
                                className="igr:min-w-40 igr:flex-1"
                                value={stages[step] ?? ''}
                                onChange={(e) => setStages((s) => ({ ...s, [step]: e.target.value || undefined }))}
                            >
                                <option value="">{t('integrations.proposals.onlyNote')}</option>
                                {data.stages.map((s) => (
                                    <option key={s.key} value={s.key}>
                                        {t('integrations.proposals.moveTo', { stage: s.label })}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    ))}
                </fieldset>
                {connection.last_event_at && (
                    <p className="igr:rounded-md igr:bg-muted/60 igr:px-2.5 igr:py-2 igr:text-caption igr:text-muted-foreground">
                        {t('integrations.proposals.last', { when: formatRelative(connection.last_event_at, workspace.locale) })}{' '}
                        {t(`integrations.proposals.result.${connection.last_result ?? 'noted'}`)}
                    </p>
                )}
                <FieldError message={save.error ? errorMessage(save.error, t) : undefined} />
            </form>
            <DialogFooter>
                <Button variant="ghost" className="igr:sm:mr-auto" onClick={() => setLeaving(true)}>
                    {t('integrations.ecosystem.disconnect')}
                </Button>
                <Button variant="ghost" onClick={onClose}>
                    {t('integrations.cancel')}
                </Button>
                <Button type="submit" form="proposals-form" loading={save.isPending} disabled={missing}>
                    {t('integrations.proposals.save')}
                </Button>
            </DialogFooter>
            <ConfirmDialog
                open={leaving}
                onOpenChange={setLeaving}
                tone="danger"
                title={t('integrations.ecosystem.disconnectTitle', { name: 'Imagina Proposals' })}
                description={t('integrations.proposals.leaveBody')}
                confirmLabel={t('integrations.ecosystem.disconnect')}
                loading={leave.isPending}
                onConfirm={() => leave.mutate(undefined, { onSuccess: onClose, onError: (e) => toast.error(errorMessage(e, t)) })}
            />
        </>
    );
}
