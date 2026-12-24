import { ArrowUpRight, Target } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PickMenu } from '@/components/ui/pick-menu';
import { SIDE_LINK, SideSection } from '@/components/ui/side-section';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useChatBoards } from '@/features/boards/api';
import { ChatBoards } from '@/features/boards/ChatBoards';
import { errorMessage } from '@/features/contacts/errors';
import { LeadNow } from '@/features/leads/close/LeadNow';
import { useStageMove } from '@/features/leads/useStageMove';
import { toast } from '@/stores/toast';
import { canChangeStage, stageOptions, useAddToFunnel } from './funnel';
import type { PanelLead } from './types';

/** De quién es el chat: para decir a quién se le hace y para saber si debe una cotización al anotar un pago (0.92.0). */
interface Person {
    id: string;
    name: string | null;
}

/**
 * «En qué va» (0.80.0): la etapa del embudo y los tableros juntos, arriba del perfil del chat. Queda a la vista aunque se
 * baje por el perfil, porque es lo que más se cambia mientras se atiende. Sin embudo ni tableros no ocupa lugar.
 */
export function ProgressCard({ conversationId, lead, offer, person }: { conversationId: string; lead: PanelLead | null; offer: boolean; person: Person }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const boards = useChatBoards(workspace.id, conversationId);
    const hasBoards = Array.isArray(boards.data) && boards.data.length > 0;
    if (lead === null && !offer && !hasBoards) return null;
    return (
        <SideSection
            title={t('inbox.panel.progress')}
            titleId={`progress-${conversationId}`}
            action={
                hasBoards ? (
                    <Link to={`/w/${workspace.id}/tableros`} className={cn(SIDE_LINK, 'igr:text-caption')}>
                        {t('boards.chat.open')}
                        <ArrowUpRight className="igr:size-3" aria-hidden />
                    </Link>
                ) : null
            }
            className="igr:sticky igr:top-0 igr:z-10 igr:max-h-[60vh] igr:overflow-y-auto igr:bg-card"
        >
            <div className="igr:space-y-2">
                {lead !== null ? <StageRow lead={lead} person={person} /> : offer ? <AddToFunnel conversationId={conversationId} /> : null}
                <ChatBoards conversationId={conversationId} />
            </div>
        </SideSection>
    );
}

/**
 * La etapa del lead desde el chat (0.41.0). Desde la 0.84.0 se mueve igual que en Leads (`useStageMove`): un menú que no cambia nada
 * hasta elegir, la pregunta que haga falta (el valor, el motivo, sacarlo de ganado) y «Deshacer». Quien no puede abrir el lead la ve
 * sin cambiarla. Debajo, en qué quedó y qué le falta de lo que pide su etapa (0.92.0).
 */
function StageRow({ lead, person }: { lead: PanelLead; person: Person }) {
    const { t } = useTranslation();
    const stages = stageOptions(lead);
    const move = useStageMove(stages);
    const movable = { ...lead, value: lead.value ?? null, won_at: lead.won_at ?? null, contact: { ...person, city: null } };
    if (!canChangeStage(lead)) {
        return (
            <>
                <div className="igr:grid igr:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] igr:items-center igr:gap-2">
                    <span className="igr:text-muted-foreground">{t('inbox.panel.funnel.stage')}</span>
                    <Badge variant="secondary" className="igr:justify-self-start">
                        {lead.stage_label}
                    </Badge>
                </div>
                <LeadNow lead={lead} name={person.name} inChat />
            </>
        );
    }
    return (
        <>
            <PickMenu
                layout="row"
                label={t('inbox.panel.funnel.stage')}
                value={lead.stage}
                disabled={move.busy}
                options={stages.map((s) => ({ value: s.key, label: s.label }))}
                onPick={(key) => {
                    const stage = stages.find((s) => s.key === key);
                    if (stage) move.request(movable, stage);
                }}
            />
            <LeadNow lead={lead} name={person.name} inChat onComplete={(asks) => move.complete(movable, asks)} />
            {move.dialog}
        </>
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
