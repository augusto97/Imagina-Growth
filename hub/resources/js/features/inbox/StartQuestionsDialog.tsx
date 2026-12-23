import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Select } from '@/components/ui/input';
import { EmptyState } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { shortName } from './chatActions';
import { AfterStep, FirstMessage, StartGate, Step } from './StartParts';
import type { ChatActions, ConversationDetail, StartChatTask } from './types';

/**
 * «Pedir datos» desde el chat (0.79.0, acciones-chat-citas-pago.md §4.3): el juego de preguntas y cuáles se le hacen. Lo que
 * ya se sabe de la persona sale apagado, con su valor.
 */
export function StartQuestionsDialog({ c, open, onOpenChange, initialSet }: { c: ConversationDetail; open: boolean; onOpenChange: (open: boolean) => void; initialSet: string | null }) {
    const { t } = useTranslation();
    const name = shortName(c.contact?.name) ?? t('chatActions.somePerson');
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-sm:p-4">
                <DialogHeader>
                    <DialogTitle>{t('chatActions.names.questions')}</DialogTitle>
                    <DialogDescription>{t('chatActions.questions.description', { name })}</DialogDescription>
                </DialogHeader>
                <StartGate c={c} kind="questions">
                    {(data) => (data.question_sets.some((s) => s.active) ? <QuestionsForm c={c} data={data} name={name} initialSet={initialSet} onClose={() => onOpenChange(false)} /> : <NoSets />)}
                </StartGate>
            </DialogContent>
        </Dialog>
    );
}

function NoSets() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    return (
        <EmptyState
            size="compact"
            bordered={false}
            title={t('chatActions.questions.empty')}
            description={t(canManage ? 'chatActions.questions.emptyManage' : 'chatActions.questions.emptyAsk')}
            action={
                canManage ? (
                    <Button asChild size="sm">
                        <Link to={`/w/${workspace.id}/bandeja?tab=ajustes`}>{t('chatActions.questions.create')}</Link>
                    </Button>
                ) : undefined
            }
        />
    );
}

function QuestionsForm({ c, data, name, initialSet, onClose }: { c: ConversationDetail; data: ChatActions; name: string; initialSet: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { start } = useChatTaskActions(workspace.id, c.id);
    const sets = data.question_sets.filter((s) => s.active);
    const [setId, setSetId] = useState(initialSet);
    const set = sets.find((s) => s.id === setId) ?? sets[0];
    // Lo que se cambió a mano, por pregunta; lo demás, prendido si no se sabe la respuesta.
    const [changed, setChanged] = useState<Record<string, boolean>>({});
    const [after, setAfter] = useState<StartChatTask['after']>('team');
    if (!set) return null;

    const questions = set.questions.map((q) => {
        const id = q.id ?? '';
        const known = set.known[id];
        return { ...q, id, known, on: changed[id] ?? known === undefined };
    });
    const asked = questions.filter((q) => q.on);
    const first = questions.find((q) => q.known === undefined);
    // La vista previa del hub es con lo que sale prendido: si ya no empieza por esa pregunta, se arma con la que quedó.
    const preview = asked[0] === undefined || asked[0].id === first?.id ? set.preview : [set.intro, asked[0].text].filter(Boolean).join('\n\n');

    const submit = () =>
        start.mutate(
            { kind: 'questions', question_set: set.id, skip: questions.filter((q) => !q.on).map((q) => q.id), after: data.ai ? after : 'team' },
            {
                onSuccess: () => {
                    toast.success(t('chatActions.questions.started', { name }));
                    onClose();
                },
            },
        );

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                if (asked.length > 0 && !start.isPending) submit();
            }}
        >
            {sets.length > 1 ? (
                <Step title={t('chatActions.questions.set')}>
                    <Select aria-label={t('chatActions.questions.set')} value={set.id} onChange={(e) => setSetId(e.target.value)}>
                        {sets.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}
                            </option>
                        ))}
                    </Select>
                </Step>
            ) : null}
            <Step title={sets.length > 1 ? t('chatActions.questions.list') : set.name}>
                <ul className="igr:divide-y igr:rounded-xl igr:border">
                    {questions.map((q) => (
                        <li key={q.id}>
                            <label className="igr:flex igr:min-h-11 igr:cursor-pointer igr:items-start igr:gap-2.5 igr:px-3 igr:py-2.5 igr:text-support">
                                <Checkbox className="igr:mt-0.5 igr:shrink-0" checked={q.on} onChange={(e) => setChanged({ ...changed, [q.id]: e.target.checked })} />
                                <span className="igr:min-w-0 igr:flex-1 igr:break-words">
                                    {q.text}
                                    {q.known !== undefined || q.optional ? (
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                            {q.known !== undefined ? t('chatActions.questions.known', { value: q.known }) : t('chatActions.questions.optional')}
                                        </span>
                                    ) : null}
                                </span>
                            </label>
                        </li>
                    ))}
                </ul>
                {asked.length === 0 ? <p className="igr:text-caption igr:text-warning">{t('chatActions.questions.keepOne')}</p> : null}
            </Step>
            <AfterStep ai={data.ai} value={after} onChange={setAfter} />
            {asked.length > 0 ? <FirstMessage text={preview} /> : null}
            {start.isError ? <Callout tone="danger">{errorMessage(start.error, t)}</Callout> : null}
            <DialogFooter>
                <Button type="submit" disabled={asked.length === 0} loading={start.isPending}>
                    {t('chatActions.start.submit')}
                </Button>
            </DialogFooter>
        </form>
    );
}
