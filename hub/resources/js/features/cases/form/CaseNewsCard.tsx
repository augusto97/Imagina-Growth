import { AlertTriangle, CheckCircle2, Clock, Mail, MessageCircle } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading, CARD_ROWS } from '@/components/ui/card';
import { InlineFold } from '@/components/ui/fold';
import { errorMessage } from '@/features/contacts/errors';
import { WaProposalPreview } from '@/features/templates/WaStatus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useCaseFormActions } from './api';
import type { CaseNews } from './types';

/** La plantilla de la biblioteca con la que se avisa (`CaseNews::TEMPLATE` del hub). */
const TEMPLATE = 'wa_case_update';

/**
 * Cómo se entera el cliente de lo que pasa con su caso (0.91.0): por correo y por WhatsApp, qué está listo y qué falta, con el botón para
 * resolverlo ahí mismo. Pedirle a Meta que apruebe el mensaje lo decide siempre una persona, que antes puede leerlo.
 */
export function CaseNewsCard({ news }: { news: CaseNews }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { ask } = useCaseFormActions(workspace.id);
    const base = `/w/${workspace.id}`;
    const { whatsapp: wa, email } = news;
    const ready = wa.status === 'approved' || wa.status === 'unofficial';
    const asks = wa.status === 'missing' || wa.status === 'other_number';
    const request = () =>
        ask.mutate(undefined, {
            onSuccess: (res) => toast.success(t(res.news.whatsapp.status === 'approved' ? 'casesForm.news.ready' : 'casesForm.news.asked')),
        });

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('casesForm.news.title')} description={t('casesForm.news.help')} />
            {!ready && email.status === 'none' ? (
                <Callout tone="warning" className="igr:mx-4 igr:mb-4 igr:sm:mx-5">
                    {t('casesForm.news.nothing')}
                </Callout>
            ) : null}
            <ul className={CARD_ROWS}>
                <Way
                    icon={Mail}
                    state={email.status === 'none' ? 'missing' : 'ok'}
                    action={email.status === 'none' ? <Go to={`${base}/conexiones?tarjeta=email`}>{t('casesForm.news.email.connect')}</Go> : null}
                >
                    {t(`casesForm.news.email.${email.status}`, { from: email.from ?? '' })}
                </Way>
                <Way
                    icon={MessageCircle}
                    state={ready ? 'ok' : wa.status === 'pending' ? 'wait' : 'missing'}
                    action={
                        wa.status === 'none' ? (
                            <Go to={`${base}/conexiones?tarjeta=whatsapp`}>{t('casesForm.news.wa.connect')}</Go>
                        ) : asks ? (
                            <Button size="sm" loading={ask.isPending} onClick={request}>
                                {t(wa.status === 'missing' ? 'casesForm.news.ask' : 'casesForm.news.askAgain')}
                            </Button>
                        ) : wa.template !== null && !ready && wa.status !== 'pending' ? (
                            <Go to={`${base}/plantillas/${wa.template.id}`}>{t(wa.status === 'rejected' ? 'casesForm.news.fix' : 'casesForm.news.open')}</Go>
                        ) : null
                    }
                >
                    {t(`casesForm.news.wa.${wa.status}`, { number: wa.number ?? '', name: wa.template?.name ?? '', reason: wa.reason ?? '' })}
                    {wa.advice ? <span className="igr:mt-0.5 igr:block igr:text-muted-foreground">{wa.advice}</span> : null}
                    {ask.isError ? (
                        <span role="alert" className="igr:mt-1 igr:block igr:text-destructive">
                            {errorMessage(ask.error, t)}
                        </span>
                    ) : null}
                    {wa.status === 'missing' ? (
                        <InlineFold className="igr:mt-1" label={<span className="igr:font-medium igr:text-muted-foreground igr:hover:text-foreground">{t('casesForm.news.see')}</span>}>
                            <div className="igr:mt-2">
                                <WaProposalPreview libraryKey={TEMPLATE} help={t('casesForm.news.sample')} />
                            </div>
                        </InlineFold>
                    ) : null}
                </Way>
            </ul>
            {wa.status !== 'none' ? <p className="igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">{t('casesForm.news.typed')}</p> : null}
        </Card>
    );
}

const STATE = {
    ok: { Icon: CheckCircle2, look: 'igr:text-success-icon' },
    wait: { Icon: Clock, look: 'igr:text-warning-icon' },
    missing: { Icon: AlertTriangle, look: 'igr:text-warning-icon' },
};

/** Un camino: por dónde le llega, si está listo y lo que hay que hacer si no. */
function Way({ icon: Icon, state, action, children }: { icon: typeof Mail; state: keyof typeof STATE; action: ReactNode; children: ReactNode }) {
    const { Icon: Mark, look } = STATE[state];
    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-48">{children}</div>
            {action !== null ? <div className="igr:order-last igr:max-sm:w-full igr:max-sm:pl-7 igr:sm:order-none">{action}</div> : null}
            <Mark className={`igr:mt-0.5 igr:size-4 igr:shrink-0 ${look}`} aria-hidden />
        </li>
    );
}

function Go({ to, children }: { to: string; children: ReactNode }) {
    return (
        <Button size="sm" variant="outline" asChild>
            <Link to={to}>{children}</Link>
        </Button>
    );
}
