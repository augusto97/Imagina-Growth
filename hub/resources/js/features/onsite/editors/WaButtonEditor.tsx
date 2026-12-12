import { Link } from 'react-router';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { describeHours } from '@/features/settings/hours';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { OnsiteOptions, WaContent } from '../types';
import { callOldSites, callsOffered, shortHour, WA_DEFAULTS, waColors, waGreetings, waHours, waOldSites, waProductSample } from '../waButton';
import { Check, Field } from './fields';

/**
 * El botón de WhatsApp con contexto (0.30.0, revisión de módulos W9): el color (verde de WhatsApp o tu marca), el saludo
 * según tu horario y el texto de la ficha de producto. Lo calcula el hub en `widgets.json` y lo pinta el plugin 0.1.10.
 */
export function WaButtonEditor({ wa, options, onChange }: { wa: WaContent | undefined; options: OnsiteOptions | undefined; onChange: (patch: Partial<WaContent>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const info = options?.wa_button;
    const colors = waColors(wa, info);
    const hours = waHours(info);
    const when = t('onsite.waButton.tomorrowAt', { hour: shortHour(hours.start) });
    const greetings = waGreetings(wa, when);
    const settings = `/w/${workspace.id}/ajustes`;

    return (
        <div className="igr:space-y-4">
            <div className="igr:space-y-1.5">
                <p className="igr:text-sm igr:font-medium">{t('onsite.waButton.color')}</p>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                        <SegmentedControl
                            label={t('onsite.waButton.color')}
                            value={wa?.color === 'brand' ? 'brand' : 'whatsapp'}
                            onChange={(color) => onChange({ color })}
                            options={[
                                { value: 'whatsapp', label: t('onsite.waButton.colors.whatsapp') },
                                { value: 'brand', label: t('onsite.waButton.colors.brand') },
                            ]}
                        />
                        <span className="igr:inline-flex igr:items-center igr:rounded-full igr:px-3 igr:py-1.5 igr:text-xs igr:font-semibold igr:shadow-sm" style={{ background: colors.bg, color: colors.fg }} data-testid="wa-swatch">
                            {t('onsite.waButton.sample')}
                        </span>
                </div>
                <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.waButton.colorHelp')}</p>
            </div>
            {wa?.color === 'brand' && !info?.brand_color ? (
                <p className="igr:text-xs igr:text-muted-foreground">
                    {t('onsite.waButton.noBrand')}{' '}
                    <Link to={`${settings}#marca`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                        {t('onsite.waButton.setBrand')}
                    </Link>
                </p>
            ) : null}

            <div className="igr:space-y-3 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                <Check checked={Boolean(wa?.greeting)} onChange={(greeting) => onChange({ greeting })} help={t('onsite.waButton.greetingHelp')}>
                    {t('onsite.waButton.greeting')}
                </Check>
                {wa?.greeting ? (
                    <>
                        <p className="igr:text-xs igr:text-muted-foreground">
                            {hours.saved
                                ? t('onsite.waButton.hours', { schedule: describeHours(hours.hours, t, { holidays: true }) ?? '' })
                                : t('onsite.waButton.hoursDefault', { schedule: describeHours(hours.hours, t, { holidays: true }) ?? '' })}{' '}
                            <Link to={`${settings}#horario`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                {t('onsite.waButton.changeHours')}
                            </Link>
                        </p>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field label={t('onsite.waButton.openText')} help={t('onsite.waButton.openHelp')}>
                                {(id) => <Input id={id} value={wa.open_text ?? ''} placeholder={WA_DEFAULTS.open_text} maxLength={80} onChange={(e) => onChange({ open_text: e.target.value })} />}
                            </Field>
                            <Field label={t('onsite.waButton.closedText')} help={t('onsite.waButton.closedHelp', { when: '{cuando}', sample: greetings.closed })}>
                                {(id) => <Input id={id} value={wa.closed_text ?? ''} placeholder={WA_DEFAULTS.closed_text} maxLength={80} onChange={(e) => onChange({ closed_text: e.target.value })} />}
                            </Field>
                        </div>
                    </>
                ) : null}
            </div>

            <div className="igr:space-y-3 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                <Check checked={Boolean(wa?.product)} onChange={(product) => onChange({ product })} help={t('onsite.waButton.productHelp')}>
                    {t('onsite.waButton.product')}
                </Check>
                {wa?.product ? (
                    <Field
                        label={t('onsite.waButton.productText')}
                        help={t('onsite.waButton.productTextHelp', { product: '{producto}', url: '{url}', sample: waProductSample(wa, t('onsite.waButton.sampleProduct'), 'https://tutienda.com/producto') })}
                    >
                        {(id) => <Input id={id} value={wa.product_text ?? ''} placeholder={WA_DEFAULTS.product_text} maxLength={300} onChange={(e) => onChange({ product_text: e.target.value })} />}
                    </Field>
                ) : null}
            </div>

            {callsOffered(options, wa?.call) ? <CallOption on={Boolean(wa?.call)} options={options} onChange={(call) => onChange({ call })} help={t('onsite.waButton.callHelp')} /> : null}
        </div>
    );
}

/** «Llamar por WhatsApp» (0.36.0) en el botón flotante y en el chat de la web: la casilla y el aviso del plugin viejo. */
export function CallOption({ on, options, onChange, help, siteId = null }: { on: boolean; options: OnsiteOptions | undefined; onChange: (on: boolean) => void; help: string; siteId?: string | null }) {
    const { t } = useTranslation();
    const old = callOldSites(options, siteId);
    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-3">
            <Check checked={on} onChange={onChange} help={help}>
                {t('onsite.waButton.call')}
            </Check>
            {on && options?.calls?.available === false ? <p className="igr:text-xs igr:text-warning">{t('onsite.waButton.callOff')}</p> : null}
            {on && old.length > 0 ? <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.waButton.callOldPlugin', { version: options?.calls?.plugin ?? '', count: old.length })}</p> : null}
        </div>
    );
}

/** Los sitios con un plugin anterior al 0.1.10 muestran el botón de antes: verde, sin saludo ni producto. */
export function WaOldPlugin({ options, siteId }: { options: OnsiteOptions | undefined; siteId: string | null }) {
    const { t } = useTranslation();
    const info = options?.wa_button;
    const sites = waOldSites(info, siteId);
    if (!info || sites.length === 0) return null;
    return (
        <Callout tone="info" className="igr:mb-4" title={t('onsite.waButton.oldPlugin.title', { version: info.plugin })} action={<PluginDownloadButton size="sm" />}>
            <p>{t('onsite.waButton.oldPlugin.body', { count: sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {sites.map((s) => (
                    <li key={s.id}>{s.plugin_version ? t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version }) : t('onsite.webChat.outdated.siteUnknown', { name: s.name })}</li>
                ))}
            </ul>
        </Callout>
    );
}
