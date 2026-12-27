import { LoaderCircle, Mail } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton, CopyField } from '@/components/ui/copy-field';
import { InlineFold } from '@/components/ui/fold';
import { SegmentedControl } from '@/components/ui/segmented';
import { textList } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { type GmailConfirm, type Mailbox, type MailProvider, useUpdateMailbox } from './api';
import { GmailConfirmBox } from './GmailConfirmBox';
import { ProviderSelect } from './MailboxFields';
import { asksToConfirm, canPickPart, gmailFilter, hasAdmin, type MailPart, stepsKey } from './model';

/**
 * El segundo paso: la dirección para copiar y qué hacer en el correo del negocio, con los nombres del menú de cada uno
 * (docs/guias-conexiones.md). Si alguien tiene que dar permiso, eso va antes de los pasos.
 */
export function ForwardSteps({ box, confirm, part, onPart, again }: { box: Mailbox; confirm: GmailConfirm | null; part: MailPart; onPart: (part: MailPart) => void; again: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateMailbox(workspace.id);
    const email = box.public_address ?? '';
    // Lo que se acaba de elegir se ve de una vez, aunque todavía se esté guardando.
    const provider: MailProvider | null = update.isPending ? (update.variables.provider ?? box.provider) : box.provider;
    const picks = canPickPart(provider);
    const steps = textList(t(`emailIn.steps.${stepsKey(provider, part)}`, { returnObjects: true, email }));
    const google = asksToConfirm(provider);
    return (
        <div className="igr:space-y-4">
            {again ? <Callout tone="brand">{t('emailIn.wizard.forward.again')}</Callout> : null}
            <div>
                <CopyField label={t('emailIn.wizard.forward.address')} value={box.address} hint={t('emailIn.wizard.forward.addressHint', { email })} />
                {/* Lo que hay que hacer ya va arriba: llega mientras la persona está en la pantalla de Gmail. */}
                <div aria-live="polite" className={confirm !== null ? 'igr:mt-4' : undefined}>
                    {confirm !== null ? <GmailConfirmBox box={box} confirm={confirm} /> : null}
                </div>
            </div>
            {hasAdmin(provider) ? <AskAdmin provider={provider} email={email} address={box.address} /> : null}
            <section className="igr:space-y-3" aria-labelledby="correo-pasos">
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-2">
                    <h3 id="correo-pasos" className="igr:text-body igr:font-semibold">
                        {t('emailIn.wizard.forward.stepsTitle')}
                    </h3>
                    <ProviderSelect className="igr:w-auto igr:max-w-full igr:text-support" aria-label={t('emailIn.field.where')} value={provider} onChange={(next) => update.mutate({ id: box.id, provider: next })} />
                </div>
                {picks ? (
                    <SegmentedControl
                        value={part}
                        onChange={onPart}
                        label={t('emailIn.wizard.forward.part')}
                        options={[
                            { value: 'all', label: t('emailIn.wizard.forward.all') },
                            { value: 'some', label: t('emailIn.wizard.forward.some') },
                        ]}
                    />
                ) : null}
                <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-foreground igr:marker:font-semibold igr:marker:text-primary">
                    {steps.map((step) => (
                        <li key={step} className="igr:pl-1">
                            {step}
                        </li>
                    ))}
                </ol>
                {google && part === 'some' ? <CopyField label={t('emailIn.filter.label')} value={gmailFilter(email)} hint={t('emailIn.filter.hint', { email })} mono /> : null}
                {google && confirm === null ? (
                    <p className="igr:flex igr:items-start igr:gap-2 igr:text-support igr:text-muted-foreground">
                        <LoaderCircle className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:animate-spin" aria-hidden />
                        {t('emailIn.gmail.waiting')}
                    </p>
                ) : null}
                {google ? <p className="igr:text-caption igr:text-muted-foreground">{t('emailIn.gmailSpam')}</p> : null}
            </section>
        </div>
    );
}

/** El mensaje para quien administra el correo de la empresa, listo para copiar o mandar. */
export function AskAdmin({ provider, email, address }: { provider: 'workspace' | 'm365'; email: string; address: string }) {
    const { t } = useTranslation();
    const base = `emailIn.admin.${provider}`;
    const letter = t(`${base}.letter`, { email, address });
    return (
        <Callout tone={provider === 'm365' ? 'warning' : 'info'} title={t(`${base}.title`)}>
            <p>{t(`${base}.body`)}</p>
            <div className="igr:mt-2.5 igr:flex igr:flex-wrap igr:gap-2">
                <CopyButton value={letter} size="sm">
                    {t('emailIn.admin.copy')}
                </CopyButton>
                <Button asChild size="sm" variant="outline">
                    <a href={`mailto:?subject=${encodeURIComponent(t(`${base}.subject`, { email }))}&body=${encodeURIComponent(letter)}`}>
                        <Mail aria-hidden />
                        {t('emailIn.admin.send')}
                    </a>
                </Button>
            </div>
            <InlineFold label={t('emailIn.admin.show')} className="igr:mt-1.5">
                <p className="igr:mt-1.5 igr:rounded-lg igr:bg-card igr:p-3 igr:break-words igr:whitespace-pre-line igr:text-foreground">{letter}</p>
            </InlineFold>
        </Callout>
    );
}
