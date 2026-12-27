import { ArrowRight, CircleCheck, LoaderCircle, Mail } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import type { Mailbox, MailSeen } from './api';
import { lateCauses, type MailOutcome, mailOutcome, type MailPart, outcomeWorks } from './model';

/** Cuánto se espera antes de decir qué puede estar fallando. */
const LATE_MS = 120_000;

/**
 * «Mándate un correo» (0.96.0): espera con la pantalla abierta y, cuando llega, lo muestra. Si a los dos minutos no ha llegado, dice las tres
 * causas de siempre según dónde está el correo, y sigue esperando.
 */
export function WaitForMail({ box, last, part, canReply, onConnectSending }: { box: Mailbox; last: MailSeen | null; part: MailPart; canReply: boolean; onConnectSending: () => void }) {
    const { t } = useTranslation();
    const outcome = last !== null ? mailOutcome(last, box.public_address) : null;
    const waiting = outcome === null || outcome === 'reading';
    const works = outcome !== null && outcomeWorks(outcome);
    const late = useLate(waiting);
    const email = box.public_address ?? '';
    return (
        <div className="igr:space-y-4">
            {works ? null : (
                <>
                    <CopyField label={t('emailIn.wizard.test.write')} value={email} />
                    <p className="igr:text-support igr:text-muted-foreground">{t('emailIn.wizard.test.how')}</p>
                </>
            )}
            <div role="status" className="igr:space-y-4">
                {last !== null && outcome !== null && outcome !== 'reading' ? (
                    <Arrived box={box} last={last} outcome={outcome} />
                ) : (
                    <div className="igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-3.5">
                        <LoaderCircle className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:animate-spin igr:text-primary" aria-hidden />
                        <div className="igr:min-w-0 igr:text-support">
                            <p className="igr:font-medium">{t(outcome === 'reading' ? 'emailIn.arrived.reading' : 'emailIn.wizard.test.waiting')}</p>
                            {outcome === null ? <p className="igr:text-muted-foreground">{t(late ? 'emailIn.late.still' : 'emailIn.wizard.test.waitingHint')}</p> : null}
                        </div>
                    </div>
                )}
                {late && outcome === null ? (
                    <Callout tone="warning" title={t('emailIn.late.title')}>
                        <p>{t('emailIn.late.body')}</p>
                        <ol className="igr:mt-1.5 igr:list-decimal igr:space-y-1 igr:pl-5">
                            {lateCauses(box.provider, part).map((cause) => (
                                <li key={cause}>{t(`emailIn.late.cause.${cause}`, { email })}</li>
                            ))}
                        </ol>
                    </Callout>
                ) : null}
            </div>
            {works && !canReply ? (
                <Callout
                    tone="info"
                    title={t('emailIn.arrived.reply.title')}
                    action={
                        <Button type="button" size="sm" variant="outline" onClick={onConnectSending}>
                            {t('emailIn.arrived.reply.action')}
                        </Button>
                    }
                >
                    {t('emailIn.arrived.reply.body')}
                </Callout>
            ) : null}
        </div>
    );
}

function useLate(waiting: boolean): boolean {
    const [late, setLate] = useState(false);
    useEffect(() => {
        if (!waiting) return;
        const timer = window.setTimeout(() => setLate(true), LATE_MS);
        return () => window.clearTimeout(timer);
    }, [waiting]);
    return late;
}

const TONES: Record<Exclude<MailOutcome, 'reading'>, 'success' | 'warning'> = { works: 'success', own: 'success', direct: 'warning', rewritten: 'warning', machine: 'warning', spam: 'warning' };

/** El correo que llegó: quién, qué asunto y cuándo, con lo que eso quiere decir. */
function Arrived({ box, last, outcome }: { box: Mailbox; last: MailSeen; outcome: Exclude<MailOutcome, 'reading'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const Icon = TONES[outcome] === 'success' ? CircleCheck : Mail;
    return (
        <Callout tone={TONES[outcome]} icon={Icon} title={t(`emailIn.arrived.${outcome}.title`)}>
            <p>{t(`emailIn.arrived.${outcome}.body`, { email: box.public_address })}</p>
            <div className="igr:mt-2.5 igr:rounded-lg igr:bg-card igr:px-3 igr:py-2 igr:text-foreground">
                <p className="igr:font-medium igr:break-words">{last.subject || t('emailIn.arrived.noSubject')}</p>
                <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{[last.from?.name, last.from?.email, formatRelative(last.at, workspace.locale)].filter(Boolean).join(' · ')}</p>
            </div>
            {last.conversation_id !== null ? (
                <Button asChild size="sm" variant="outline" className="igr:mt-2.5">
                    <Link to={`/w/${workspace.id}/bandeja/${last.conversation_id}`}>
                        {t('emailIn.arrived.openChat')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            ) : null}
        </Callout>
    );
}
