import { ExternalLink, Monitor, RotateCcw, Smartphone } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { SegmentedControl } from '@/components/ui/segmented';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useHelpPreview } from './api';
import type { HelpItem, HelpPage } from './types';

/** Se puede buscar y abrir cada respuesta; lo que lleva afuera (WhatsApp, la web) se abre en otra pestaña. No corre nada. */
const SANDBOX = 'allow-forms allow-popups allow-popups-to-escape-sandbox';

/** La página de verdad, publicada o no, al lado de lo que se cambia (0.91.0). En la vista previa nada se cuenta: ni búsquedas ni votos. */
export function Preview({ page, items }: { page: HelpPage; items: HelpItem[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [device, setDevice] = useState<PreviewDevice>('mobile');
    /** Cuántas veces se volvió al comienzo: la página se carga de nuevo. */
    const [turn, setTurn] = useState(0);
    // Subir un tema tres lugares seguidos la pinta una vez.
    const settings = useDebounced(page.settings, 600);
    const sign = items.filter((item) => item.state === 'on').map((item) => [item.id, item.topic, item.updated_at, item.lead.length].join());
    const preview = useHelpPreview(workspace.id, settings, sign.join('|'));
    const url = preview.data;
    const height = device === 'mobile' ? 600 : 520;
    const title = t('helpPage.preview.title');
    return (
        <aside className="igr:min-w-0 igr:space-y-3 igr:xl:sticky igr:xl:top-4" aria-label={title}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <h3 className="igr:mr-auto igr:text-heading igr:font-semibold">{title}</h3>
                {url ? (
                    <>
                        <Button type="button" variant="ghost" size="icon" className="igr:size-8" aria-label={t('helpPage.preview.home')} title={t('helpPage.preview.home')} onClick={() => setTurn(turn + 1)}>
                            <RotateCcw aria-hidden />
                        </Button>
                        <Button variant="ghost" size="icon" className="igr:size-8" asChild>
                            <a href={url} target="_blank" rel="noopener noreferrer" aria-label={t('helpPage.preview.open')} title={t('helpPage.preview.open')}>
                                <ExternalLink aria-hidden />
                            </a>
                        </Button>
                    </>
                ) : null}
                <SegmentedControl
                    size="sm"
                    iconOnly
                    label={t('helpPage.preview.device')}
                    value={device}
                    onChange={setDevice}
                    options={[
                        { value: 'mobile', label: t('helpPage.preview.mobile'), icon: Smartphone },
                        { value: 'desktop', label: t('helpPage.preview.desktop'), icon: Monitor },
                    ]}
                />
            </div>
            <DeviceFrame device={device} label={title} url={page.url.replace(/^https?:\/\//, '')} height={height}>
                {url ? (
                    <PagePreviewFrame key={`${url} ${turn}`} device={device} title={title} src={url} height={height} sandbox={SANDBOX} />
                ) : (
                    <div className="igr:grid igr:place-items-center igr:bg-white igr:px-6 igr:text-center igr:text-support igr:text-slate-600" style={{ height }}>
                        {blockedByError(preview) ? t('helpPage.preview.failed') : <span className="igr:size-5 igr:animate-spin igr:rounded-full igr:border-2 igr:border-slate-300 igr:border-t-slate-600" role="img" aria-label={t('helpPage.preview.loading')} />}
                    </div>
                )}
            </DeviceFrame>
            <p className="igr:text-caption igr:text-muted-foreground">{t('helpPage.preview.help')}</p>
        </aside>
    );
}
