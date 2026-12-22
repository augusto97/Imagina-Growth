import { SquareKanban, Target } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useChatBoards } from '@/features/boards/api';
import { CHAT_ROW, CHAT_SELECT, ChatBoards } from '@/features/boards/ChatBoards';
import { errorMessage } from '@/features/contacts/errors';
import { MoveDialog } from '@/features/leads/MoveDialog';
import type { Stage } from '@/features/leads/types';
import { toast } from '@/stores/toast';
import { canChangeStage, stageMove, stageOptions, useAddToFunnel, useChatLeadStage } from './funnel';
import type { PanelLead } from './types';

/**
 * «En qué va» (0.80.0): la etapa del embudo y los tableros juntos, arriba del perfil del chat. Queda a la vista aunque se
 * baje por el perfil, porque es lo que más se cambia mientras se atiende. Sin embudo ni tableros no ocupa lugar.
 */
export function ProgressCard({ conversationId, lead, offer }: { conversationId: string; lead: PanelLead | null; offer: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const boards = useChatBoards(workspace.id, conversationId);
    const hasBoards = Array.isArray(boards.data) && boards.data.length > 0;
    if (lead === null && !offer && !hasBoards) return null;
    return (
        <section aria-labelledby={`progress-${conversationId}`} className="igr:sticky igr:top-0 igr:z-10 igr:-mx-4 igr:max-h-[60vh] igr:space-y-2 igr:overflow-y-auto igr:border-y igr:bg-card igr:px-4 igr:py-3 igr:shadow-xs">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h3 id={`progress-${conversationId}`} className="igr:text-support igr:font-semibold">
                    {t('inbox.panel.progress')}
                </h3>
                {hasBoards ? (
                    <Link to={`/w/${workspace.id}/tableros`} className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-primary igr:hover:underline">
                        <SquareKanban className="igr:size-3" aria-hidden />
                        {t('boards.chat.open')}
                    </Link>
                ) : null}
            </div>
            {lead !== null ? <StageRow lead={lead} conversationId={conversationId} /> : offer ? <AddToFunnel conversationId={conversationId} /> : null}
            <ChatBoards conversationId={conversationId} />
        </section>
    );
}

/**
 * La etapa del lead desde el chat (0.41.0): una abierta cambia enseguida; ganado pide el valor y perdido el motivo, con el
 * mismo diálogo de Leads. Quien no puede abrir el lead la ve sin cambiarla.
 */
function StageRow({ lead, conversationId }: { lead: PanelLead; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useChatLeadStage(workspace.id, conversationId);
    const [asking, setAsking] = useState<Stage | null>(null);
    const apply = (stage: Stage, extra: { value?: string | null; lost_reason?: string | null } = {}) =>
        move.mutate(
            { id: lead.id, stage: stage.key, ...extra },
            {
                onSuccess: () => toast.success(t('inbox.panel.funnel.moved', { stage: stage.label })),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    if (!canChangeStage(lead)) {
        return (
            <div className={CHAT_ROW}>
                <span className="igr:text-muted-foreground">{t('inbox.panel.funnel.stage')}</span>
                <Badge variant="secondary" className="igr:justify-self-start">
                    {lead.stage_label}
                </Badge>
            </div>
        );
    }
    return (
        <div className={CHAT_ROW}>
            <label htmlFor={`lead-stage-${lead.id}`} className="igr:text-muted-foreground">
                {t('inbox.panel.funnel.stage')}
            </label>
            <Select
                id={`lead-stage-${lead.id}`}
                className={CHAT_SELECT}
                value={lead.stage}
                disabled={move.isPending}
                onChange={(e) => {
                    const next = stageMove(lead, e.target.value);
                    if (next.kind === 'direct') apply(next.stage);
                    if (next.kind === 'ask') setAsking(next.stage);
                }}
            >
                {stageOptions(lead).map((s) => (
                    <option key={s.key} value={s.key}>
                        {s.label}
                    </option>
                ))}
            </Select>
            {asking ? (
                <MoveDialog
                    stage={asking}
                    initialValue={null}
                    onCancel={() => setAsking(null)}
                    onConfirm={(extra) => {
                        apply(asking, extra);
                        setAsking(null);
                    }}
                />
            ) : null}
        </div>
    );
}

/** «Agregar al embudo» (0.41.0): sin lead abierto, crea el de esta persona para seguir su avance en Leads. */
function AddToFunnel({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddToFunnel(workspace.id, conversationId);
    return (
        <Button
            size="sm"
            variant="outline"
            className="igr:w-full"
            title={t('inbox.panel.funnel.help')}
            loading={add.isPending}
            onClick={() =>
                add.mutate(undefined, {
                    onSuccess: () => toast.success(t('inbox.panel.funnel.added')),
                    onError: (e) => toast.error(errorMessage(e, t)),
                })
            }
        >
            <Target />
            {t('inbox.panel.funnel.add')}
        </Button>
    );
}
