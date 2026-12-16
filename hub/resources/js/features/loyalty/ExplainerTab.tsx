import { Copy, FileText, Megaphone, Monitor, Smartphone } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Callout } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { EmptyState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { readableOn } from '@/lib/brand';
import { toast } from '@/stores/toast';
import type { Explainer, LoyaltyOverview } from './types';

/** El texto plano de la página del programa (para copiarlo a otra página o a un correo). */
export function explainerText(e: Explainer): string {
    return [e.title, '', e.intro, ...e.sections.flatMap((s) => ['', s.title, ...s.items.map((i) => `• ${i}`)])].join('\n');
}

/**
 * La página explicativa que se genera sola con las reglas y que la tienda muestra a sus clientes (`[igr_program]`), tal
 * como se ve en la tienda, en el computador o en el celular (0.61.0); a un lado, cómo copiarla o ponerla en otra página.
 */
export function ExplainerTab({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [device, setDevice] = useState<PreviewDevice>('desktop');
    const e = data.explainer;
    if (e === null) {
        return <EmptyState icon={FileText} title={t('loyalty.explainer.emptyTitle')} description={t('loyalty.explainer.emptyHelp')} bordered />;
    }
    const color = workspace.brand_kit?.color ?? '#4F46E5';
    const ink = readableOn(color);
    const copy = () => {
        void navigator.clipboard.writeText(explainerText(e)).then(
            () => toast.success(t('loyalty.explainer.copied')),
            () => toast.error(t('errors.generic')),
        );
    };
    const sections = e.sections.filter((s) => s.items.length > 0);

    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_22rem]">
            <div className="igr:min-w-0 igr:space-y-3">
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                    <h2 className="igr:text-[13px] igr:font-semibold">{t('loyalty.explainer.previewTitle')}</h2>
                    <SegmentedControl
                        size="sm"
                        iconOnly
                        label={t('loyalty.preview.device')}
                        value={device}
                        onChange={setDevice}
                        options={[
                            { value: 'desktop', label: t('loyalty.preview.desktop'), icon: Monitor },
                            { value: 'mobile', label: t('loyalty.preview.mobile'), icon: Smartphone },
                        ]}
                    />
                </div>
                <DeviceFrame device={device} label={t('loyalty.explainer.previewTitle')} url={t('loyalty.explainer.url')} height={device === 'mobile' ? 600 : 640}>
                    <article className="igr:bg-white igr:text-[#111827]" style={{ fontFamily: 'system-ui, -apple-system, Segoe UI, Roboto, sans-serif' }} data-testid="explainer-preview">
                        <div className={device === 'mobile' ? 'igr:space-y-4 igr:p-4' : 'igr:mx-auto igr:max-w-2xl igr:space-y-4 igr:px-8 igr:py-8'}>
                            <div>
                                <h3 className={device === 'mobile' ? 'igr:text-[20px] igr:font-bold igr:leading-tight' : 'igr:text-[26px] igr:font-bold igr:leading-tight'}>{e.title}</h3>
                                <p className="igr:mt-2 igr:text-[14px] igr:text-[#374151]">{e.intro}</p>
                                <p className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-2">
                                    <span className="igr:rounded-lg igr:px-4 igr:py-2 igr:text-[13px] igr:font-semibold" style={{ background: color, color: ink }}>
                                        {t('loyalty.explainer.create')}
                                    </span>
                                    <span className="igr:rounded-lg igr:border igr:px-4 igr:py-2 igr:text-[13px] igr:font-semibold" style={{ borderColor: color, color }}>
                                        {t('loyalty.explainer.login')}
                                    </span>
                                </p>
                            </div>
                            {sections.map((s) => (
                                <section key={s.key} className="igr:rounded-xl igr:border igr:border-[#e5e7eb] igr:p-4">
                                    <h4 className="igr:text-[15px] igr:font-semibold">{s.title}</h4>
                                    <ul className="igr:mt-1.5 igr:list-disc igr:space-y-1 igr:pl-5 igr:text-[13px] igr:text-[#374151]">
                                        {s.items.map((item, i) => (
                                            <li key={i}>{item}</li>
                                        ))}
                                    </ul>
                                </section>
                            ))}
                        </div>
                    </article>
                </DeviceFrame>
            </div>
            <aside className="igr:space-y-4 igr:xl:sticky igr:xl:top-4">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('loyalty.explainer.title')}</CardTitle>
                        <CardDescription>{t('loyalty.explainer.help')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        <CopyField label={t('loyalty.storefront.codes.program.label')} value="[igr_program]" mono hint={t('loyalty.storefront.codes.program.hint')} />
                        <Button variant="outline" size="sm" onClick={copy}>
                            <Copy />
                            {t('loyalty.explainer.copy')}
                        </Button>
                    </CardContent>
                </Card>
                <Callout tone="info" icon={Megaphone} title={t('loyalty.explainer.shareTitle')}>
                    {t('loyalty.explainer.shareHelp')}
                </Callout>
            </aside>
        </div>
    );
}
