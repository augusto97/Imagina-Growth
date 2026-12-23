import { Clock, Phone, PhoneCall, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FxNote } from '@/components/ui/fx-note';
import { fieldClass } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useCalling, useRequestCallPermission } from './api';
import { useDialer } from './dial';
import { canDial, dialBlock, dialTarget, firstTemplate, permissionLine, requestBody, requestProblem, showsRequest, streakLeft } from './outbound';
import { webrtcSupported } from './webrtc';

/**
 * «Llamar» desde el chat (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2). Se descarga al abrirlo. Dice si hay permiso
 * del cliente (el de 7 días de quien acaba de llamar, o uno pedido), si es una llamada de servicio o de ventas, lo que
 * cuesta más o menos por minuto (estimado, con su fuente) y, si no se puede, por qué y desde cuándo. «Llamar ahora» se
 * lo pasa a `CallsHost`, que llama desde el navegador. Si falta el permiso, «¿Te podemos llamar?» lo pide con el
 * mensaje de Meta (ventana abierta) o con una plantilla aprobada (ventana cerrada). Sin grabación ni IA por voz.
 */
export default function CallDialog({ conversationId, name, talking, onClose }: { conversationId: string; name: string | null; talking: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ws = workspace.id;
    const calling = useCalling(ws, conversationId, true);
    const state = calling.data;
    const ask = useRequestCallPermission(ws, conversationId);
    const dial = useDialer((s) => s.request);
    const [draft, setDraft] = useState<{ text: string; templateId: string } | null>(null);
    const request = state?.request;
    const form = draft ?? { text: request?.default_text ?? '', templateId: firstTemplate(request) };
    const when = (iso: string | null | undefined) => formatDateTime(iso ?? null, workspace.locale, workspace.timezone);
    const block = dialBlock(state, talking);
    const permission = permissionLine(state?.permission);
    const left = streakLeft(state?.permission);
    const supported = webrtcSupported();
    const problem = request ? requestProblem(request, form) : null;

    const call = () => {
        dial(dialTarget(conversationId, name, t('inbox.unknownContact')));
        onClose();
    };

    const send = () => {
        if (!request) return;
        ask.mutate(requestBody(request, form), {
            onSuccess: () => {
                toast.success(t('inbox.dial.request.sent'));
                setDraft(null);
            },
            onError: (e) => toast.error(isApiError(e) && e.message ? e.message : t('inbox.dial.request.failed')),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('inbox.dial.title', { name: name ?? t('inbox.unknownContact') })}</DialogTitle>
                    <DialogDescription>{t('inbox.dial.subtitle')}</DialogDescription>
                </DialogHeader>
                {calling.isPending ? (
                    <div className="igr:space-y-2" aria-busy>
                        <Skeleton className="igr:h-5 igr:w-3/4" />
                        <Skeleton className="igr:h-5 igr:w-2/3" />
                        <Skeleton className="igr:h-16" />
                    </div>
                ) : blockedByError(calling) || state === undefined ? (
                    <Callout tone="danger">{t('inbox.dial.loadFailed')}</Callout>
                ) : !state.offered ? (
                    <Callout tone="neutral">{t('inbox.dial.notOffered')}</Callout>
                ) : (
                    <div className="igr:space-y-3 igr:text-body">
                        <ul className="igr:space-y-2">
                            <li className="igr:flex igr:gap-2">
                                <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span>
                                    {t(permission.key, { ...permission.values, ...(permission.values.when ? { when: when(permission.values.when) } : {}) })}
                                    {left !== null ? <span className="igr:block igr:text-caption igr:text-warning">{t('inbox.dial.streak', { count: left })}</span> : null}
                                </span>
                            </li>
                            {state.purpose ? (
                                <li className="igr:flex igr:gap-2">
                                    <PhoneCall className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    <span>{t(`inbox.dial.purpose.${state.purpose}`)}</span>
                                </li>
                            ) : null}
                            {state.cost ? (
                                <li className="igr:flex igr:gap-2">
                                    <Clock className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    <span>
                                        {t('inbox.dial.cost', { amount: formatMoney(state.cost.per_minute, state.cost.currency, workspace.locale) })}
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                            {t(state.cost.verified ? 'inbox.dial.costNote' : 'inbox.dial.costUnverified')}{' '}
                                            {state.cost.source ? (
                                                <a href={state.cost.source} target="_blank" rel="noopener noreferrer" className="igr:underline">
                                                    {t('inbox.dial.costSource')}
                                                </a>
                                            ) : null}
                                        </span>
                                        <FxNote meta={state.cost.fx} locale={workspace.locale} as="span" />
                                    </span>
                                </li>
                            ) : null}
                            {state.daily ? <li className="igr:pl-6 igr:text-caption igr:text-muted-foreground">{t('inbox.dial.daily', { used: state.daily.used, max: state.daily.max })}</li> : null}
                        </ul>
                        {block !== null && !block.talking && block.message ? (
                            <Callout tone="warning">
                                {block.message}
                                {block.until ? ` ${t('inbox.dial.until', { when: when(block.until) })}` : ''}
                            </Callout>
                        ) : null}
                        {block?.talking ? <Callout tone="neutral">{t('inbox.dial.talking')}</Callout> : null}
                        {!supported ? <Callout tone="warning">{t('inbox.calls.problem.unsupported')}</Callout> : null}
                        {showsRequest(state) && request ? (
                            <section className="igr:space-y-2 igr:rounded-lg igr:border igr:p-3" aria-labelledby="igr-dial-request">
                                <h3 id="igr-dial-request" className="igr:font-semibold">
                                    {t('inbox.dial.request.title')}
                                </h3>
                                {request.can ? (
                                    request.via === 'interactive' ? (
                                        <div className="igr:space-y-1">
                                            <Label htmlFor="igr-dial-text">{t('inbox.dial.request.text')}</Label>
                                            <textarea
                                                id="igr-dial-text"
                                                rows={3}
                                                maxLength={request.text_max}
                                                className={cn(fieldClass, 'igr:min-h-20 igr:py-2 igr:leading-relaxed')}
                                                value={form.text}
                                                onChange={(e) => setDraft({ ...form, text: e.target.value })}
                                            />
                                            <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.dial.request.interactiveHelp')}</p>
                                        </div>
                                    ) : (
                                        <div className="igr:space-y-1">
                                            <Label htmlFor="igr-dial-template">{t('inbox.dial.request.template')}</Label>
                                            <select id="igr-dial-template" className={fieldClass} value={form.templateId} onChange={(e) => setDraft({ ...form, templateId: e.target.value })}>
                                                {request.templates.map((tp) => (
                                                    <option key={tp.id} value={tp.id}>
                                                        {tp.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.dial.request.templateHelp')}</p>
                                        </div>
                                    )
                                ) : (
                                    <p className="igr:text-muted-foreground">
                                        {request.message}
                                        {request.until ? ` ${t('inbox.dial.request.nextAt', { when: when(request.until) })}` : ''}
                                    </p>
                                )}
                                <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.dial.request.limits')}</p>
                                {request.can ? (
                                    <Button size="sm" variant="outline" onClick={send} loading={ask.isPending} disabled={problem !== null}>
                                        {t('inbox.dial.request.send')}
                                    </Button>
                                ) : null}
                            </section>
                        ) : null}
                        <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.dial.privacy')}</p>
                    </div>
                )}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                    {state?.offered ? (
                        <Button className="igr:bg-success igr:text-success-foreground igr:hover:bg-success/90" onClick={call} disabled={!canDial(state, talking) || !supported}>
                            <Phone aria-hidden />
                            {t('inbox.dial.call')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
