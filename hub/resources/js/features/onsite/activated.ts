import type { TFunction } from 'i18next';
import { toast } from '@/stores/toast';
import { isConversion } from './store';
import type { OnsiteOptions, WidgetDetail } from './types';

/**
 * Qué pasa de verdad al activar un widget (0.84.0): el hub no lo publica en un sitio cuyo plugin no lo sabe mostrar
 * (el chat, antes del 0.1.6; los de conversión en la tienda, antes del 0.1.18), así que «ya se muestra» solo se dice
 * cuando es cierto.
 */
export type AfterActivate =
    | { say: 'live' }
    /** Empieza más adelante (tiene fecha de inicio) o ya terminó. */
    | { say: 'later' }
    | { say: 'no_site' }
    /** Ninguno (`old`) o solo algunos (`some`) de sus sitios lo pueden mostrar con el plugin que tienen. */
    | { say: 'old' | 'some'; plugin: string; sites: string[] };

export function afterActivate(widget: Pick<WidgetDetail, 'kind' | 'site_id' | 'live'>, options: OnsiteOptions | undefined): AfterActivate {
    if (!widget.live) return { say: 'later' };
    if (!options) return { say: 'live' };
    const mine = options.sites.filter((s) => (widget.site_id === null || s.id === widget.site_id) && (s.status === 'connected' || s.status === 'degraded'));
    if (mine.length === 0) return { say: 'no_site' };
    const need =
        widget.kind === 'web_chat' && options.web_chat
            ? { plugin: options.web_chat.min_plugin, sites: options.web_chat.outdated_sites }
            : isConversion(widget.kind) && options.conversion_widgets
              ? { plugin: options.conversion_widgets.plugin, sites: options.conversion_widgets.old_sites }
              : null;
    const old = mine.filter((s) => need?.sites.some((o) => o.id === s.id));
    if (!need || old.length === 0) return { say: 'live' };
    return { say: old.length === mine.length ? 'old' : 'some', plugin: need.plugin, sites: old.map((s) => s.name) };
}

/** El aviso después de activar: en verde solo si ya se ve en el sitio. */
export function sayActivated(t: TFunction, widget: Pick<WidgetDetail, 'kind' | 'site_id' | 'live'>, options: OnsiteOptions | undefined): void {
    const after = afterActivate(widget, options);
    if (after.say === 'live') {
        toast.success(t('onsite.editor.activated'));
        return;
    }
    const sites = 'sites' in after ? { plugin: after.plugin, sites: after.sites.join(', ') } : {};
    toast.info(t(`onsite.editor.after.${after.say}.title`), t(`onsite.editor.after.${after.say}.body`, sites));
}
