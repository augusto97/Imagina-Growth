import { FlaskConical, Hand } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { SkeletonText } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useTryMail } from './api';
import { reasonKey } from './logic';
import { MAIL_LIMITS, mailVoice } from './mail';
import { StudioCard } from './Studio';
import type { MailRules, SandboxResult } from './types';

const SAMPLES = ['ask', 'several', 'order'] as const;

/**
 * «Pruébalo» en el correo (0.96.0): un correo inventado y cómo quedaría la respuesta con lo que hay en la pantalla, aunque no se haya guardado.
 * Es el mismo agente que contesta los correos de verdad (`SalesAgent::sandbox`) y no le escribe a nadie.
 */
export function TryMail({ rules, aiAvailable }: { rules: MailRules; aiAvailable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const attempt = useTryMail(workspace.id);
    const [text, setText] = useState('');
    const [tried, setTried] = useState<string | null>(null);
    const body = { text: text.trim(), mail: mailVoice(rules) };
    const key = JSON.stringify(body);
    return (
        <StudioCard title={t('inboxEmail.agent.try.title')} description={t('inboxEmail.agent.try.help')}>
            <form
                className="igr:space-y-3"
                noValidate
                onSubmit={(e) => {
                    e.preventDefault();
                    if (body.text !== '' && !attempt.isPending) attempt.mutate(body, { onSuccess: () => setTried(key) });
                }}
            >
                <Field label={t('inboxEmail.agent.try.mail')}>
                    {(field) => <Textarea {...field} rows={4} maxLength={MAIL_LIMITS.letter} value={text} placeholder={t('inboxEmail.agent.try.placeholder')} onChange={(e) => setText(e.target.value)} />}
                </Field>
                <div role="group" aria-label={t('inboxEmail.agent.try.samplesLabel')} className="igr:flex igr:flex-wrap igr:gap-1.5">
                    {SAMPLES.map((k) => (
                        <Button key={k} type="button" size="sm" variant="outline" className="igr:rounded-full igr:font-normal" onClick={() => setText(t(`inboxEmail.agent.try.samples.${k}.text`))}>
                            {t(`inboxEmail.agent.try.samples.${k}.name`)}
                        </Button>
                    ))}
                </div>
                <Button type="submit" disabled={!aiAvailable || body.text === ''} loading={attempt.isPending}>
                    <FlaskConical aria-hidden />
                    {t(attempt.data ? 'inboxEmail.agent.try.again' : 'inboxEmail.agent.try.run')}
                </Button>
                {aiAvailable ? null : <p className="igr:text-support igr:text-muted-foreground">{t('inboxEmail.agent.try.noAi')}</p>}
            </form>
            <div aria-live="polite" className="igr:space-y-3 igr:empty:hidden">
                {attempt.isPending ? <SkeletonText lines={5} /> : attempt.isError ? <Callout tone="warning">{errorMessage(attempt.error, t)}</Callout> : attempt.data ? <Letter result={attempt.data} stale={tried !== key} /> : null}
            </div>
        </StudioCard>
    );
}

/** La carta como le llegaría, con la firma del negocio; o por qué no habría respuesta. */
function Letter({ result, stale }: { result: SandboxResult; stale: boolean }) {
    const { t } = useTranslation();
    const reason = reasonKey(result.handoff_reason);
    const passed = result.handoff_reason !== null;
    return (
        <>
            {stale ? <p className="igr:text-support igr:text-muted-foreground">{t('inboxEmail.agent.try.stale')}</p> : null}
            {result.error ? <Callout tone="warning">{result.error.message}</Callout> : null}
            {result.reply ? (
                <figure aria-label={t('inboxEmail.agent.try.letter')} className="igr:rounded-lg igr:border igr:bg-background igr:p-4 igr:text-body igr:break-words igr:whitespace-pre-line" data-testid="mail-letter">
                    {result.reply}
                    {result.signature ? <span className="igr:mt-4 igr:block igr:border-t igr:pt-3 igr:text-support igr:text-muted-foreground">{result.signature}</span> : null}
                </figure>
            ) : null}
            {result.files && result.files.length > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('inboxEmail.agent.try.files', { names: result.files.map((f) => f.name).join(', ') })}</p> : null}
            {passed ? (
                <p className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                    <Hand className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    <span>{reason === null ? t('inboxEmail.agent.try.handoff') : t('inboxEmail.agent.try.handoffWhy', { reason: t(`agent.reasons.${reason}`) })}</span>
                </p>
            ) : null}
            {!result.reply && !passed && !result.error ? <p className="igr:text-support igr:text-muted-foreground">{t('inboxEmail.agent.try.nothing')}</p> : null}
        </>
    );
}
