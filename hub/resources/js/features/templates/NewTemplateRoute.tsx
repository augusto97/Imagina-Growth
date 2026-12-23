import { ArrowRight, LayoutTemplate, Mail, MessageCircle, Smartphone } from 'lucide-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Card, CARD_ROW, CARD_ROW_LINK } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { CATEGORIES, CHANNELS, type TemplateCategory, type TemplateChannel, type TemplateDetail, useBlankTemplate } from './api';
import { BLANK_EMAIL_MJML } from './content';
import { EditorBack } from './editor/EditorHeader';
import { TemplateEditor } from './editor/TemplateEditor';
import { safeReturn } from './returnTo';
import { EditorSkeleton } from './TemplateEditorPage';

/**
 * `plantillas/nueva?canal=whatsapp|email|sms&volver=<ruta>[&categoria=&nombre=]` (0.28.0): el editor en blanco, para quien viene de
 * un paso de una automatización o del asistente de una campaña, escribe el mensaje y vuelve. La plantilla nace con el primer
 * guardado (0.84.0): abrirlo y salir no deja nada. Sin canal válido (0.61.0), pregunta por dónde va el mensaje.
 */
export function NewTemplateRoute() {
    const { t } = useTranslation();
    const [params] = useSearchParams();
    const canEdit = useCan('manageMarketing');
    const raw = params.get('canal');

    if (!canEdit) {
        return (
            <>
                <AutoBreadcrumbs />
                <EmptyState icon={Mail} title={t('templates.wa.newRoute.noPermission')} />
            </>
        );
    }
    return CHANNELS.includes(raw as TemplateChannel) ? <BlankTemplate key={raw} channel={raw as TemplateChannel} params={params} /> : <ChooseChannel params={params} />;
}

function BlankTemplate({ channel, params }: { channel: TemplateChannel; params: URLSearchParams }) {
    const { workspace } = useWorkspace();
    const blank = useBlankTemplate(workspace.id, channel);
    const rawCategory = params.get('categoria');
    const category: TemplateCategory = CATEGORIES.includes(rawCategory as TemplateCategory) ? (rawCategory as TemplateCategory) : 'marketing';
    const name = (params.get('nombre') ?? '').trim().slice(0, 160);
    const start = useMemo(
        (): TemplateDetail | null =>
            blank.data
                ? {
                      ...blank.data,
                      name,
                      category,
                      ...(channel === 'email' ? { body_mjml: BLANK_EMAIL_MJML } : {}),
                      ...(channel === 'sms' ? { body_text: '{{ tienda.nombre }}: ' } : {}),
                  }
                : null,
        [blank.data, name, category, channel],
    );

    if (blockedByError(blank)) {
        return (
            <>
                <EditorBack back={safeReturn(params.get('volver'))} />
                <ErrorState error={blank.error} onRetry={() => void blank.refetch()} />
            </>
        );
    }
    return start ? <TemplateEditor template={start} /> : <EditorSkeleton />;
}

const CHOICES: { channel: TemplateChannel; icon: typeof Mail; tone: 'emerald' | 'sky' | 'violet' }[] = [
    { channel: 'whatsapp', icon: MessageCircle, tone: 'emerald' },
    { channel: 'email', icon: Mail, tone: 'sky' },
    { channel: 'sms', icon: Smartphone, tone: 'violet' },
];

/** ¿Por dónde va el mensaje? Cada opción abre su editor en blanco (con el mismo `volver`); al final, la galería. */
function ChooseChannel({ params }: { params: URLSearchParams }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const link = (channel: TemplateChannel) => {
        const next = new URLSearchParams(params);
        next.set('canal', channel);
        return `/w/${workspace.id}/plantillas/nueva?${next.toString()}`;
    };
    const rows = [
        ...CHOICES.map((c) => ({ key: c.channel, to: link(c.channel), icon: c.icon, tone: c.tone, title: t(`templates.channels.${c.channel}`), help: t(`templates.chooser.help.${c.channel}`) })),
        { key: 'gallery', to: `/w/${workspace.id}/plantillas?tab=galeria`, icon: LayoutTemplate, tone: 'slate' as const, title: t('templates.chooser.gallery'), help: t('templates.chooser.galleryHelp') },
    ];
    return (
        <>
            <PageHeader title={t('templates.chooser.title')} description={t('templates.chooser.description')} />
            <Card className="igr:max-w-2xl igr:overflow-hidden">
                <ul className="igr:divide-y">
                    {rows.map((row) => (
                        <li key={row.key}>
                            <Link to={row.to} className={cn(CARD_ROW, CARD_ROW_LINK)}>
                                <IconTile icon={row.icon} tone={row.tone} />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:text-body igr:font-medium igr:text-foreground">{row.title}</span>
                                    <span className="igr:block igr:text-support igr:text-muted-foreground">{row.help}</span>
                                </span>
                                <ArrowRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            </Link>
                        </li>
                    ))}
                </ul>
            </Card>
        </>
    );
}
