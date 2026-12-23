import { RotateCcw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { useAudience } from './audience';
import { previewAddress, previewBody, previewHeight, previewPage, previewWidth, useWidgetPreview } from './livePreview';
import type { OnsiteOptions, WidgetDraft, WidgetKind } from './types';

/**
 * El sandbox del `iframe`: corre el paquete de los widgets (scripts) y deja enviar sus formularios (sin `allow-forms` el
 * navegador ni siquiera dispara el envío), pero sin el origen del panel (no lee su sesión ni sus cookies), sin ventanas
 * nuevas ni navegación arriba. La página del hub además apaga la red (`connect-src 'none'`) y simula los envíos.
 */
export const LIVE_PREVIEW_SANDBOX = 'allow-scripts allow-forms';

/**
 * Vista previa fiel de un widget (W1, 0.30.0): el borrador sin guardar pintado por el hub con los mismos paquetes del
 * plugin (`igr-widgets.js` e `igr-w-*.js`) sobre una ficha de producto de ejemplo, en el ancho del celular o de la
 * laptop. Se puede usar como en la tienda (escribir, girar, responder): nada sale de la vista previa. Mientras se
 * escribe se vuelve a pedir a los 450 ms; un borrador que no se puede guardar deja la última vista buena con el motivo.
 */
export function LivePreview({
    widgetId,
    kind,
    draft,
    variant,
    device,
    options,
}: {
    widgetId: string;
    kind: WidgetKind;
    draft: WidgetDraft;
    variant: number;
    device: PreviewDevice;
    options: OnsiteOptions | undefined;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { mutate } = useWidgetPreview(workspace.id, widgetId);
    // Un negocio sin tienda ve su formulario sobre la portada de un negocio de servicios (0.61.0).
    const page = previewPage(useAudience());
    const [html, setHtml] = useState<string | null>(null);
    const [missing, setMissing] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [failed, setFailed] = useState(false);
    // Volver a empezar: el mismo HTML en un iframe nuevo (el widget se muestra otra vez desde el principio).
    const [round, setRound] = useState(0);
    const latest = useRef(0);
    const first = useRef(true);
    const request = JSON.stringify(previewBody(draft, variant, page));

    useEffect(() => {
        const run = () => {
            const n = ++latest.current;
            mutate(JSON.parse(request) as ReturnType<typeof previewBody>, {
                onSuccess: (r) => {
                    if (n !== latest.current) return;
                    setFailed(false);
                    setProblem(null);
                    setMissing(r.html === null);
                    if (r.html !== null) setHtml(r.html);
                },
                onError: (error) => {
                    if (n !== latest.current) return;
                    if (isApiError(error, 'validation')) setProblem(errorMessage(error, t));
                    else setFailed(true);
                },
            });
        };
        const delay = first.current ? 0 : 450;
        first.current = false;
        const timer = window.setTimeout(run, delay);
        return () => window.clearTimeout(timer);
    }, [request, mutate, t]);

    const height = previewHeight(device);
    const kindName = t(`onsite.kinds.${kind}.name`);
    return (
        <div className="igr:space-y-2">
            <DeviceFrame device={device} label={t('onsite.preview.aria', { kind: kindName })} url={previewAddress(options, draft.site_id, page)} height={height}>
                {missing ? (
                    <div className="igr:flex igr:h-full igr:items-center igr:p-4" style={{ height }}>
                        <Callout tone="warning" title={t('onsite.preview.live.missingTitle')}>
                            {t('onsite.preview.live.missing')}
                        </Callout>
                    </div>
                ) : html === null ? (
                    <div className="igr:flex igr:h-full igr:items-center igr:justify-center igr:p-6" style={{ height }}>
                        {failed ? (
                            <Callout tone="warning">{t('onsite.preview.live.failed')}</Callout>
                        ) : (
                            <span className="igr:size-8 igr:animate-pulse igr:rounded-full igr:bg-primary/30" role="status" aria-label={t('onsite.preview.live.loading')} />
                        )}
                    </div>
                ) : (
                    <PagePreviewFrame
                        key={round}
                        device={device}
                        title={t('onsite.preview.aria', { kind: kindName })}
                        srcDoc={html}
                        height={height}
                        virtualWidth={previewWidth(device)}
                        sandbox={LIVE_PREVIEW_SANDBOX}
                    />
                )}
            </DeviceFrame>
            {problem ? <Callout tone="warning" title={t('onsite.preview.live.invalid')}>{problem}</Callout> : null}
            {failed && html !== null ? <Callout tone="warning">{t('onsite.preview.live.failed')}</Callout> : null}
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                <p className="igr:min-w-0 igr:flex-1 igr:text-caption igr:text-muted-foreground">{t('onsite.preview.live.note')}</p>
                {html !== null && !missing ? (
                    <Button size="sm" variant="ghost" onClick={() => setRound((r) => r + 1)}>
                        <RotateCcw aria-hidden />
                        {t('onsite.preview.live.restart')}
                    </Button>
                ) : null}
            </div>
        </div>
    );
}
