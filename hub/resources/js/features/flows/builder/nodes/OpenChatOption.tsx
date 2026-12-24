import { useTranslation } from 'react-i18next';
import { Switch } from '@/components/ui/switch';
import { chatWhenOpen } from '../../catalog';
import type { FlowOptions, GraphNode, TemplateOption } from '../../types';

/**
 * «Con el chat abierto, como mensaje del chat» en el paso de WhatsApp (0.94.0, docs/diseno/reglas-y-ritmo.md §7). Solo con un número oficial: los
 * demás no usan plantillas. Si la plantilla elegida lleva algo que no existe en un mensaje del chat, se dice y el paso la manda como siempre.
 */
export function OpenChatOption({ node, template, options, readOnly, onChange }: { node: GraphNode; template: TemplateOption | undefined; options: FlowOptions; readOnly: boolean; onChange: (patch: Record<string, unknown>) => void }) {
    const { t } = useTranslation();
    const on = chatWhenOpen(node);
    const never = template?.chat_fits === false;
    if (!options.whatsapp?.official && (options.whatsapp_numbers ?? []).length === 0) return null;
    return (
        <Switch
            checked={on}
            disabled={readOnly || (never && !on)}
            onCheckedChange={(chat) => onChange({ chat_when_open: chat })}
            label={t('openChat.step.label')}
            description={never ? t('openChat.step.never') : t('openChat.step.help')}
        />
    );
}
