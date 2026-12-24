import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { ErrorState } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useChatActions } from './api';
import { actionItems, blockKey, shortName } from './chatActions';
import type { ChatActions, ChatTaskKind, ConversationDetail, StartChatTask } from './types';

/* Lo que comparten «Agendar una cita» y «Pedir datos» (0.79.0): cargar, por qué no se puede, quién sigue y la vista previa. */

/** Un título con su control: los pasos del diálogo. */
export function Step({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <fieldset className="igr:min-w-0 igr:space-y-1.5">
            <legend className="igr:text-support igr:font-medium">{title}</legend>
            {children}
        </fieldset>
    );
}

/** Quién sigue al terminar. Con el agente apagado siempre vuelve a quien la inicia, así que no se pregunta. */
export function AfterStep({ ai, value, onChange }: { ai: boolean; value: StartChatTask['after']; onChange: (value: StartChatTask['after']) => void }) {
    const { t } = useTranslation();
    if (!ai) return null;
    return (
        <Step title={t('chatActions.start.after')}>
            <SegmentedControl
                size="sm"
                className="igr:flex-wrap"
                label={t('chatActions.start.after')}
                value={value}
                onChange={onChange}
                options={[
                    { value: 'team', label: t('chatActions.start.afterTeam') },
                    { value: 'ai', label: t('chatActions.start.afterAi') },
                ]}
            />
        </Step>
    );
}

/** El primer mensaje, como le va a llegar. */
export function FirstMessage({ text }: { text: string | null | undefined }) {
    const { t } = useTranslation();
    if (!text) return null;
    return (
        <div className="igr:rounded-xl igr:bg-muted/60 igr:p-3" data-testid="first-message">
            <p className="igr:text-caption igr:text-muted-foreground">{t('chatActions.start.preview')}</p>
            <p className="igr:mt-1 igr:text-support igr:break-words igr:whitespace-pre-wrap">{text}</p>
        </div>
    );
}

/**
 * Lo que se puede hacer en este chat, recién pedido: mientras llega, el esqueleto; si la acción no se puede (se abrió con el
 * atajo antes de saberlo, o alguien se adelantó), el porqué en vez del formulario.
 */
export function StartGate({ c, kind, children }: { c: ConversationDetail; kind: ChatTaskKind | 'identity'; children: (data: ChatActions, name: string) => React.ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useChatActions(workspace.id, c.id, true);
    if (query.isPending) {
        return (
            <div className="igr:space-y-2" aria-busy>
                <Skeleton className="igr:h-14" />
                <Skeleton className="igr:h-14" />
                <Skeleton className="igr:h-9 igr:w-2/3" />
            </div>
        );
    }
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    const item = actionItems(query.data, { charges: false, forms: false, task: c.task }).find((i) => i.key === kind);
    if (!item?.available) return <Callout tone="warning">{t(blockKey({ reason: item?.reason ?? 'unsupported', by: item?.by ?? null }), { name: item?.by ?? '' })}</Callout>;
    return <>{children(query.data, shortName(c.contact?.name) ?? t('chatActions.somePerson'))}</>;
}
