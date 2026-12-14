import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useInboxSettings, useSaveService } from './api';
import { waitWords } from './autoReply';
import { CLOSE_HOURS, REMIND_HOURS, RESPONSE_MINUTES, serviceBody, serviceChanged, serviceDraft, withValue } from './serviceLevel';
import type { ServiceLevelData, ServiceSettings } from './types';

/**
 * «Tiempo de respuesta, encuesta y cierre» (0.47.0, atención medible): el tiempo máximo para responder (con aviso y, si
 * se quiere, reparto a otra persona), «¿Cómo te atendimos?» al cerrar un chat y el cierre por inactividad con
 * «¿Sigues ahí?» antes.
 */
export function ServiceLevelCard() {
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    if (settings.isError) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    if (settings.isPending) return <Skeleton className="igr:h-48" />;
    if (!settings.data.service) return null;
    // La clave reinicia el borrador cuando cambia lo guardado (por ejemplo, después de guardar).
    return <ServiceLevelForm key={JSON.stringify(settings.data.service)} saved={settings.data.service} />;
}

function ServiceLevelForm({ saved }: { saved: ServiceLevelData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveService(workspace.id);
    const [draft, setDraft] = useState<ServiceSettings>(() => serviceDraft(saved));
    const setResponse = (patch: Partial<ServiceSettings['response']>) => setDraft((d) => ({ ...d, response: { ...d.response, ...patch } }));
    const setIdle = (patch: Partial<ServiceSettings['idle']>) => setDraft((d) => ({ ...d, idle: { ...d.idle, ...patch } }));
    const hours = (count: number) => t('inbox.service.hours', { count });

    return (
        <Card className="igr:flex igr:flex-col">
            <CardHeader>
                <CardTitle>{t('inbox.service.title')}</CardTitle>
                <CardDescription>{t('inbox.service.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:flex-1 igr:space-y-5">
                <div className="igr:space-y-2">
                    <Switch checked={draft.response.enabled} onCheckedChange={(v) => setResponse({ enabled: v })} label={t('inbox.service.response.label')} description={t('inbox.service.response.help')} />
                    {draft.response.enabled ? (
                        <div className="igr:space-y-3 igr:pl-1">
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="service-minutes">{t('inbox.service.response.minutes')}</Label>
                                <Select id="service-minutes" value={String(draft.response.minutes)} onChange={(e) => setResponse({ minutes: Number(e.target.value) })}>
                                    {withValue(RESPONSE_MINUTES, draft.response.minutes).map((m) => (
                                        <option key={m} value={m}>
                                            {waitWords(m, t)}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <Switch checked={draft.response.hours_only} onCheckedChange={(v) => setResponse({ hours_only: v })} label={t('inbox.service.response.hoursOnly')} description={t('inbox.service.response.hoursOnlyHelp')} />
                            <Switch checked={draft.response.reassign} onCheckedChange={(v) => setResponse({ reassign: v })} label={t('inbox.service.response.reassign')} description={t('inbox.service.response.reassignHelp')} />
                            <p className="igr:text-xs igr:text-muted-foreground">
                                {t('inbox.service.response.where')}{' '}
                                <Link to={`/w/${workspace.id}/ajustes#horario`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                    {t('inbox.service.response.teamHours')}
                                </Link>
                            </p>
                        </div>
                    ) : null}
                </div>

                <Switch checked={draft.rating.enabled} onCheckedChange={(v) => setDraft((d) => ({ ...d, rating: { enabled: v } }))} label={t('inbox.service.rating.label')} description={t('inbox.service.rating.help')} />

                <div className="igr:space-y-2">
                    <Switch checked={draft.idle.enabled} onCheckedChange={(v) => setIdle({ enabled: v })} label={t('inbox.service.idle.label')} description={t('inbox.service.idle.help')} />
                    {draft.idle.enabled ? (
                        <div className="igr:space-y-3 igr:pl-1">
                            <Switch checked={draft.idle.remind} onCheckedChange={(v) => setIdle({ remind: v })} label={t('inbox.service.idle.remind')} description={t('inbox.service.idle.remindHelp')} />
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                                {draft.idle.remind ? (
                                    <div className="igr:space-y-1.5">
                                        <Label htmlFor="service-remind-hours">{t('inbox.service.idle.remindHours')}</Label>
                                        <Select id="service-remind-hours" value={String(draft.idle.remind_hours)} onChange={(e) => setIdle({ remind_hours: Number(e.target.value) })}>
                                            {withValue(REMIND_HOURS, draft.idle.remind_hours).map((h) => (
                                                <option key={h} value={h}>
                                                    {hours(h)}
                                                </option>
                                            ))}
                                        </Select>
                                    </div>
                                ) : null}
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="service-close-hours">{t(draft.idle.remind ? 'inbox.service.idle.closeAfterReminder' : 'inbox.service.idle.closeAfterLast')}</Label>
                                    <Select id="service-close-hours" value={String(draft.idle.close_hours)} onChange={(e) => setIdle({ close_hours: Number(e.target.value) })}>
                                        {withValue(CLOSE_HOURS, draft.idle.close_hours).map((h) => (
                                            <option key={h} value={h}>
                                                {hours(h)}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                            </div>
                            {draft.idle.remind ? (
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="service-idle-text">{t('inbox.service.idle.text')}</Label>
                                    <Textarea
                                        id="service-idle-text"
                                        rows={2}
                                        maxLength={saved.limits.text}
                                        value={draft.idle.text ?? ''}
                                        placeholder={saved.default_idle_text}
                                        onChange={(e) => setIdle({ text: e.target.value })}
                                    />
                                </div>
                            ) : null}
                            <p className="igr:text-xs igr:text-muted-foreground">{t('inbox.service.idle.note')}</p>
                        </div>
                    ) : null}
                </div>
            </CardContent>
            <CardFooter className="igr:justify-end">
                <Button
                    size="sm"
                    loading={save.isPending}
                    disabled={!serviceChanged(draft, saved)}
                    onClick={() =>
                        save.mutate(serviceBody(draft, saved.default_idle_text), {
                            onSuccess: () => toast.success(t('inbox.service.saved')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                >
                    {t('inbox.service.save')}
                </Button>
            </CardFooter>
        </Card>
    );
}
