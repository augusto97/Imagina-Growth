import { StickyNote, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { isMacPlatform } from '@/components/layout/Sidebar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Textarea } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { Tooltip } from '@/components/ui/tooltip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useContactAbilities } from '../abilities';
import { useAddNote, useContactNotes, useDeleteNote, useRestoreNote } from '../api';
import { errorMessage } from '../errors';

/** Notas internas del equipo (no las ve el contacto). */
export function NotesPanel({ contactId }: { contactId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useContactAbilities();
    const notes = useContactNotes(workspace.id, contactId);
    const add = useAddNote(workspace.id, contactId);
    const remove = useDeleteNote(workspace.id, contactId);
    const restore = useRestoreNote(workspace.id, contactId);
    const [body, setBody] = useState('');
    const fail = (error: unknown) => toast.error(errorMessage(error, t));

    const submit = () => {
        const text = body.trim();
        if (text === '') {
            return;
        }
        add.mutate(text, {
            onSuccess: () => setBody(''),
            onError: fail,
        });
    };
    // Una nota es algo pequeño: se borra al primer toque y se puede deshacer (0.84.0).
    const erase = (noteId: string) =>
        remove.mutate(noteId, {
            onSuccess: ({ undo }) => toast.undo(t('contacts.notes.deleted'), t('common.undo'), () => restore.mutate(undo, { onError: fail })),
            onError: fail,
        });

    return (
        <Card>
            <CardHeader>
                <CardTitle as="h3">{t('contacts.notes.title')}</CardTitle>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {can.edit && (
                    <form
                        className="igr:space-y-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            submit();
                        }}
                    >
                        <Textarea
                            aria-label={t('contacts.notes.placeholder')}
                            placeholder={t('contacts.notes.placeholder')}
                            className="igr:min-h-16"
                            maxLength={5000}
                            value={body}
                            onChange={(e) => setBody(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
                                    e.preventDefault();
                                    submit();
                                }
                            }}
                        />
                        <div className="igr:flex igr:items-center igr:justify-between">
                            <span className="igr:text-caption igr:text-muted-foreground igr:pointer-coarse:hidden" aria-hidden>
                                <Kbd>{isMacPlatform() ? '⌘' : 'Ctrl'}</Kbd> + <Kbd>Enter</Kbd>
                            </span>
                            <Button type="submit" size="sm" className="igr:ml-auto" disabled={body.trim() === ''} loading={add.isPending}>
                                {t('contacts.notes.add')}
                            </Button>
                        </div>
                    </form>
                )}
                <StaleLine query={notes} />
                {blockedByError(notes) ? (
                    <ErrorState error={notes.error} onRetry={() => void notes.refetch()} />
                ) : notes.isPending ? (
                    <Skeleton className="igr:h-12" />
                ) : notes.data.length === 0 ? (
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                        <StickyNote className="igr:size-3.5" />
                        {t('contacts.notes.empty')}
                    </p>
                ) : (
                    <ul className="igr:space-y-2">
                        {notes.data.map((n) => (
                            <li key={n.id} className="igr:group igr:rounded-md igr:border igr:bg-muted/40 igr:p-2.5">
                                <p className="igr:whitespace-pre-wrap igr:break-words igr:text-support">{n.body}</p>
                                <div className="igr:mt-1.5 igr:flex igr:items-center igr:justify-between igr:text-caption igr:text-muted-foreground">
                                    <Tooltip content={formatDateTime(n.created_at, workspace.locale, workspace.timezone)}>
                                        <span tabIndex={0}>
                                            {n.author ?? t('contacts.notes.system')} · {formatRelative(n.created_at, workspace.locale)}
                                        </span>
                                    </Tooltip>
                                    {(n.mine || can.manage) && (
                                        <button
                                            type="button"
                                            className={cn(
                                                'igr:rounded-md igr:p-1 igr:opacity-0 igr:transition igr:hover:bg-accent igr:hover:text-destructive igr:focus-visible:opacity-100 igr:group-hover:opacity-100 igr:pointer-coarse:opacity-100',
                                                TOUCH_AROUND,
                                            )}
                                            aria-label={t('contacts.notes.delete')}
                                            onClick={() => erase(n.id)}
                                        >
                                            <Trash2 className="igr:size-3.5" aria-hidden />
                                        </button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}
