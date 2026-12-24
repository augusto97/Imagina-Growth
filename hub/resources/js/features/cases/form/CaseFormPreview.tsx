import { Monitor, Smartphone } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { SegmentedControl } from '@/components/ui/segmented';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useCaseFormActions } from './api';
import type { CaseFormPreviewUrls, CaseFormValues } from './types';

/**
 * La vista previa en vivo: la página y un caso de ejemplo con lo que está sin guardar, en celular o en computador. El marco no corre scripts ni
 * envía formularios: desde aquí no se abre ningún caso.
 */
export function CaseFormPreview({ values, address }: { values: CaseFormValues; address: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { preview } = useCaseFormActions(workspace.id);
    const [device, setDevice] = useState<PreviewDevice>('mobile');
    const [what, setWhat] = useState<'form' | 'case'>('form');
    const [urls, setUrls] = useState<CaseFormPreviewUrls | null>(null);
    const draft = useDebounced(JSON.stringify(values), 700);
    const mutate = preview.mutate;
    const load = (json: string) => mutate(JSON.parse(json) as CaseFormValues, { onSuccess: setUrls });

    useEffect(() => {
        mutate(JSON.parse(draft) as CaseFormValues, { onSuccess: setUrls });
    }, [draft, mutate]);

    const src = urls === null ? null : what === 'form' ? urls.url : urls.sample_url;
    const height = device === 'mobile' ? 600 : 520;
    return (
        <aside className="igr:min-w-0 igr:space-y-3 igr:xl:sticky igr:xl:top-4" aria-label={t('casesForm.preview.title')}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <h2 className="igr:mr-auto igr:text-body igr:font-semibold">{t('casesForm.preview.title')}</h2>
                <SegmentedControl
                    size="sm"
                    label={t('casesForm.preview.what')}
                    value={what}
                    onChange={setWhat}
                    options={[
                        { value: 'form', label: t('casesForm.preview.form') },
                        { value: 'case', label: t('casesForm.preview.case') },
                    ]}
                />
                <SegmentedControl
                    size="sm"
                    iconOnly
                    label={t('casesForm.preview.device')}
                    value={device}
                    onChange={setDevice}
                    options={[
                        { value: 'mobile', label: t('casesForm.preview.mobile'), icon: Smartphone },
                        { value: 'desktop', label: t('casesForm.preview.desktop'), icon: Monitor },
                    ]}
                />
            </div>
            <DeviceFrame device={device} label={t('casesForm.preview.title')} url={address.replace(/^https?:\/\//, '')} height={height}>
                {src !== null ? (
                    <PagePreviewFrame key={src} device={device} title={t(`casesForm.preview.${what}`)} src={src} height={height} />
                ) : (
                    <div className="igr:grid igr:place-items-center igr:gap-3 igr:bg-white igr:p-6 igr:text-center igr:text-support igr:text-slate-600" style={{ height }}>
                        {preview.isError ? (
                            <div>
                                <p>{t('casesForm.preview.failed')}</p>
                                <Button size="sm" variant="outline" className="igr:mt-3" onClick={() => load(draft)}>
                                    {t('common.retry')}
                                </Button>
                            </div>
                        ) : (
                            <span role="status" aria-label={t('casesForm.preview.loading')} className="igr:size-5 igr:animate-spin igr:rounded-full igr:border-2 igr:border-slate-300 igr:border-t-slate-600" />
                        )}
                    </div>
                )}
            </DeviceFrame>
            <p className="igr:text-caption igr:text-muted-foreground">{t('casesForm.preview.help')}</p>
        </aside>
    );
}
