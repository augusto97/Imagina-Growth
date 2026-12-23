import { Clock } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useInboxSettings, useSaveAutoReply } from './api';
import { BUBBLE_CLASS } from './lib';
import { SettingsFooter } from './SettingsFooter';
import { AUTO_REPLY_KINDS, autoReplyBody, autoReplyChanged, autoReplyDraft, type AutoReplyDraft, autoReplyPreview, missingWord, REPLY_MINUTES, waitWords } from './autoReply';
import type { AutoReplyKind, AutoReplySettings } from './types';

/**
 * «Respuesta automática cuando la IA no responde» (0.32.0, C10): la bienvenida en horario y la ausencia fuera de él o
 * en un festivo, con el tiempo de respuesta esperado y la vista previa de cómo le llega al cliente.
 */
export function AutoReplyCard() {
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    if (blockedByError(settings)) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    if (settings.isPending) return <Skeleton className="igr:h-48" />;
    // La clave reinicia el borrador cuando cambia lo guardado (por ejemplo, después de guardar).
    return <AutoReplyForm key={JSON.stringify(settings.data.auto_reply)} saved={settings.data.auto_reply} />;
}

function AutoReplyForm({ saved }: { saved: AutoReplySettings }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAutoReply(workspace.id);
    const [draft, setDraft] = useState<AutoReplyDraft>(() => autoReplyDraft(saved));
    const setPart = (kind: AutoReplyKind, patch: Partial<AutoReplyDraft[AutoReplyKind]>) => setDraft((d) => ({ ...d, [kind]: { ...d[kind], ...patch } }));

    return (
        <Card className="igr:overflow-hidden">
            <CardHeader>
                <CardTitle>{t('inbox.autoReply.title')}</CardTitle>
                <CardDescription>{t('inbox.autoReply.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-4">
                {AUTO_REPLY_KINDS.map((kind) => {
                    const missing = draft[kind].enabled ? missingWord(kind, draft[kind].text) : null;
                    return (
                        <div key={kind} className="igr:space-y-2">
                            <Switch checked={draft[kind].enabled} onCheckedChange={(v) => setPart(kind, { enabled: v })} label={t(`inbox.autoReply.${kind}.label`)} description={t(`inbox.autoReply.${kind}.help`)} />
                            {draft[kind].enabled ? (
                                <div className="igr:space-y-2 igr:sm:pl-14">
                                    <Textarea
                                        aria-label={t(`inbox.autoReply.${kind}.text`)}
                                        rows={3}
                                        maxLength={saved.text_max}
                                        value={draft[kind].text ?? ''}
                                        placeholder={saved.defaults[kind]}
                                        onChange={(e) => setPart(kind, { text: e.target.value })}
                                    />
                                    {missing ? <p className="igr:text-caption igr:text-warning">{t('inbox.autoReply.missing', { word: missing })}</p> : null}
                                    <div className="igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
                                        <p className="igr:mb-1 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-muted-foreground">
                                            <Clock className="igr:size-3" aria-hidden />
                                            {t('inbox.autoReply.preview')}
                                        </p>
                                        <p className={cn('igr:ml-auto igr:w-fit igr:max-w-[90%] igr:whitespace-pre-line igr:rounded-2xl igr:rounded-br-md igr:px-3 igr:py-2 igr:text-support', BUBBLE_CLASS.green)}>
                                            {autoReplyPreview(kind, draft, saved, t)}
                                        </p>
                                    </div>
                                </div>
                            ) : null}
                        </div>
                    );
                })}
                {/* Con los dos apagados no se usa: solo eran dos renglones más por leer. */}
                {draft.welcome.enabled || draft.away.enabled ? (
                    <>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="auto-reply-minutes">{t('inbox.autoReply.minutes')}</Label>
                            <Select id="auto-reply-minutes" value={String(draft.reply_minutes)} onChange={(e) => setDraft((d) => ({ ...d, reply_minutes: Number(e.target.value) }))}>
                                {(REPLY_MINUTES.includes(draft.reply_minutes as (typeof REPLY_MINUTES)[number]) ? [...REPLY_MINUTES] : [...REPLY_MINUTES, draft.reply_minutes].sort((a, b) => a - b)).map((m) => (
                                    <option key={m} value={m}>
                                        {waitWords(m, t)}
                                    </option>
                                ))}
                            </Select>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.autoReply.minutesHelp', { tiempo: '{{tiempo}}' })}</p>
                        </div>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {t('inbox.autoReply.words', { tiempo: '{{tiempo}}', regreso: '{{regreso}}' })}{' '}
                            <Link to={`/w/${workspace.id}/ajustes#horario`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                {t('inbox.autoReply.hours')}
                            </Link>
                        </p>
                    </>
                ) : null}
            </CardContent>
            <SettingsFooter
                changed={autoReplyChanged(draft, saved)}
                saving={save.isPending}
                label={t('inbox.autoReply.save')}
                onDiscard={() => setDraft(autoReplyDraft(saved))}
                onSave={() =>
                    save.mutate(autoReplyBody(draft, saved.defaults), {
                        onSuccess: () => toast.success(t('inbox.autoReply.saved')),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </Card>
    );
}
