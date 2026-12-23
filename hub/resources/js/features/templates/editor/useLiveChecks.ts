import { useMemo } from 'react';
import { useWorkspace } from '@/hooks/useWorkspace';
import { type TemplateCheck, type TemplateDetail, useWaSources } from '../api';
import { liveChecks, missingWaSlots } from '../content';
import type { Draft, WaMode } from './draft';

/**
 * La revisión rápida mientras se escribe, sin preguntarle al hub (0.84.0: la misma en Plantillas y en el mensaje de una campaña).
 * Un WhatsApp escrito aquí se revisa al enviarlo a Meta; uno que usa una aprobada, por los datos que le faltan.
 */
export function useLiveChecks(template: Pick<TemplateDetail, 'channel' | 'sms_limits'>, draft: Draft, waMode: WaMode): TemplateCheck[] {
    const { workspace } = useWorkspace();
    const { channel, sms_limits: smsLimits } = template;
    const sources = useWaSources(workspace.id, channel === 'whatsapp' && waMode === 'approved');
    const { wa_template_id: sourceId, variables, category, subject, preheader, body_text: text, body_html: html, body_mjml: mjml, sms_allow_multipart: smsAllowMultipart } = draft;
    return useMemo(() => {
        if (channel === 'whatsapp') {
            const source = waMode === 'write' ? undefined : sources.data?.find((s) => s.id === sourceId);
            return source && missingWaSlots(source.slots, variables).length > 0 ? [{ level: 'error', code: 'wa_variables_missing', message: '' }] : [];
        }
        return liveChecks({ channel, category, subject, preheader, body: channel === 'sms' ? text : (html ?? mjml), smsLimits, smsAllowMultipart });
    }, [channel, waMode, sources.data, sourceId, variables, category, subject, preheader, text, html, mjml, smsLimits, smsAllowMultipart]);
}
