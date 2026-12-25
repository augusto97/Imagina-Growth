import { useQueryClient } from '@tanstack/react-query';
import { ArrowRight, CircleCheck, Mail, TriangleAlert } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { keys } from '@/api/queries';
import { Badge } from '@/components/ui/badge';
import { BrandMark } from '@/components/ui/brand-mark';
import { Button } from '@/components/ui/button';
import { IconTile } from '@/components/ui/icon-tile';
import { useChannels } from '@/features/channels/api';
import { EmailDialog } from '@/features/channels/dialogs/EmailDialog';
import { WhatsAppOneClick } from '@/features/connections/WhatsAppOneClick';
import { useWorkspace } from '@/hooks/useWorkspace';
import { sellsByChat } from '@/lib/webs';
import { toast } from '@/stores/toast';
import { onboardingKeys } from '../api';
import { speaksServices, stepOf } from '../flow';
import { StepFrame } from '../StepFrame';
import type { Onboarding } from '../types';

/*
 * Paso 4 (docs/diseno/rediseno-v2.md §4.2): WhatsApp con un clic (el mismo «Conectar WhatsApp» de Conexiones) y el
 * correo, cada uno con lo que permite. Se puede dejar para después: las estrategias que los necesitan lo dicen.
 */

function ChannelCard({
    mark,
    title,
    benefits,
    state,
    badge,
    children,
}: {
    /** El logo de la plataforma, o el ícono si no tiene. */
    mark: ReactNode;
    title: string;
    benefits: string[];
    state: 'active' | 'down' | null;
    badge?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    return (
        <article className="igr:flex igr:min-w-0 igr:flex-col igr:rounded-2xl igr:border igr:bg-card igr:p-5">
            <div className="igr:flex igr:items-center igr:gap-3">
                {mark}
                <h2 className="igr:min-w-0 igr:flex-1 igr:text-body igr:font-semibold igr:text-foreground">{title}</h2>
                {badge}
            </div>
            <ul className="igr:mt-3 igr:flex-1 igr:space-y-1.5">
                {benefits.map((b) => (
                    <li key={b} className="igr:flex igr:gap-2 igr:text-support igr:text-muted-foreground">
                        <span aria-hidden className="igr:mt-2 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" />
                        <span className="igr:min-w-0">{b}</span>
                    </li>
                ))}
            </ul>
            <div className="igr:mt-4 igr:border-t igr:pt-4">
                {state === 'active' ? (
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium igr:text-success" role="status">
                        <CircleCheck className="igr:size-4" aria-hidden />
                        {t('onboarding.wizard.channels.connected')}
                    </p>
                ) : (
                    <>
                        {state === 'down' ? (
                            <p className="igr:mb-3 igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-warning">
                                <TriangleAlert className="igr:size-4" aria-hidden />
                                {t('onboarding.wizard.channels.down')}
                            </p>
                        ) : null}
                        {children}
                    </>
                )}
            </div>
        </article>
    );
}

export function ChannelsStep({ state, base, onBack, onNext, busy }: { state: Onboarding; base: string; onBack: () => void; onNext: () => void; busy: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const channels = useChannels(workspace.id);
    const [emailOpen, setEmailOpen] = useState(false);
    const type = state.business_type ?? workspace.business_type;
    // Quien vende en una web que no manda sus pedidos (0.95.0) no recupera carritos: atiende, sigue y cobra en el chat.
    const variant = speaksServices(type) ? 'Services' : sellsByChat({ ...workspace, business_type: type }) ? 'ByChat' : '';
    const step = stepOf(state, 'channels');
    const wa = step?.channels.whatsapp ?? null;
    const email = step?.channels.email ?? null;
    const canManage = workspace.abilities.includes('manageWorkspace');
    const signupReady = channels.data?.meta.embedded_signup.configured ?? false;
    const list = (key: string) => {
        const v = t(key, { returnObjects: true }) as unknown;
        return Array.isArray(v) ? (v as string[]) : [];
    };
    const refresh = () => {
        void qc.invalidateQueries({ queryKey: onboardingKeys.state(workspace.id) });
        void qc.invalidateQueries({ queryKey: keys.me });
    };

    return (
        <StepFrame
            state={state}
            step="channels"
            title={t('onboarding.wizard.channels.title')}
            description={t(`onboarding.wizard.channels.description${variant}`)}
            onBack={onBack}
            onNext={onNext}
            nextLabel={wa === 'active' || email === 'active' ? t('onboarding.wizard.next') : t('onboarding.wizard.channels.later')}
            busy={busy}
            footerNote={wa === 'active' || email === 'active' ? undefined : t('onboarding.wizard.channels.footer')}
        >
            <div className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                <ChannelCard
                    mark={<BrandMark brand="whatsapp" />}
                    title={t('onboarding.wizard.channels.whatsapp')}
                    benefits={list(`onboarding.wizard.channels.whatsappBenefits${variant}`)}
                    state={wa}
                    badge={<Badge variant="brand">{t('onboarding.wizard.channels.recommended')}</Badge>}
                >
                    {!canManage ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('onboarding.wizard.channels.ask')}</p>
                    ) : signupReady ? (
                        <WhatsAppOneClick
                            configured
                            onConnected={() => {
                                toast.success(t('onboarding.wizard.channels.toastWhatsapp'));
                                refresh();
                            }}
                        />
                    ) : (
                        <Button asChild variant="outline" size="sm">
                            <Link to={`${base}/canales`}>
                                {t('onboarding.wizard.channels.whatsappManual')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    )}
                </ChannelCard>
                <ChannelCard
                    mark={<IconTile icon={Mail} tone="sky" />}
                    title={t('onboarding.wizard.channels.email')}
                    benefits={list(`onboarding.wizard.channels.emailBenefits${variant}`)}
                    state={email}
                >
                    {canManage ? (
                        <Button variant="outline" size="sm" onClick={() => setEmailOpen(true)}>
                            <Mail aria-hidden />
                            {t('onboarding.wizard.channels.emailConnect')}
                        </Button>
                    ) : (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('onboarding.wizard.channels.ask')}</p>
                    )}
                </ChannelCard>
            </div>
            {canManage ? (
                <EmailDialog
                    open={emailOpen}
                    onClose={() => {
                        setEmailOpen(false);
                        refresh();
                    }}
                    dnsFor={null}
                />
            ) : null}
        </StepFrame>
    );
}
