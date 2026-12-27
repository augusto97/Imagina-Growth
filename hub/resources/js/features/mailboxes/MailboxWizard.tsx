import { type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Stepper } from '@/components/ui/checklist';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { type Mailbox, type Mailboxes, useConnectMailbox, useMailboxes, useMailboxLive } from './api';
import { ForwardSteps } from './ForwardSteps';
import { type MailboxDraft, MailboxFields, nameOf, useMailPlace } from './MailboxFields';
import { hasAdmin, type MailPart, mailOutcome, outcomeWorks, parseTarget } from './model';
import { WaitForMail } from './WaitForMail';

const STEPS = ['address', 'forward', 'test'] as const;
export type WizardStep = (typeof STEPS)[number];

/** Lo que el error dice y no es de un campo: el plan, el tope, sin conexión. */
export function generalError(error: unknown, fields: readonly string[]): string | undefined {
    if (error === null || error === undefined) return undefined;
    if (!isApiError(error)) return error instanceof Error ? error.message : undefined;
    return fields.some((f) => error.fieldErrors[f] !== undefined) ? undefined : error.message;
}

/**
 * «Recibir correos aquí» (0.96.0, docs/diseno/correo-que-entra.md §2), en tres pasos: cuál es el correo, reenviarlo y mandarse uno para ver
 * que funciona. `start` retoma una dirección que ya se creó: se puede cerrar en cualquier momento y seguir después desde la tarjeta.
 */
export default function MailboxWizard({
    start,
    at = 'address',
    canReply,
    onClose,
    onConnectSending,
}: {
    start: Mailbox | null;
    at?: WizardStep;
    canReply: boolean;
    onClose: () => void;
    onConnectSending: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useMailboxes(workspace.id);
    const [step, setStep] = useState<WizardStep>(start === null ? 'address' : at);
    const [created, setCreated] = useState<{ box: Mailbox; again: boolean } | null>(start !== null ? { box: start, again: false } : null);
    const [part, setPart] = useState<MailPart>('all');
    const stepBox = useStepFocus(step);
    const box = created !== null ? (list.data?.data.find((b) => b.id === created.box.id) ?? created.box) : null;
    const live = useMailboxLive(workspace.id, box?.id ?? null);
    const last = live.data?.last ?? null;
    const works = last !== null && outcomeWorks(mailOutcome(last, box?.public_address ?? null));

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-xl" dirty={step === 'address' ? undefined : false}>
                <DialogHeader>
                    <DialogTitle>{box === null ? t('emailIn.wizard.title') : t('emailIn.wizard.titleOf', { email: box.public_address })}</DialogTitle>
                    <DialogDescription className="igr:sr-only">{t('emailIn.intro.lead')}</DialogDescription>
                </DialogHeader>
                <Stepper
                    className="igr:mb-5"
                    steps={STEPS.map((key, i) => ({ key, title: t(`emailIn.wizard.steps.${key}`), status: key === step ? (works && key === 'test' ? 'done' : 'current') : i < STEPS.indexOf(step) ? 'done' : 'todo' }))}
                />
                <div ref={stepBox}>
                    {step === 'address' || box === null ? (
                        <AddressStep
                            boxes={list.data}
                            onClose={onClose}
                            onCreated={(next, again) => {
                                setCreated({ box: next, again });
                                setStep('forward');
                            }}
                        />
                    ) : (
                        <>
                            <h3 className="igr:mb-3 igr:text-heading igr:font-semibold" data-step-title>
                                {t(step === 'forward' ? 'emailIn.wizard.forward.title' : 'emailIn.wizard.test.title')}
                            </h3>
                            <StaleLine query={live} className="igr:mb-3" />
                            {blockedByError(live) ? (
                                <ErrorState error={live.error} onRetry={() => void live.refetch()} />
                            ) : step === 'forward' ? (
                                <ForwardSteps box={box} confirm={live.data?.confirmation ?? null} part={part} onPart={setPart} again={created?.again ?? false} />
                            ) : (
                                <WaitForMail box={box} last={last} part={part} canReply={canReply} onConnectSending={onConnectSending} />
                            )}
                            <DialogFooter>
                                {step === 'forward' ? (
                                    <>
                                        <Button type="button" variant="ghost" onClick={onClose}>
                                            {t('emailIn.wizard.forward.later')}
                                        </Button>
                                        <Button type="button" onClick={() => setStep('test')}>
                                            {t('emailIn.wizard.forward.done')}
                                        </Button>
                                    </>
                                ) : (
                                    <>
                                        {works ? null : (
                                            <Button type="button" variant="ghost" onClick={() => setStep('forward')}>
                                                {t('emailIn.wizard.test.back')}
                                            </Button>
                                        )}
                                        <Button type="button" variant={works ? 'default' : 'outline'} onClick={onClose}>
                                            {t(works ? 'emailIn.wizard.test.finish' : 'common.close')}
                                        </Button>
                                    </>
                                )}
                            </DialogFooter>
                        </>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** El primer paso: cuál es el correo. Al escribirlo se ve dónde está y, si alguien tiene que dar permiso, se dice antes de empezar. */
function AddressStep({ boxes, onCreated, onClose }: { boxes: Mailboxes | undefined; onCreated: (box: Mailbox, again: boolean) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const form = useId();
    const connect = useConnectMailbox(workspace.id);
    const [draft, setDraft] = useState<MailboxDraft>({ email: '', name: null, provider: null, to: '' });
    const place = useMailPlace(draft);
    const name = nameOf(draft, t).trim();
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        connect.mutate(
            { public_address: draft.email.trim(), name, provider: place.provider, ...(draft.to !== '' ? { to: parseTarget(draft.to) } : {}) },
            { onSuccess: ({ data, reconnected }) => onCreated(data, reconnected) },
        );
    };
    return (
        <>
            <h3 className="igr:mb-3 igr:text-heading igr:font-semibold" data-step-title>
                {t('emailIn.wizard.address.title')}
            </h3>
            <form id={form} onSubmit={submit} className="igr:space-y-4">
                <MailboxFields draft={draft} onChange={(change) => setDraft((d) => ({ ...d, ...change }))} place={place} autoAssign={boxes?.auto_assign ?? true} error={connect.error} />
                {!place.checking && hasAdmin(place.provider) ? <Callout tone={place.provider === 'm365' ? 'warning' : 'info'}>{t(`emailIn.wizard.address.${place.provider}`)}</Callout> : null}
                <FieldError message={generalError(connect.error, ['public_address', 'name', 'to'])} />
            </form>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" form={form} loading={connect.isPending} disabled={draft.email.trim() === '' || name === ''}>
                    {t('emailIn.wizard.address.continue')}
                </Button>
            </DialogFooter>
        </>
    );
}
