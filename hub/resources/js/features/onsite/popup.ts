/* Popup al nivel de Privy (0.30.0, W3 y W4): lógica pura del editor, igual que `WidgetSchema` del hub. */
import { isPrizes } from './model';
import type { CouponConfig, OnsiteOptions, WhatsAppClaim, WidgetContent, WidgetKind } from './types';

/** Los diálogos con «No, gracias» (`WidgetSchema::DECLINE_KINDS`). */
export const DECLINE_KINDS: readonly WidgetKind[] = ['popup', 'two_step', 'referral_welcome', 'spin_wheel', 'teaser'];
/** Los que pueden ofrecer «Recíbelo por WhatsApp» (`WidgetSchema::CLAIM_KINDS`). */
export const CLAIM_KINDS: readonly WidgetKind[] = ['popup', 'teaser', 'spin_wheel'];

export function hasDecline(kind: WidgetKind): boolean {
    return DECLINE_KINDS.includes(kind);
}

/** ¿Da cupón o premio? La ruleta, si algún premio trae cupón; los demás, con el regalo encendido (`WidgetSchema::givesCoupon`). */
export function givesCoupon(config: CouponConfig): boolean {
    return isPrizes(config) ? config.prizes.some((p) => p.coupon !== null) : config.enabled;
}

/**
 * Qué muestra el editor de «Recíbelo por WhatsApp»: nada en los tipos que no lo llevan, por qué no se puede (sin cupón
 * o sin un WhatsApp que reciba los mensajes en la plataforma) o el formulario.
 */
export type ClaimState = 'hidden' | 'no_coupon' | 'no_whatsapp' | 'ready';

export function claimState(kind: WidgetKind, config: CouponConfig, hasWhatsapp: boolean | undefined): ClaimState {
    if (!CLAIM_KINDS.includes(kind)) return 'hidden';
    if (!givesCoupon(config)) return 'no_coupon';
    return hasWhatsapp ? 'ready' : 'no_whatsapp';
}

/** Lo guardado o, en un widget de antes, apagado: el hub completa el botón y el mensaje vacíos con los de fábrica. */
export function claimOf(content: WidgetContent): WhatsAppClaim {
    const c = content.whatsapp_claim;
    return { enabled: c?.enabled ?? false, label: c?.label ?? '', text: c?.text ?? '' };
}

/**
 * El aviso de plugin viejo de un widget de la tienda: el popup nuevo llega con `popup_widgets` (0.1.10) y los sitios con
 * un plugin anterior a ese ya incluyen los de antes de la 0.1.9, así que en los diálogos manda ese; en los demás, el de
 * la 0.1.9.
 */
export function pluginNotice(
    kind: WidgetKind,
    options: OnsiteOptions | undefined,
    siteId: string | null,
): { popup: boolean; plugin: string; sites: { id: string; name: string; plugin_version: string | null }[] } | null {
    const mine = (s: { id: string }) => siteId === null || s.id === siteId;
    const popup = hasDecline(kind) ? options?.popup_widgets : undefined;
    const popupSites = (popup?.old_sites ?? []).filter(mine);
    if (popup && popupSites.length > 0) return { popup: true, plugin: popup.plugin, sites: popupSites };
    const store = options?.store_widgets;
    const sites = (store?.old_sites ?? []).filter(mine);
    return store && sites.length > 0 ? { popup: false, plugin: store.plugin, sites } : null;
}
