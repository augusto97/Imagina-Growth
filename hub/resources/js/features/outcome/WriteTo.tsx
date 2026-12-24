import { ArrowLeft, MessageCircle, Send, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useSendToday, useSuggestion } from '@/features/today/api';
import { canSend, chatLink } from '@/features/today/logic';

/** El mensaje para escribirle ahora (0.92.0): el mismo que propone «Hoy», con las mismas reglas de por dónde puede salir. Se revisa y se envía. */
export function WriteTo({ task, person, onBack, onSent }: { task: string; person: string; onBack: () => void; onSent: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const suggestion = useSuggestion(workspace.id, task, true);
    const send = useSendToday(workspace.id);
    const [draft, setDraft] = useState<string | null>(null);
    const [clientId] = useState(() => crypto.randomUUID());
    const text = draft ?? suggestion.data?.text ?? '';
    const mode = suggestion.data?.reach.mode;
    const channel = suggestion.data?.reach.channel ?? null;
    const id = `outcome-message-${task}`;
    const lost = blockedByError(suggestion);
    if (suggestion.isPending) return <Skeleton className="igr:h-28 igr:rounded-lg" />;
    return (
        <div className="igr:space-y-1.5">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <Label htmlFor={id}>{t('leadClose.outcome.message')}</Label>
                {draft === null && suggestion.data?.source === 'ai' ? (
                    <Badge variant="brand">
                        <Sparkles className="igr:size-3" aria-hidden />
                        {t('today.byAi')}
                    </Badge>
                ) : null}
            </div>
            <Textarea id={id} autoFocus rows={3} maxLength={1000} value={text} onChange={(e) => setDraft(e.target.value)} className="igr:max-h-40 igr:[field-sizing:content]" />
            <p className={cn('igr:text-caption', mode === 'none' || lost ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                {lost ? errorMessage(suggestion.error, t) : t(`today.reach.${mode ?? 'none'}`, { channel: t(`today.channels.${channel ?? 'none'}`) })}
                {mode === 'none' && suggestion.data?.reach.reason ? ` ${t(`today.noReach.${suggestion.data.reach.reason}`, { defaultValue: '' })}` : ''}
            </p>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <Button
                    type="button"
                    size="sm"
                    disabled={!canSend(text, mode)}
                    loading={send.isPending}
                    onClick={() =>
                        void send.mutateAsync({ key: task, text, client_id: clientId }).then(
                            (r) => {
                                toast.success(t(r.status === 'duplicate' ? 'today.sentAlready' : 'today.sent', { channel: t(`today.channels.${r.channel ?? 'none'}`) }));
                                onSent();
                            },
                            (e: unknown) => {
                                toast.error(errorMessage(e, t));
                            },
                        )
                    }
                >
                    <Send aria-hidden />
                    {channel ? t('today.sendBy', { channel: t(`today.channels.${channel}`) }) : t('today.send')}
                </Button>
                <Button type="button" size="sm" variant="outline" asChild>
                    <Link to={chatLink(workspace.id, person)}>
                        <MessageCircle aria-hidden />
                        {t('leadClose.outcome.openChat')}
                    </Link>
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={onBack}>
                    <ArrowLeft aria-hidden />
                    {t('leadClose.outcome.back')}
                </Button>
            </div>
        </div>
    );
}
