import { useWorkspace } from '@/hooks/useWorkspace';
import { useAgentLessons, useAgentProposals, useAgentQuestions } from './api';
import { useKnowledge } from './knowledgeApi';
import type { ReviewCounts } from './logic';
import { useProcedures } from './proceduresApi';
import { useExperience } from './qualityApi';

/**
 * Lo que espera tu respuesta (para el número del menú y el resumen). Null mientras carga. Va aparte de `Review.tsx`
 * (0.42.0) para que el estudio cuente lo pendiente sin bajar «Por revisar» hasta que se abre.
 */
export function useReviewCounts(enabled: boolean): ReviewCounts | null {
    const { workspace } = useWorkspace();
    const questions = useAgentQuestions(workspace.id, 'pending', enabled);
    const proposals = useAgentProposals(workspace.id, 'pending', enabled);
    const lessons = useAgentLessons(workspace.id, enabled);
    const knowledge = useKnowledge(workspace.id, enabled);
    const procedures = useProcedures(workspace.id, enabled);
    const experience = useExperience(workspace.id, enabled);
    if (!questions.data && !proposals.data && !lessons.data && !knowledge.data && !procedures.data && !experience.data) return null;
    return {
        preguntas: questions.data?.counts.pending ?? 0,
        orden: proposals.data?.counts.pending ?? 0,
        reglas: lessons.data?.counts.pending ?? 0,
        vacios: knowledge.data?.gaps_open ?? 0,
        procedimientos: procedures.data?.suggestions ?? 0,
        experiencia: experience.data?.counts.pending ?? 0,
    };
}
