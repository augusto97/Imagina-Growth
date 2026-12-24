import { ListTodo, Phone, Plus } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SIDE_LINK, SideSection } from '@/components/ui/side-section';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { localToUtc } from '@/features/agenda/model';
import { questionOf } from '@/features/outcome/logic';
import { OutcomeInline } from '@/features/outcome/OutcomeInline';
import { howItWent, useOutcomePrefs } from '@/features/outcome/store';
import type { OutcomeAsk } from '@/features/outcome/types';
import { useLeadTasks } from './api';
import { tomorrowIn } from './logic';
import type { LeadTask } from './types';

/** Tareas y llamadas del lead: salen en «Hoy» del vendedor el día que vencen. */
export function TasksCard({ leadId, tasks }: { leadId: string; tasks: LeadTask[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { create, update } = useLeadTasks(workspace.id);
    const [title, setTitle] = useState('');
    const [kind, setKind] = useState<'task' | 'call'>('call');
    const [due, setDue] = useState(() => tomorrowIn(workspace.timezone));
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    // «¿Cómo te fue?» (0.92.0) al marcar una: ahí mismo, porque la ventana de la esquina quedaría detrás de la ficha.
    const [asked, setAsked] = useState<{ task: string; ask: OutcomeAsk } | null>(null);
    const latest = useRef('');
    const { off, setOff } = useOutcomePrefs();
    const mark = (task: LeadTask, done: boolean) => {
        latest.current = done ? task.id : '';
        setAsked(null);
        update.mutate(
            { id: task.id, status: done ? 'done' : 'open' },
            {
                onSuccess: () => {
                    if (done) void howItWent(workspace.id, `task=${task.id}`).then((ask) => ask !== null && latest.current === task.id && setAsked({ task: task.id, ask }));
                },
                onError: fail,
            },
        );
    };
    const close = () => {
        const box = asked === null ? null : document.getElementById(`task-${asked.task}`);
        setAsked(null);
        box?.focus();
    };

    return (
        <SideSection
            title={t('leads.tasks.title')}
            titleId={`tasks-${leadId}`}
            action={
                <Link to={`/w/${workspace.id}/hoy?ver=embudo`} className={cn(SIDE_LINK, 'igr:text-caption')}>
                    {t('leads.tasks.today')}
                </Link>
            }
        >
            {tasks.length > 0 ? (
                <ul className="igr:mb-3 igr:space-y-1.5">
                    {tasks.map((task) => (
                        <li key={task.id} className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                            <input
                                id={`task-${task.id}`}
                                type="checkbox"
                                className="igr:mt-0.5 igr:size-4"
                                aria-label={t('leads.tasks.markDone', { title: task.title })}
                                checked={task.status === 'done'}
                                disabled={update.isPending}
                                onChange={(e) => mark(task, e.target.checked)}
                            />
                            {task.kind === 'call' ? (
                                <Phone className="igr:mt-0.5 igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                            ) : (
                                <ListTodo className="igr:mt-0.5 igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                            )}
                            <span className={task.status === 'done' ? 'igr:text-muted-foreground igr:line-through' : undefined}>
                                {task.title}
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                    {formatDateTime(task.due_at, workspace.locale, workspace.timezone)}
                                    {task.source === 'flow' ? ` · ${t('leads.tasks.fromFlow')}` : ''}
                                    {task.outcome ? ` · ${t(`leadClose.outcome.keys.${task.outcome}`)}` : ''}
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            ) : null}
            <p role="status" className="igr:sr-only">
                {asked ? questionOf(asked.ask, t) : ''}
            </p>
            {asked ? <OutcomeInline key={asked.ask.key} ask={asked.ask} onClose={close} /> : null}
            {off && tasks.length > 0 ? (
                <button
                    type="button"
                    className={cn(SIDE_LINK, 'igr:mb-3 igr:block igr:text-caption')}
                    onClick={() => {
                        setOff(false);
                        toast.success(t('leadClose.outcome.againDone'));
                    }}
                >
                    {t('leadClose.outcome.again')}
                </button>
            ) : null}
            <form
                className="igr:grid igr:items-end igr:gap-2 igr:sm:grid-cols-[1fr_auto_auto_auto]"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (title.trim() === '') return;
                    create.mutate(
                        { lead: leadId, title: title.trim(), kind, due_at: localToUtc(due, 9 * 60, workspace.timezone) },
                        {
                            onSuccess: () => {
                                setTitle('');
                                toast.success(t('leads.tasks.created'));
                            },
                            onError: fail,
                        },
                    );
                }}
            >
                <div className="igr:space-y-1">
                    <Label htmlFor={`task-title-${leadId}`}>{t('leads.tasks.new')}</Label>
                    <Input id={`task-title-${leadId}`} maxLength={160} value={title} placeholder={t('leads.tasks.placeholder')} onChange={(e) => setTitle(e.target.value)} />
                </div>
                <Select aria-label={t('leads.tasks.kind')} value={kind} onChange={(e) => setKind(e.target.value === 'task' ? 'task' : 'call')}>
                    <option value="call">{t('leads.tasks.kinds.call')}</option>
                    <option value="task">{t('leads.tasks.kinds.task')}</option>
                </Select>
                <Input type="date" aria-label={t('leads.tasks.due')} value={due} onChange={(e) => setDue(e.target.value)} />
                <Button type="submit" size="sm" variant="outline" disabled={create.isPending || title.trim() === ''}>
                    <Plus aria-hidden />
                    {t('leads.tasks.add')}
                </Button>
            </form>
        </SideSection>
    );
}
