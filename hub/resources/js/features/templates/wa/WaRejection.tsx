import { Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { copilotError } from '@/features/copilot/CopilotDialog';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import type { TemplateCategory, TemplateSummary } from '../api';
import { useWriteWhatsApp } from './api';
import { aiText } from './WaComposer';

/**
 * El rechazo de Meta en palabras, qué cambiar y «Corregir con IA» (0.28.0, M2): la IA reescribe el texto con el motivo,
 * conservando los datos y las cifras que ya tenía (no inventa otras), y el texto nuevo llega al editor para revisarlo.
 */
export function WaRejection({ template, bodyText, category, onFix, canEdit, title }: { template: Pick<TemplateSummary, 'wa_rejected_text' | 'wa_rejected_advice' | 'wa_rejected_reason'>; bodyText: string; category: TemplateCategory; onFix: (text: string) => void; canEdit: boolean; title?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canAi = useCan('useAi');
    const write = useWriteWhatsApp(workspace.id);
    const reason = template.wa_rejected_text ?? template.wa_rejected_reason ?? t('templates.wa.rejection.noReason');
    const fix = () =>
        write.mutate(
            { goal: t('templates.wa.rejection.goal'), category: category === 'marketing' ? 'marketing' : 'utility', fix_text: bodyText, fix_reason: reason },
            {
                onSuccess: (res) => {
                    onFix(aiText(res));
                    toast.success(t('templates.wa.rejection.fixed'));
                },
                onError: (e) => toast.error(copilotError(e, t('templates.wa.compose.aiFailed'))),
            },
        );
    return (
        <Callout
            tone="danger"
            title={title ?? t('templates.wa.rejection.title', { reason })}
            action={
                canEdit && canAi && bodyText.trim() !== '' ? (
                    <Button size="sm" variant="outline" loading={write.isPending} onClick={fix}>
                        <Sparkles />
                        {t('templates.wa.rejection.fix')}
                    </Button>
                ) : null
            }
        >
            {title ? `${reason} ` : null}
            {template.wa_rejected_advice ?? t('templates.wa.rejection.generic')}
        </Callout>
    );
}
