import { Mail } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { MissingState } from '@/features/campaigns/MissingState';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { useTemplate } from './api';
import { EditorBack } from './editor/EditorHeader';
import { TemplateEditor } from './editor/TemplateEditor';
import { safeReturn } from './returnTo';

/** Una plantilla guardada, en su editor: correo (arrastrar y soltar), SMS o WhatsApp (el mensaje con su burbuja y el envío a Meta). */
export function TemplateEditorPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { templateId = '' } = useParams();
    const template = useTemplate(workspace.id, templateId);
    const [reloads, setReloads] = useState(0);

    if (blockedByError(template)) {
        return isApiError(template.error, 'not_found') ? (
            <MissingState
                icon={Mail}
                title={t('templates.editor.notFoundTitle')}
                description={t('templates.editor.notFoundHelp')}
                backTo={`/w/${workspace.id}/plantillas`}
                backLabel={t('templates.editor.backToList')}
                extra={
                    <Button asChild variant="outline">
                        <Link to={`/w/${workspace.id}/plantillas/nueva`}>{t('templates.new')}</Link>
                    </Button>
                }
            />
        ) : (
            <>
                <EditorBack back={null} />
                <ErrorState error={template.error} onRetry={() => void template.refetch()} />
            </>
        );
    }
    if (template.isPending) return <EditorSkeleton />;
    return (
        <>
            <StaleLine query={template} />
            <TemplateEditor
                key={`${template.data.id}:${reloads}`}
                template={template.data}
                onReload={async () => {
                    await template.refetch();
                    setReloads((n) => n + 1);
                }}
            />
        </>
    );
}

/** Mientras carga: el nombre, su línea y el cuerpo, con la forma que van a tener. */
export function EditorSkeleton() {
    const { t } = useTranslation();
    const [params] = useSearchParams();
    return (
        <>
            <EditorBack back={safeReturn(params.get('volver'))} />
            <p className="igr:sr-only" role="status">
                {t('common.loading')}
            </p>
            <div className="igr:mb-4 igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:justify-between" aria-hidden>
                <div className="igr:space-y-2.5">
                    <Skeleton className="igr:h-7 igr:w-72 igr:max-w-full" />
                    <Skeleton className="igr:h-5 igr:w-52" />
                </div>
                <Skeleton className="igr:h-9 igr:w-full igr:lg:w-72" />
            </div>
            <Skeleton className="igr:h-[560px] igr:rounded-xl" />
        </>
    );
}
