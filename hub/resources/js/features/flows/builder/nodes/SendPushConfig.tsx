import { useTranslation } from 'react-i18next';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CountedField } from '@/features/onsite/push/PushFields';
import { NotificationPreviewPanel } from '@/features/onsite/push/PushPreview';
import { isHttpsUrl, nodeLimits, nodeLinks, pushNodeConfig, type PushLink } from '@/features/onsite/push/push';
import type { FlowOptions } from '../../types';

/*
 * Paso «Aviso del navegador» (`send_push`, 0.57.0): título (60), texto (140), a dónde lleva (el carrito, el producto, la
 * tienda o una dirección https) y cómo se ve en Android y en la computadora. Lo arma `SendPushHandler` con Liquid y lo
 * manda a la suscripción más nueva de la persona en el sitio del disparador; sin suscripción el paso se salta. Las
 * reglas son del servidor (`GraphValidator::pushConfig`, `SendPolicy`).
 */

type Config = Record<string, unknown>;

export function SendPushConfig({ nodeId, config, options, readOnly, onChange }: { nodeId: string; config: Config; options: FlowOptions; readOnly: boolean; onChange: (patch: Config) => void }) {
    const { t } = useTranslation();
    const option = options.nodes.find((n) => n.type === 'send_push');
    const limits = nodeLimits(option);
    const links = nodeLinks(option);
    const cfg = pushNodeConfig(config);
    const id = (name: string) => `node-${nodeId}-${name}`;
    const titlePlaceholder = t('flows.pushNode.titlePlaceholder');
    const bodyPlaceholder = t('flows.pushNode.bodyPlaceholder', { store: '{{ tienda.nombre }}' });
    const badUrl = cfg.link === 'url' && cfg.url.trim() !== '' && !isHttpsUrl(cfg.url);
    const setLink = (link: PushLink) => onChange(link === 'url' ? { link, url: cfg.url } : { link, url: undefined });

    return (
        <>
            <CountedField
                id={id('title')}
                label={t('flows.pushNode.title')}
                value={cfg.title}
                max={limits.title}
                disabled={readOnly}
                placeholder={titlePlaceholder}
                onChange={(title) => onChange({ title })}
            />
            <CountedField
                id={id('body')}
                label={t('flows.pushNode.body')}
                value={cfg.body}
                max={limits.body}
                multiline
                disabled={readOnly}
                placeholder={bodyPlaceholder}
                help={t('flows.pushNode.variables', { name: '{{ contacto.nombre }}', product: '{{ producto.nombre }}', store: '{{ tienda.nombre }}' })}
                onChange={(body) => onChange({ body })}
            />
            <div className="igr:space-y-1">
                <Label htmlFor={id('link')}>{t('flows.pushNode.link')}</Label>
                <Select id={id('link')} value={cfg.link} disabled={readOnly} onChange={(e) => setLink(e.target.value as PushLink)}>
                    {links.map((l) => (
                        <option key={l} value={l}>
                            {t(`flows.pushNode.links.${l}`)}
                        </option>
                    ))}
                </Select>
                <p className="igr:text-[11.5px] igr:text-muted-foreground">{t(`flows.pushNode.linkHelp.${cfg.link}`)}</p>
            </div>
            {cfg.link === 'url' ? (
                <div className="igr:space-y-1">
                    <Label htmlFor={id('url')}>{t('flows.pushNode.url')}</Label>
                    <Input
                        id={id('url')}
                        type="url"
                        inputMode="url"
                        placeholder="https://"
                        maxLength={2000}
                        value={cfg.url}
                        disabled={readOnly}
                        aria-invalid={badUrl ? true : undefined}
                        onChange={(e) => onChange({ url: e.target.value.trim() })}
                    />
                    {badUrl ? <p className="igr:text-[11.5px] igr:text-destructive">{t('flows.pushNode.urlInvalid')}</p> : null}
                </div>
            ) : null}
            <div className="igr:space-y-1.5">
                <p className="igr:text-[13px] igr:font-medium">{t('flows.pushNode.preview')}</p>
                <NotificationPreviewPanel title={cfg.title || titlePlaceholder} body={cfg.body || bodyPlaceholder} image={cfg.link === 'product'} limits={limits} />
            </div>
            <p className="igr:text-[11.5px] igr:text-muted-foreground">{t('flows.pushNode.rules')}</p>
        </>
    );
}
