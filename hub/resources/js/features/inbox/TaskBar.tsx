import { CalendarPlus, ChevronDown, ListChecks, Square } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useChatTaskActions } from './api';
import { shortName } from './chatActions';
import { chatTime } from './lib';
import { isGuest } from './mentions/guest';
import type { ChatTask, ConversationDetail } from './types';

/**
 * Una acción en curso (0.79.0, acciones-chat-citas-pago.md §4.4): ocupa el lugar de la barra de la IA y dice cómo va, con
 * «Detener». Tocar el texto cuenta quién la inició y cuándo se cierra sola. En un chat angosto el avance baja a un segundo
 * renglón en vez de cortarse.
 */
export function TaskBar({ c, task }: { c: ConversationDetail; task: ChatTask }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { stop } = useChatTaskActions(workspace.id, c.id);
    const [open, setOpen] = useState(false);
    const time = (iso: string) => chatTime(iso, workspace.locale, workspace.timezone);
    const Icon = task.kind === 'booking' ? CalendarPlus : ListChecks;
    const progress =
        task.kind === 'booking'
            ? task.offered
                ? t('chatActions.bar.offered', { count: task.offered })
                : null
            : task.question !== null && task.questions !== null
              ? t('chatActions.bar.question', { n: task.question, total: task.questions })
              : null;
    const details = [
        task.started_by ? t('chatActions.bar.startedBy', { name: task.started_by, time: time(task.started_at) }) : t('chatActions.bar.startedAt', { time: time(task.started_at) }),
        t('chatActions.bar.writing'),
        task.expires_at ? t('chatActions.bar.expires', { time: time(task.expires_at) }) : null,
        task.after === 'ai' ? t('chatActions.bar.afterAi') : null,
    ];
    const id = `task-bar-${c.id}`;
    return (
        <div className="igr:border-b igr:bg-muted/40" data-testid="task-bar">
            <div className="igr:flex igr:min-h-9 igr:items-center igr:gap-1.5 igr:px-3 igr:py-1 igr:md:px-4" role="status">
                <Icon className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                <button
                    type="button"
                    onClick={() => setOpen((v) => !v)}
                    aria-expanded={open}
                    aria-controls={id}
                    className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-1 igr:rounded-md igr:py-1 igr:text-left igr:text-support igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    <span className="igr:flex igr:min-w-0 igr:flex-wrap igr:gap-x-1">
                        <span className="igr:max-w-full igr:font-medium igr:break-words igr:text-foreground">
                            {t(`chatActions.bar.${task.kind}`, { name: shortName(c.contact?.name) ?? t('chatActions.somePerson') })}
                        </span>
                        {progress ? (
                            <span className="igr:text-muted-foreground">
                                <span aria-hidden>· </span>
                                {progress}
                            </span>
                        ) : null}
                    </span>
                    <ChevronDown className={cn('igr:size-3.5 igr:shrink-0 igr:text-muted-foreground igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
                </button>
                {isGuest(c) ? null : (
                    <Button
                        size="sm"
                        variant="outline"
                        className="igr:h-7 igr:shrink-0 igr:gap-1 igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10 igr:[&_svg]:size-3"
                        loading={stop.isPending}
                        onClick={() => stop.mutate(task.id, { onSuccess: () => toast.success(t('chatActions.bar.stopped')), onError: (e) => toast.error(errorMessage(e, t)) })}
                    >
                        <Square aria-hidden />
                        {t('chatActions.bar.stop')}
                    </Button>
                )}
            </div>
            {open ? (
                <div id={id} className="igr:space-y-0.5 igr:px-3 igr:pb-2 igr:pl-[2.125rem] igr:text-caption igr:md:pr-4 igr:md:pl-[2.375rem]">
                    {task.name ? <p className="igr:font-medium igr:break-words">{task.name}</p> : null}
                    {/* Sin punto final: varias terminan en «p. m.». */}
                    {details.map((line) => (line ? <p key={line} className="igr:text-pretty igr:break-words igr:text-muted-foreground">{line}</p> : null))}
                </div>
            ) : null}
        </div>
    );
}
