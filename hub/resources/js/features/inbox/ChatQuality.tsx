import { FlaskConical } from 'lucide-react';
import { Suspense, lazy, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { emptyCase, type TestCaseInput } from '@/features/agent/quality';
import { useDraftTestFromChat } from '@/features/agent/qualityApi';
import { ScoreBadge } from '@/features/agent/ScoreBadge';
import { errorMessage } from '@/features/contacts/errors';
import type { ConversationDetail } from './types';

/* El editor de casos se baja solo al usarlo: la bandeja no carga el estudio del agente. */
const TestCaseDialog = lazy(() => import('@/features/agent/TestCases').then((m) => ({ default: m.TestCaseDialog })));

/**
 * La nota del chat (0.18.0, inteligencia.md §6.14) con su motivo y su tema, y «Guardar como caso de prueba» (quien
 * administra la bandeja): la IA arma el caso con lo que escribió el cliente, sin sus datos, y se revisa antes de guardar.
 */
export function ChatQuality({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const draft = useDraftTestFromChat(workspace.id);
    const [testCase, setTestCase] = useState<TestCaseInput | null>(null);
    const q = c.quality ?? null;
    return (
        <>
            {q ? (
                <span className="igr:inline-flex igr:max-w-full igr:min-w-0 igr:items-center igr:gap-1.5" title={q.reason ?? undefined}>
                    <ScoreBadge score={q.score} reason={q.reason} className="igr:h-6" />
                    {q.topic ? <Badge variant="outline">{q.topic.name}</Badge> : null}
                    {q.reason ? <span className="igr:max-w-72 igr:truncate igr:text-muted-foreground igr:max-lg:hidden">{q.reason}</span> : null}
                </span>
            ) : null}
            {canManage ? (
                <Button
                    size="sm"
                    variant="ghost"
                    className="igr:h-7 igr:text-xs"
                    loading={draft.isPending}
                    onClick={() =>
                        draft.mutate(
                            { conversation: c.id },
                            {
                                onSuccess: (r) => setTestCase({ ...emptyCase(), ...r.draft, origin: 'chat', conversation: r.draft.conversation }),
                                onError: (e) => toast.error(errorMessage(e, t)),
                            },
                        )
                    }
                >
                    <FlaskConical aria-hidden />
                    {t('inbox.chat.toTest')}
                </Button>
            ) : null}
            {testCase ? (
                <Suspense fallback={null}>
                    <TestCaseDialog open onOpenChange={(o) => (o ? null : setTestCase(null))} initial={testCase} />
                </Suspense>
            ) : null}
        </>
    );
}
