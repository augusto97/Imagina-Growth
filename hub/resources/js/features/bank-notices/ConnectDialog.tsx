import { LoaderCircle, MailCheck } from 'lucide-react';
import { type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Stepper } from '@/components/ui/checklist';
import { ChoiceCard } from '@/components/ui/choice-card';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { textList } from '@/features/guides/model';
import { type Mailbox, type MailProvider, useConnectMailbox, useMailboxes, useMailboxLive, useUpdateMailbox } from '@/features/mailboxes/api';
import { AskAdmin } from '@/features/mailboxes/ForwardSteps';
import { GmailConfirmBox } from '@/features/mailboxes/GmailConfirmBox';
import { ProviderSelect, useMailPlace } from '@/features/mailboxes/MailboxFields';
import { asksToConfirm, hasAdmin } from '@/features/mailboxes/model';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useBankSettings } from './api';
import { bankFilter, looksLikeSender } from './model';
import type { WaitingNotice } from './types';

const STEPS = ['mail', 'forward', 'wait'] as const;
type Step = (typeof STEPS)[number];
const OTHER = 'other';

const stepsOf = (provider: MailProvider | null): 'gmail' | 'outlook' | 'other' => (asksToConfirm(provider) ? 'gmail' : provider === 'outlook' || provider === 'm365' ? 'outlook' : 'other');

/**
 * «Conectar los avisos del banco» (0.96.0, docs/diseno/correo-que-entra.md §5), en tres pasos: a qué correo escribe el banco, reenviar solo esos
 * avisos y esperar el primero. Se puede cerrar en cualquier momento: el primero que llegue avisa solo. `start`: una dirección que ya se usa para esto.
 */
export function ConnectDialog({ start, onClose, onTeach }: { start: string | null; onClose: () => void; onTeach: (notice: WaitingNotice) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useMailboxes(workspace.id);
    const [step, setStep] = useState<Step>(start === null ? 'mail' : 'forward');
    const [id, setId] = useState<string | null>(start);
    const [sender, setSender] = useState('');
    const stepBox = useStepFocus(step);
    const box = list.data?.data.find((b) => b.id === id) ?? null;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-xl" dirty={step === 'mail' ? undefined : false}>
                <DialogHeader>
                    <DialogTitle>{t('bankNotices.connect.title')}</DialogTitle>
                    <DialogDescription className="igr:sr-only">{t('bankNotices.intro.safe')}</DialogDescription>
                </DialogHeader>
                <Stepper className="igr:mb-5" steps={STEPS.map((key, i) => ({ key, title: t(`bankNotices.connect.steps.${key}`), status: key === step ? 'current' : i < STEPS.indexOf(step) ? 'done' : 'todo' }))} />
                <div ref={stepBox}>
                    <h3 className="igr:mb-3 igr:text-heading igr:font-semibold" data-step-title>
                        {t(`bankNotices.connect.${step}.title`)}
                    </h3>
                    <StaleLine query={list} className="igr:mb-3" />
                    {blockedByError(list) ? (
                        <ErrorState error={list.error} onRetry={() => void list.refetch()} />
                    ) : list.data === undefined ? (
                        <Skeleton className="igr:h-40 igr:w-full" />
                    ) : step === 'mail' ? (
                        <MailStep
                            boxes={list.data.data}
                            sender={sender}
                            onSender={setSender}
                            onClose={onClose}
                            onReady={(next) => {
                                setId(next);
                                setStep('forward');
                            }}
                        />
                    ) : box === null ? (
                        <Skeleton className="igr:h-40 igr:w-full" />
                    ) : step === 'forward' ? (
                        <ForwardStep box={box} sender={sender} onLater={onClose} onNext={() => setStep('wait')} />
                    ) : (
                        <WaitStep onBack={() => setStep('forward')} onClose={onClose} onTeach={onTeach} />
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** A qué correo le escribe el banco (uno que ya se recibe aquí u otro) y desde dónde, para armar el filtro. */
function MailStep({ boxes, sender, onSender, onReady, onClose }: { boxes: Mailbox[]; sender: string; onSender: (sender: string) => void; onReady: (id: string) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const form = useId();
    const connect = useConnectMailbox(workspace.id);
    const update = useUpdateMailbox(workspace.id);
    const [picked, setPicked] = useState(boxes[0]?.id ?? OTHER);
    const [email, setEmail] = useState('');
    const [provider, setProvider] = useState<MailProvider | null>(null);
    const place = useMailPlace({ email, provider });
    const other = picked === OTHER;
    const badSender = sender.trim() !== '' && !looksLikeSender(sender);
    const error = connect.error ?? update.error;
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        const mark = (id: string) => update.mutate({ id, bank_notices: true }, { onSuccess: () => onReady(id) });
        if (!other) mark(picked);
        else connect.mutate({ public_address: email.trim(), name: t('bankNotices.title'), provider: place.provider }, { onSuccess: ({ data }) => mark(data.id) });
    };
    return (
        <>
            <form id={form} onSubmit={submit} className="igr:space-y-4">
                {boxes.length > 0 ? (
                    <div role="radiogroup" aria-label={t('bankNotices.connect.mail.title')} className="igr:space-y-2">
                        {boxes.map((b) => (
                            <ChoiceCard key={b.id} size="sm" name="banco-correo" value={b.id} checked={picked === b.id} onChange={setPicked} title={<span className="igr:break-all">{b.public_address ?? b.name}</span>} description={t('bankNotices.connect.mail.existing')} />
                        ))}
                        <ChoiceCard size="sm" name="banco-correo" value={OTHER} checked={other} onChange={setPicked} title={t('bankNotices.connect.mail.other')} description={t('bankNotices.connect.mail.otherHint')} />
                    </div>
                ) : null}
                {other ? (
                    <>
                        <Field label={boxes.length > 0 ? t('bankNotices.connect.mail.email') : t('emailIn.field.email')} hint={boxes.length > 0 ? undefined : t('bankNotices.connect.mail.otherHint')}>
                            {(field) => (
                                <Input
                                    {...field}
                                    type="email"
                                    required
                                    maxLength={190}
                                    autoComplete="off"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    value={email}
                                    onChange={(e) => {
                                        setEmail(e.target.value);
                                        setProvider(null);
                                    }}
                                />
                            )}
                        </Field>
                        {place.ready && place.provider === null ? <Field label={t('emailIn.field.where')}>{(field) => <ProviderSelect {...field} value={null} onChange={setProvider} />}</Field> : null}
                    </>
                ) : null}
                <Field label={t('bankNotices.connect.mail.sender')} hint={t('bankNotices.connect.mail.senderHint')} optional error={badSender ? t('bankNotices.connect.mail.senderBad') : undefined}>
                    {(field) => <Input {...field} maxLength={190} autoComplete="off" autoCapitalize="none" spellCheck={false} placeholder={t('bankNotices.connect.mail.senderPlaceholder')} value={sender} onChange={(e) => onSender(e.target.value)} />}
                </Field>
                <FieldError message={error !== null ? errorMessage(error, t) : undefined} />
            </form>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" form={form} loading={connect.isPending || update.isPending} disabled={(other && (email.trim() === '' || place.checking)) || badSender}>
                    {t('bankNotices.connect.mail.continue')}
                </Button>
            </DialogFooter>
        </>
    );
}

/** La dirección y lo que va en el filtro, con los nombres del menú de cada correo. */
function ForwardStep({ box, sender, onNext, onLater }: { box: Mailbox; sender: string; onNext: () => void; onLater: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateMailbox(workspace.id);
    const live = useMailboxLive(workspace.id, box.id);
    const confirm = live.data?.confirmation ?? null;
    const provider = update.isPending ? (update.variables.provider ?? box.provider) : box.provider;
    const how = stepsOf(provider);
    const email = box.public_address ?? '';
    return (
        <>
            <div className="igr:space-y-4">
                {box.verified_at !== null && box.last_received_at !== null ? <Callout tone="info">{t('bankNotices.connect.forward.already')}</Callout> : null}
                <div>
                    <CopyField label={t('bankNotices.connect.forward.address')} value={box.address} hint={t('bankNotices.connect.forward.addressHint')} />
                    <div aria-live="polite" className={confirm !== null ? 'igr:mt-4' : undefined}>
                        {confirm !== null ? <GmailConfirmBox box={box} confirm={confirm} /> : null}
                    </div>
                </div>
                {sender.trim() !== '' ? (
                    <CopyField label={t('bankNotices.connect.forward.filter')} value={how === 'gmail' ? bankFilter(sender) : sender.trim().toLowerCase()} hint={t('bankNotices.connect.forward.filterHint')} mono />
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('bankNotices.connect.forward.filterAny')}</p>
                )}
                {hasAdmin(provider) ? <AskAdmin provider={provider} email={email} address={box.address} /> : null}
                <section className="igr:space-y-3" aria-labelledby="banco-pasos">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-2">
                        <h4 id="banco-pasos" className="igr:text-body igr:font-semibold">
                            {t('emailIn.wizard.forward.stepsTitle')}
                        </h4>
                        <ProviderSelect className="igr:w-auto igr:max-w-full igr:text-support" aria-label={t('emailIn.field.where')} value={provider} onChange={(next) => update.mutate({ id: box.id, provider: next })} />
                    </div>
                    <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:text-support igr:marker:font-semibold igr:marker:text-primary">
                        {textList(t(`bankNotices.connect.forward.${how}`, { returnObjects: true })).map((line) => (
                            <li key={line} className="igr:pl-1">
                                {line}
                            </li>
                        ))}
                    </ol>
                </section>
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onLater}>
                    {t('bankNotices.connect.forward.later')}
                </Button>
                <Button type="button" onClick={onNext}>
                    {t('bankNotices.connect.forward.next')}
                </Button>
            </DialogFooter>
        </>
    );
}

/** El primero que llega. Mandarlo a mano no sirve: pierde la firma del banco. */
function WaitStep({ onBack, onClose, onTeach }: { onBack: () => void; onClose: () => void; onTeach: (notice: WaitingNotice) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useBankSettings(workspace.id, true, 4000);
    const waiting = settings.data?.waiting ?? [];
    const first = waiting.find((n) => n.state === 'unread' && n.text) ?? null;
    const unproven = waiting.some((n) => n.state === 'unproven');
    return (
        <>
            <div className="igr:space-y-4" aria-live="polite">
                <StaleLine query={settings} />
                {first !== null ? (
                    <Callout
                        tone="success"
                        title={t('bankNotices.connect.wait.arrived')}
                        action={
                            <Button type="button" onClick={() => onTeach(first)}>
                                {t('bankNotices.connect.wait.teach')}
                            </Button>
                        }
                    >
                        {t('bankNotices.connect.wait.arrivedBody')}
                    </Callout>
                ) : (
                    <>
                        {unproven ? (
                            <Callout tone="warning" title={t('bankNotices.connect.wait.unproven')}>
                                {t('bankNotices.unproven.helpBody')}
                            </Callout>
                        ) : null}
                        <p className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-medium">
                            <LoaderCircle className="igr:size-4 igr:animate-spin igr:text-primary" aria-hidden />
                            {t('bankNotices.connect.wait.waiting')}
                        </p>
                        <p className="igr:text-support">{t('bankNotices.connect.wait.body')}</p>
                        <p className="igr:text-support igr:text-muted-foreground">{t('bankNotices.connect.wait.old')}</p>
                        <p className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <MailCheck className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                            {t('bankNotices.connect.wait.leave')}
                        </p>
                    </>
                )}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onBack}>
                    {t('bankNotices.connect.wait.back')}
                </Button>
                {first === null ? (
                    <Button type="button" onClick={onClose}>
                        {t('bankNotices.connect.wait.finish')}
                    </Button>
                ) : null}
            </DialogFooter>
        </>
    );
}
