import { Mail } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Navigate, useNavigate, useSearchParams } from 'react-router';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { CATEGORIES, CHANNELS, type TemplateCategory, type TemplateChannel, useCreateTemplate } from './api';
import { BLANK_EMAIL_MJML } from './content';
import { safeReturn, withReturn } from './returnTo';

/**
 * `plantillas/nueva?canal=whatsapp|email|sms&volver=<ruta>[&categoria=&nombre=]` (0.28.0): crea la plantilla y abre su
 * editor con el mismo `volver`, así quien viene de un paso de una automatización (o del asistente de una campaña) escribe
 * el mensaje y vuelve. Sin canal válido, lleva a la lista.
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

    if (channel === null) return <Navigate to={`/w/${workspace.id}/plantillas`} replace />;
    if (!canEdit) {
        return (
            <>
                <AutoBreadcrumbs />
                <EmptyState icon={Mail} title={t('templates.wa.newRoute.noPermission')} />
            </>
        );
    }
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
