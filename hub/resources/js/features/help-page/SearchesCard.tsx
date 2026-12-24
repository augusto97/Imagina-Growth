import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input, Textarea } from '@/components/ui/input';
import { useConflictGuard } from '@/features/agent/Conflicts';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAnswerSearch, useDismissSearch, useHelpSearches } from './api';
import { findingsOf, HelpFields } from './HelpFields';
import { asQuestion, changeOf, choiceOf } from './logic';
import type { HelpFinding, HelpSearch } from './types';

/**
 * Lo que buscaron en la página y no encontraron (0.91.0). Si el agente ya lo sabe, basta con mostrarlo; si no, se responde ahí mismo y lo
 * aprenden los dos.
 */
export function SearchesCard({ published, canManage, onShow }: { published: boolean; canManage: boolean; onShow: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const searches = useHelpSearches(workspace.id);
    const dismiss = useDismissSearch(workspace.id);
    const [answering, setAnswering] = useState<HelpSearch | null>(null);
    const rows = searches.data ?? [];
    if (rows.length === 0 && (!published || searches.data === undefined)) return null;
    return (
        <Card className="igr:min-w-0 igr:overflow-hidden">
            <CardHeading as="h3" title={t('helpPage.searches.title')} description={t(rows.length === 0 ? 'helpPage.searches.empty' : 'helpPage.searches.help')} />
            {rows.length > 0 ? (
                <ul className={CARD_ROWS} aria-label={t('helpPage.searches.title')}>
                    {rows.map((row) => (
                        <li key={row.id} className={cn(CARD_ROW, 'igr:flex-wrap')}>
                            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                                <p className="igr:text-support igr:break-words">«{row.query}»</p>
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {[t('helpPage.searches.times', { count: row.times }), row.last_at ? t('helpPage.searches.last', { when: formatRelative(row.last_at, workspace.locale) }) : null].filter(Boolean).join(' · ')}
                                </p>
                                {row.known ? <p className="igr:mt-0.5 igr:text-caption igr:break-words igr:text-success">{t('helpPage.searches.known', { title: row.known.title })}</p> : null}
                            </div>
                            {canManage ? (
                                <div className="igr:flex igr:shrink-0 igr:gap-1.5">
                                    <Button type="button" size="sm" variant="ghost" aria-label={t('helpPage.searches.dismissLabel', { query: row.query })} loading={dismiss.isPending && dismiss.variables === row.id} onClick={() => dismiss.mutate(row.id)}>
                                        {t('helpPage.searches.dismiss')}
                                    </Button>
                                    {row.known ? (
                                        <Button type="button" size="sm" variant="outline" aria-label={t('helpPage.searches.showLabel', { title: row.known.title })} onClick={() => onShow(row.known?.id ?? '')}>
                                            {t('helpPage.searches.show')}
                                        </Button>
                                    ) : (
                                        <Button type="button" size="sm" variant="outline" aria-label={t('helpPage.searches.answerLabel', { query: row.query })} onClick={() => setAnswering(row)}>
                                            {t('helpPage.searches.answer')}
                                        </Button>
                                    )}
                                </div>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}
            {answering ? <AnswerDialog search={answering} onClose={() => setAnswering(null)} /> : null}
        </Card>
    );
}

function AnswerDialog({ search, onClose }: { search: HelpSearch; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const answer = useAnswerSearch(workspace.id);
    const conflicts = useConflictGuard();
    const [question, setQuestion] = useState(() => asQuestion(search.query));
    const [text, setText] = useState('');
    const [help, setHelp] = useState(() => choiceOf(null, true));
    const [findings, setFindings] = useState<HelpFinding[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const save = (replaces: string[]) =>
        answer.mutate(
            { id: search.id, question: question.trim(), answer: text.trim(), help: changeOf(help, null, findings), ...(replaces.length > 0 ? { replaces } : {}) },
            {
                onSuccess: () => {
                    toast.success(t('helpPage.searches.saved'));
                    onClose();
                },
                onError: (error) => {
                    const found = findingsOf(error);
                    setFindings(found);
                    setHelp((now) => ({ ...now, read: false }));
                    setErrors(isApiError(error, 'validation') ? error.fieldErrors : {});
                    toast.error(errorMessage(error, t));
                },
            },
        );
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        setErrors({});
        conflicts.guard({ text, question }, save);
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-xl">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('helpPage.searches.answerTitle')}</DialogTitle>
                        <DialogDescription>{t('helpPage.searches.answerHelp', { query: search.query })}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('helpPage.searches.question')} error={errors.question}>
                        {(field) => <Input {...field} required maxLength={500} value={question} onChange={(e) => setQuestion(e.target.value)} />}
                    </Field>
                    <Field label={t('helpPage.searches.text')} error={errors.answer}>
                        {(field) => <Textarea {...field} required rows={5} maxLength={5000} placeholder={t('helpPage.searches.textPlaceholder')} value={text} onChange={(e) => setText(e.target.value)} />}
                    </Field>
                    <HelpFields value={help} onChange={setHelp} findings={findings} refused />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={answer.isPending || conflicts.checking} disabled={question.trim() === '' || text.trim() === ''}>
                            {t('helpPage.searches.save')}
                        </Button>
                    </DialogFooter>
                </form>
                {conflicts.dialog}
            </DialogContent>
        </Dialog>
    );
}
