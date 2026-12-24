import { type ReactNode, Suspense, lazy, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { TOUCH_LINE } from '@/components/ui/touch';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { emptyCase, type TestCaseInput } from '@/features/agent/quality';
import { useDraftTestFromChat } from '@/features/agent/qualityApi';
import { ScoreBadge } from '@/features/agent/ScoreBadge';
import { errorMessage } from '@/features/contacts/errors';
import { openScore } from './quality/store';
import type { ConversationDetail } from './types';

/* El editor de casos se baja solo al usarlo: la bandeja no carga el estudio del agente. */
const TestCaseDialog = lazy(() => import('@/features/agent/TestCases').then((m) => ({ default: m.TestCaseDialog })));

/**
 * La nota del chat (0.18.0, inteligencia.md §6.15) con su motivo y su tema. Desde la 0.88.0, quien la puede ver abre de ahí su detalle (la
 * frase que la explica y qué hacer con ella); los demás ven de qué fue el chat. `title`: al lado del nombre, en el computador; en el celular
 * va plegada con la relación y las etiquetas.
 */
export function ChatQuality({ c, title = false }: { c: ConversationDetail; title?: boolean }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const q = c.quality ?? null;
    if (!q || title === phone) return null;
    const topic = q.topic ? (
        <Badge variant="outline" className="igr:min-w-0 igr:truncate igr:md:@max-2xl:hidden">
            {q.topic.name}
        </Badge>
    ) : null;
    if (q.score === null) return topic;
    const counts = q.counted !== false;
    const about = counts ? q.reason : t('inboxQuality.item.off');
    const inside = (
        <>
            <ScoreBadge score={q.score} reason={q.reason} className={cn('igr:h-6', !counts && 'igr:bg-muted igr:text-muted-foreground')} />
            {topic}
            {about ? <span className="igr:max-w-72 igr:truncate igr:text-muted-foreground igr:@max-5xl:hidden">{about}</span> : null}
        </>
    );
    const box = 'igr:inline-flex igr:max-w-full igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption';
    return q.opens ? (
        <button
            type="button"
            title={q.reason ?? undefined}
            onClick={() => openScore(q.id)}
            className={cn(box, TOUCH_LINE, 'igr:rounded-md igr:transition-opacity igr:outline-none igr:hover:opacity-80 igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}
        >
            {inside}
            <span className="igr:sr-only">{t('inboxQuality.item.see')}</span>
        </button>
    ) : (
        <span className={box} title={q.reason ?? undefined}>
            {inside}
        </span>
    );
}

/**
 * «Guardar como caso de prueba» (quien administra la bandeja; desde la 0.27.0 en el menú «Más» del chat): la IA arma el
 * caso con lo que escribió el cliente, sin sus datos, y se revisa en el editor antes de guardar. `dialog` va montado
 * fuera del menú, que se cierra al elegir.
 */
export function useTestFromChat(c: ConversationDetail): { start: () => void; pending: boolean; dialog: ReactNode } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const draft = useDraftTestFromChat(workspace.id);
    const [testCase, setTestCase] = useState<TestCaseInput | null>(null);
    const start = () =>
        draft.mutate(
            { conversation: c.id },
            {
                onSuccess: (r) => setTestCase({ ...emptyCase(), ...r.draft, origin: 'chat', conversation: r.draft.conversation }),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const dialog = testCase ? (
        <Suspense fallback={null}>
            <TestCaseDialog open onOpenChange={(o) => (o ? null : setTestCase(null))} initial={testCase} />
        </Suspense>
    ) : null;
    return { start, pending: draft.isPending, dialog };
}
