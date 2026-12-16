import { ArrowRight, LayoutTemplate, Mail, MessageCircle, Smartphone } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { CATEGORIES, CHANNELS, type TemplateCategory, type TemplateChannel, useCreateTemplate } from './api';
import { BLANK_EMAIL_MJML } from './content';
import { safeReturn, withReturn } from './returnTo';

/**
 * `plantillas/nueva?canal=whatsapp|email|sms&volver=<ruta>[&categoria=&nombre=]` (0.28.0): crea la plantilla y abre su
 * editor con el mismo `volver`, así quien viene de un paso de una automatización (o del asistente de una campaña) escribe
 * el mensaje y vuelve. Sin canal válido (0.61.0), pregunta por dónde va el mensaje (antes volvía a la lista sin decir
 * nada) con la galería como atajo.
 */
export function NewTemplateRoute() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const [params] = useSearchParams();
    const canEdit = useCan('manageMarketing');
    const create = useCreateTemplate(workspace.id);
    const started = useRef(false);
    const raw = params.get('canal');
    const channel = CHANNELS.includes(raw as TemplateChannel) ? (raw as TemplateChannel) : null;
    const rawCategory = params.get('categoria');
    const category: TemplateCategory = CATEGORIES.includes(rawCategory as TemplateCategory) ? (rawCategory as TemplateCategory) : 'marketing';
    const back = safeReturn(params.get('volver'));
    const name = (params.get('nombre') ?? '').trim().slice(0, 160);

    const start = () => {
        if (channel === null) return;
        create.mutate(
            {
                channel,
                name: name !== '' ? name : t(`templates.wa.newName.${channel}`),
                category,
                ...(channel === 'email' ? { subject: '', body_mjml: BLANK_EMAIL_MJML } : {}),
                ...(channel === 'sms' ? { body_text: '{{ tienda.nombre }}: ' } : {}),
            },
            { onSuccess: (tpl) => void navigate(withReturn(`/w/${workspace.id}/plantillas/${tpl.id}`, back), { replace: true }) },
        );
    };

    useEffect(() => {
        // Una sola vez (StrictMode monta dos veces en desarrollo).
        if (started.current || !canEdit || channel === null) return;
        started.current = true;
        start();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [canEdit, channel]);

    if (!canEdit) {
        return (
            <>
                <AutoBreadcrumbs />
                <EmptyState icon={Mail} title={t('templates.wa.newRoute.noPermission')} />
            </>
        );
    }
    if (channel === null) return <ChooseChannel params={params} />;
    if (create.isError) {
        return (
            <>
                <AutoBreadcrumbs />
                <ErrorState error={create.error} onRetry={start} />
            </>
        );
    }
    return (
        <>
            <AutoBreadcrumbs />
            <p className="igr:sr-only" role="status">
                {t('templates.wa.newRoute.creating')}
            </p>
            <Skeleton className="igr:mb-4 igr:h-12" />
            <Skeleton className="igr:h-[560px]" />
        </>
    );
}

const CHOICES: { channel: TemplateChannel; icon: typeof Mail; tone: 'emerald' | 'sky' | 'violet' }[] = [
    { channel: 'whatsapp', icon: MessageCircle, tone: 'emerald' },
    { channel: 'email', icon: Mail, tone: 'sky' },
    { channel: 'sms', icon: Smartphone, tone: 'violet' },
];

/** ¿Por dónde va el mensaje? Cada opción crea la plantilla de ese canal (con el mismo `volver`) y abre su editor. */
function ChooseChannel({ params }: { params: URLSearchParams }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const link = (channel: TemplateChannel) => {
        const next = new URLSearchParams(params);
        next.set('canal', channel);
        return `/w/${workspace.id}/plantillas/nueva?${next.toString()}`;
    };
    return (
        <>
            <AutoBreadcrumbs />
            <PageHeader title={t('templates.chooser.title')} description={t('templates.chooser.description')} breadcrumb={false} />
            <div className="igr:grid igr:gap-4 igr:md:grid-cols-3">
                {CHOICES.map((c) => (
                    <Link
                        key={c.channel}
                        to={link(c.channel)}
                        className="igr:group igr:rounded-xl igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    >
                        <Card className="igr:flex igr:h-full igr:flex-col igr:p-5 igr:transition-colors igr:group-hover:border-primary/40">
                            <IconTile icon={c.icon} tone={c.tone} size="lg" />
                            <p className="igr:mt-4 igr:font-semibold igr:text-foreground">{t(`templates.channels.${c.channel}`)}</p>
                            <p className="igr:mt-1 igr:flex-1 igr:text-support igr:text-muted-foreground">{t(`templates.chooser.help.${c.channel}`)}</p>
                            <span className="igr:mt-4 igr:inline-flex igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-primary">
                                {t('templates.chooser.start')}
                                <ArrowRight className="igr:size-3.5 igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                            </span>
                        </Card>
                    </Link>
                ))}
            </div>
            <Link
                to={`/w/${workspace.id}/plantillas?tab=galeria`}
                className="igr:mt-4 igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:border-dashed igr:p-4 igr:text-support igr:transition-colors igr:hover:border-primary/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                <LayoutTemplate className="igr:size-5 igr:text-muted-foreground" aria-hidden />
                <span className="igr:flex-1">
                    <span className="igr:block igr:font-medium">{t('templates.chooser.gallery')}</span>
                    <span className="igr:block igr:text-muted-foreground">{t('templates.chooser.galleryHelp')}</span>
                </span>
                <ArrowRight className="igr:size-4 igr:text-muted-foreground" aria-hidden />
            </Link>
        </>
    );
}
