import { ArrowRight, BookOpen, Check, FileText, type LucideIcon, MessagesSquare } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import type { Site } from '@/api/types';
import { Button } from '@/components/ui/button';
import { CARD_ROW } from '@/components/ui/card';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { ProductsStep } from '@/features/product-feed/ProductsStep';
import { activationProblem, canActivate, canManage, isOn, useActivateStrategy, useStrategies } from '@/features/strategies/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { said } from './api';

/** El chat de la web, según su estrategia: encendido, listo para encender o con algo que falta (el plan, la IA…). */
export function useWebChat(workspaceId: string) {
    const query = useStrategies(workspaceId);
    const strategy = query.data?.data.find((s) => s.key === 'web_chat');
    return { loading: query.isPending, strategy, on: strategy !== undefined && isOn(strategy.status) };
}

function Row({ icon, tone, title, help, action }: { icon: LucideIcon; tone: IconTone; title: string; help: string; action: ReactNode }) {
    return (
        <li className={cn(CARD_ROW, 'igr:flex-wrap')}>
            <IconTile icon={icon} tone={tone} size="sm" />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-48">
                <p className="igr:text-support igr:font-medium igr:text-foreground">{title}</p>
                <p className="igr:text-support igr:text-muted-foreground">{help}</p>
            </div>
            <div className="igr:max-sm:w-full igr:max-sm:pl-10">{action}</div>
        </li>
    );
}

/**
 * Lo que sigue cuando la web ya funciona (0.95.0): encender el chat, pedir los datos de quien visita y que el agente aprenda de sus páginas. Nada de
 * esto se prende solo. En una tienda, lo primero son sus productos: sin ellos el agente no puede vender.
 */
export function NextSteps({
    site,
    onLeave,
    className,
}: {
    /** La web que se acaba de conectar, si sus productos no están ya en la misma pantalla. */
    site?: Pick<Site, 'id' | 'can'>;
    /** Al irse a otra pantalla: cerrar la ventana donde está. */
    onLeave?: () => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const base = `/w/${workspace.id}`;
    const chat = useWebChat(workspace.id);
    const activate = useActivateStrategy(workspace.id);
    const marketing = useCan('manageMarketing');
    const inbox = useCan('manageInbox');
    const go = (to: string) => {
        onLeave?.();
        void navigate(to);
    };
    const turnOn = () =>
        activate.mutate(
            { key: 'web_chat' },
            {
                onSuccess: () => toast.success(t('anyWeb.done.chatOn')),
                // Le falta algo (el plan, el agente…): su página dice qué y cómo arreglarlo.
                onError: (e) => (activationProblem(e) !== null ? go(`${base}/estrategias/web_chat`) : toast.error(t('anyWeb.failed'), said(e, t('errors.generic')))),
            },
        );
    const link = (to: string, label: string) => (
        <Button asChild size="sm" variant="outline">
            <Link to={to} onClick={onLeave}>
                {label}
                <ArrowRight aria-hidden />
            </Link>
        </Button>
    );
    const { strategy } = chat;
    return (
        <ul className={cn('igr:divide-y', className)}>
            {site ? <ProductsStep site={site} onLeave={onLeave} /> : null}
            {strategy ? (
                <Row
                    icon={MessagesSquare}
                    tone="indigo"
                    title={t('anyWeb.done.chat')}
                    help={t('anyWeb.done.chatHelp')}
                    action={
                        chat.on ? (
                            <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium igr:text-success">
                                <Check className="igr:size-4 igr:text-success-icon" aria-hidden />
                                {t('anyWeb.done.chatReady')}
                            </span>
                        ) : canActivate(strategy) && canManage(strategy, workspace.abilities) ? (
                            <Button type="button" size="sm" loading={activate.isPending} onClick={turnOn}>
                                {t('anyWeb.done.chatTurnOn')}
                            </Button>
                        ) : (
                            link(`${base}/estrategias/web_chat`, t('anyWeb.done.chatSee'))
                        )
                    }
                />
            ) : null}
            {marketing ? <Row icon={FileText} tone="emerald" title={t('anyWeb.done.form')} help={t('anyWeb.done.formHelp')} action={link(`${base}/en-el-sitio`, t('anyWeb.done.formCreate'))} /> : null}
            {inbox ? (
                <Row
                    icon={BookOpen}
                    tone="violet"
                    title={t('anyWeb.done.pages')}
                    help={t('anyWeb.done.pagesHelp')}
                    action={link(`${base}/bandeja/agente?seccion=conocimiento&parte=biblioteca`, t('anyWeb.done.pagesBring'))}
                />
            ) : null}
        </ul>
    );
}
