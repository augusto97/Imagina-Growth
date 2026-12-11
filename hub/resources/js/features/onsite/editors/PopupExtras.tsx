import { MessageCircle } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { Input } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { claimOf, claimState, hasDecline } from '../popup';
import type { WhatsAppClaim, WidgetContent, WidgetDraft, WidgetKind } from '../types';
import { Check, Field, Section } from './fields';

/** «No, gracias» de los diálogos (W4, 0.30.0): cierra y respeta la frecuencia; vacío, no se muestra. */
export function DeclineField({ kind, content, onChange }: { kind: WidgetKind; content: WidgetContent; onChange: (patch: Partial<WidgetContent>) => void }) {
    const { t } = useTranslation();
    if (!hasDecline(kind)) return null;
    return (
        <Field label={t('onsite.editor.content.decline')} help={t('onsite.editor.content.declineHelp')}>
            {(id) => <Input id={id} value={content.decline ?? ''} maxLength={60} placeholder={t('onsite.editor.content.declinePlaceholder')} onChange={(e) => onChange({ decline: e.target.value })} />}
        </Field>
    );
}

interface Props {
    kind: WidgetKind;
    draft: WidgetDraft;
    content: WidgetContent;
    /** Hay un WhatsApp que recibe los mensajes en la plataforma (`onsite/options` → `web_chat.has_whatsapp`). */
    hasWhatsapp: boolean | undefined;
    onChange: (patch: Partial<WidgetContent>) => void;
}

/**
 * «Recíbelo por WhatsApp» del popup, el teaser y la ruleta (W3, 0.30.0): el botón abre WhatsApp con el mensaje y el
 * cupón llega en el chat. Sin cupón o sin un WhatsApp conectado dice por qué no se puede.
 */
export function ClaimSection({ kind, draft, content, hasWhatsapp, onChange }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const state = claimState(kind, draft.coupon_config, hasWhatsapp);
    if (state === 'hidden') return null;
    const claim = claimOf(content);
    const wheel = kind === 'spin_wheel';
    const defaults = { label: t(wheel ? 'onsite.editor.claim.defaultLabelWheel' : 'onsite.editor.claim.defaultLabel'), text: t(wheel ? 'onsite.editor.claim.defaultTextWheel' : 'onsite.editor.claim.defaultText') };
    const setClaim = (patch: Partial<WhatsAppClaim>) => onChange({ whatsapp_claim: { ...claim, ...patch } });

    return (
        <Section title={t('onsite.editor.claim.title')} description={t('onsite.editor.claim.help')}>
            {state === 'no_coupon' ? (
                <Callout tone="neutral" icon={MessageCircle}>
                    {t(wheel ? 'onsite.editor.claim.noPrize' : 'onsite.editor.claim.noCoupon')}
                </Callout>
            ) : state === 'no_whatsapp' ? (
                <Callout tone="info" icon={MessageCircle} title={t('onsite.editor.claim.noWhatsappTitle')}>
                    <p>{t('onsite.editor.claim.noWhatsapp')}</p>
                    <Link className="igr:font-medium igr:underline" to={`/w/${workspace.id}/conexiones?tarjeta=whatsapp`}>
                        {t('onsite.editor.claim.connect')}
                    </Link>
                </Callout>
            ) : (
                <>
                    <Check
                        checked={claim.enabled}
                        help={t('onsite.editor.claim.enableHelp')}
                        onChange={(enabled) => setClaim(enabled ? { enabled, label: claim.label || defaults.label, text: claim.text || defaults.text } : { enabled })}
                    >
                        {t('onsite.editor.claim.enable')}
                    </Check>
                    {claim.enabled ? (
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field label={t('onsite.editor.claim.label')}>
                                {(id) => <Input id={id} value={claim.label} maxLength={40} placeholder={defaults.label} onChange={(e) => setClaim({ label: e.target.value })} />}
                            </Field>
                            <Field label={t('onsite.editor.claim.text')} help={t('onsite.editor.claim.textHelp')}>
                                {(id) => <Input id={id} value={claim.text} maxLength={200} placeholder={defaults.text} onChange={(e) => setClaim({ text: e.target.value })} />}
                            </Field>
                        </div>
                    ) : null}
                </>
            )}
        </Section>
    );
}
