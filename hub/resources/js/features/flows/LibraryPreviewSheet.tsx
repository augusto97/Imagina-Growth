import { ChevronDown, CircleAlert, CircleCheck, Rocket } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SIDE_LINK } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { chosenDiscount, type DiscountChoice, RECOMMENDED } from '@/features/discount/discount';
import { DiscountField } from '@/features/discount/DiscountField';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { NotificationPreviewPanel } from '@/features/onsite/push/PushPreview';
import { pushNodeConfig } from '@/features/onsite/push/push';
import { EmailMock, PhoneMock, SmsBubble, WaBubble } from '@/features/templates/editor/MessageMock';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { websCan } from '@/lib/webs';
import { useFlowOptions, useLibraryFlowPreview } from './api';
import { messageExcerpt } from './builder/messagePreview';
import { FlowOutlineList } from './builder/MobileFlowView';
import { templateKeyName } from './catalog';
import { useRunLibraryFlow } from './LibraryGallery';
import { SheetSection, WhenFacts } from './reviewParts';
import { SendList } from './SendList';
import type { FlowOptions, GraphNode, LibraryFlow, LibraryFlowPreview, LibraryMessage, LibraryNeed } from './types';
import { WhatHappens } from './WhatHappens';

/**
 * Una automatización de la biblioteca antes de crearla (0.84.0, revisión M14): cuándo empieza, qué va a salir y cuándo, cuánto
 * descuento da (se cambia o se quita ahí mismo) y el recorrido completo. Desde aquí se activa o se personaliza. La que empieza porque algo
 * no pasa (0.93.0) dice además lo que necesita y solo queda en borrador: al activarla se ve a cuántos ya les pasa y se decide si entran.
 */
export function LibraryPreviewSheet({ flow, onClose }: { flow: LibraryFlow | null; onClose: () => void }) {
    return (
        <Sheet open={flow !== null} onOpenChange={(o) => !o && onClose()}>
            {/* Lo que se cambia aquí todavía no es de nadie: cerrar no pregunta. */}
            <SheetContent className="igr:overflow-hidden igr:sm:max-w-xl" dirty={false}>
                {flow ? <Preview key={flow.key} flow={flow} onClose={onClose} /> : null}
            </SheetContent>
        </Sheet>
    );
}

function Preview({ flow, onClose }: { flow: LibraryFlow; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { run, pending, variables } = useRunLibraryFlow();
    const [choice, setChoice] = useState<DiscountChoice>(RECOMMENDED);
    const { value: discount, wrong } = chosenDiscount(choice);
    const preview = useLibraryFlowPreview(workspace.id, flow.key, useDebounced(discount, 350));
    const mine = !flow.module && !flow.created_flow_id && canManage;
    const waits = flow.trigger?.type === 'watch';
    const create = (activate: boolean) => {
        if (!wrong) run(flow, activate, onClose, discount);
    };
    const data = preview.data;

    return (
        <>
            <SheetHeader>
                <SheetTitle>{flow.name}</SheetTitle>
                <SheetDescription>{flow.description}</SheetDescription>
            </SheetHeader>
            <SheetBody className="igr:space-y-6">
                {blockedByError(preview) ? (
                    <ErrorState error={preview.error} onRetry={() => void preview.refetch()} />
                ) : preview.isPending || !data ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-16 igr:rounded-lg" />
                        <Skeleton className="igr:h-48 igr:rounded-xl" />
                    </div>
                ) : (
                    <>
                        {flow.needs_orders === true && !websCan(workspace, 'orders') ? <Callout tone="warning">{t('flows.library.needsOrders')} {t('flows.library.needsOrdersInstead')}</Callout> : null}
                        {!data.whatsapp_connected && data.graph && data.messages.some((m) => m.channel !== 'chat') ? <Callout tone="neutral">{t('flows.library.previewSheet.noWhatsapp')}</Callout> : null}
                        {!data.graph ? <Callout tone="neutral">{t('flows.library.moduleHelp')}</Callout> : null}
                        <WhenFacts trigger={data.trigger} goal={data.goal} reentry={data.reentry_policy} />
                        {data.needs?.length && !flow.created_flow_id ? <Needs needs={data.needs} /> : null}
                        {data.graph ? <Messages data={data} /> : null}
                        <DiscountSection data={data} editable={mine} choice={choice} onChoice={setChoice} />
                        <div className="igr:space-y-1">
                            {flow.strategy ? (
                                <Button asChild variant="ghost" size="sm" className="igr:-ml-2">
                                    <Link to={`/w/${workspace.id}/estrategias/${encodeURIComponent(flow.strategy)}`}>
                                        <Rocket />
                                        {t('flows.library.strategy')}
                                    </Link>
                                </Button>
                            ) : null}
                            {data.graph ? <Journey data={data} /> : null}
                        </div>
                    </>
                )}
            </SheetBody>
            <SheetFooter className="igr:items-center">
                {mine && (waits ? data !== undefined : data?.needs_approval) ? (
                    <p className="igr:mr-auto igr:basis-full igr:text-support igr:text-muted-foreground">
                        {t(waits ? (data?.needs_approval ? 'flowsWaiting.library.draftWithMeta' : 'flowsWaiting.library.draftHelp') : 'flows.library.previewSheet.approval')}
                    </p>
                ) : null}
                {flow.module ? (
                    <Button asChild>
                        <Link to={`/w/${workspace.id}/${flow.module}`}>{t('flows.library.configure')}</Link>
                    </Button>
                ) : flow.created_flow_id ? (
                    <Button asChild>
                        <Link to={`/w/${workspace.id}/flujos/${flow.created_flow_id}`}>{t('flows.library.open')}</Link>
                    </Button>
                ) : canManage && waits ? (
                    <Button loading={pending} onClick={() => create(false)}>
                        {t('flowsWaiting.library.draft')}
                    </Button>
                ) : canManage ? (
                    <>
                        <Button variant="outline" loading={pending && variables?.activate === false} onClick={() => create(false)}>
                            {t('flows.library.customize')}
                        </Button>
                        {flow.missing_templates.length === 0 ? (
                            <Button loading={pending && variables?.activate === true} onClick={() => create(true)}>
                                {t('flows.library.activate')}
                            </Button>
                        ) : null}
                    </>
                ) : (
                    <Button variant="outline" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                )}
            </SheetFooter>
        </>
    );
}

/** Lo que hace falta para que sirva (0.93.0): lo que ya está y, a lo que falta, dónde se resuelve. */
function Needs({ needs }: { needs: LibraryNeed[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <SheetSection title={t('flowsWaiting.library.needs')}>
            <ul className="igr:space-y-1.5">
                {needs.map((n) => (
                    <li key={n.path} className="igr:flex igr:items-start igr:gap-2">
                        {n.ready ? <CircleCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden /> : <CircleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning" aria-hidden />}
                        <span className="igr:min-w-0">
                            <span className="igr:sr-only">{t(n.ready ? 'flowsWaiting.library.ready' : 'flowsWaiting.library.lacks')}</span> {n.text}{' '}
                            {n.ready ? null : (
                                <Link to={`/w/${workspace.id}/${n.path}`} className={SIDE_LINK}>
                                    {n.action}
                                </Link>
                            )}
                        </span>
                    </li>
                ))}
            </ul>
        </SheetSection>
    );
}

/** Los mensajes con su momento y, al abrir uno, cómo le llega a la persona con datos de ejemplo; y lo demás que hace (0.93.0). */
function Messages({ data }: { data: LibraryFlowPreview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useFlowOptions(workspace.id);
    if (!data.graph) return null;
    const byNode = new Map(data.messages.map((m) => [m.node_id, m]));
    return (
        <WhatHappens graph={data.graph} options={options.data}>
            <SendList
                graph={data.graph}
                textOf={(node) => {
                    if (node.type === 'send_push') return messageExcerpt(t, pushNodeConfig(node.config).title);
                    const m = byNode.get(node.id);
                    return (m?.channel === 'email' ? m.subject : m?.text) ?? (m && !m.in_library ? t('flows.library.previewSheet.chosenTemplate') : null);
                }}
                couponIn={(node) => byNode.get(node.id)?.coupon === true}
                detailOf={(node) => <MessagePreview node={node} message={byNode.get(node.id)} business={workspace.name} />}
            />
            <p className="igr:text-caption igr:text-muted-foreground">{t('flows.library.previewSheet.sample')}</p>
        </WhatHappens>
    );
}

/** El descuento: cuánto, hasta cuándo y, si queda algo por enviar sin él, el interruptor para no darlo. */
function DiscountSection({ data, editable, choice, onChoice }: { data: LibraryFlowPreview; editable: boolean; choice: DiscountChoice; onChoice: (choice: DiscountChoice) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const discount = data.discount;
    if (!discount) return null;
    if (!editable) {
        return (
            <SheetSection title={t('discount.title')}>
                <p>{t('discount.gives', { percent: discount.percent })}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('discount.about', { count: discount.expires_in_days })}</p>
            </SheetSection>
        );
    }
    return (
        <SheetSection title={t('discount.title')}>
            <DiscountField discount={discount} choice={choice} onChoice={onChoice} />
            {choice.given && !data.coupons_available ? (
                // Con una web conectada que no puede crearlos (0.95.0) no hay nada que conectar: se dice qué hacer en su lugar.
                <Callout
                    tone="warning"
                    action={
                        websCan(workspace, 'coupons') ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/sitios`}>{t('discount.connectStore')}</Link>
                            </Button>
                        ) : undefined
                    }
                >
                    {t(websCan(workspace, 'coupons') ? 'discount.noStore' : 'discount.webCannot')}
                </Callout>
            ) : null}
        </SheetSection>
    );
}

/** Todos los pasos, también los que la persona no ve (esperas, preguntas, avisos al equipo). Plegado: lo que importa ya está arriba. */
function Journey({ data }: { data: LibraryFlowPreview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useFlowOptions(workspace.id);
    const [open, setOpen] = useState(false);
    if (!data.graph) return null;
    // Las plantillas de la biblioteca todavía no están instaladas: el nombre sale de la vista previa.
    const withNames: FlowOptions | undefined = options.data
        ? {
              ...options.data,
              templates: [
                  ...options.data.templates,
                  ...data.messages
                      .flatMap((m) => (m.channel === 'push' || m.channel === 'chat' ? [] : [{ ...m, channel: m.channel }]))
                      .filter((m) => m.name !== null && !options.data.templates.some((tpl) => tpl.library_key === m.template_key))
                      .map((m) => ({ id: `lib:${m.template_key}`, name: m.name ?? templateKeyName(t, m.template_key), channel: m.channel, category: m.kind, library_key: m.template_key, status: 'ready' })),
              ],
          }
        : undefined;
    return (
        <div className="igr:space-y-3">
            <Button variant="ghost" size="sm" className="igr:-ml-2" aria-expanded={open} onClick={() => setOpen(!open)}>
                <ChevronDown className={cn('igr:transition-transform', open && 'igr:rotate-180')} />
                {t(open ? 'flows.library.previewSheet.hideJourney' : 'flows.library.previewSheet.journey')}
            </Button>
            {open ? <FlowOutlineList graph={data.graph} options={withNames} trigger={data.trigger ?? { type: null }} goal={data.goal} issues={{}} /> : null}
        </div>
    );
}

/** El mensaje de un paso, como le llega a la persona (con datos de ejemplo). */
function MessagePreview({ node, message: m, business }: { node: GraphNode; message: LibraryMessage | undefined; business: string }) {
    const { t } = useTranslation();
    if (node.type === 'send_push') {
        // El aviso del navegador se ve con el título y el texto del paso: no tiene plantilla.
        const cfg = pushNodeConfig(node.config);
        return (
            <div className="igr:max-w-[340px]">
                <NotificationPreviewPanel title={cfg.title} body={cfg.body} image={cfg.link === 'product'} />
            </div>
        );
    }
    if (!m || !m.in_library || (m.text === null && m.subject === null)) {
        return <p className="igr:text-support igr:text-muted-foreground">{t('flows.library.previewSheet.chosenTemplate')}</p>;
    }
    if (m.channel === 'email') {
        return <EmailMock business={business} subject={m.subject} preheader={m.preheader} text={m.text} />;
    }
    return (
        <div className="igr:space-y-2">
            <PhoneMock business={business} variant={m.channel === 'sms' ? 'sms' : 'whatsapp'} compact className="igr:max-w-[300px]">
                {m.channel === 'sms' ? <SmsBubble text={m.text ?? ''} /> : <WaBubble body={m.text ?? ''} buttons={m.buttons.map((b) => ({ text: b }))} />}
            </PhoneMock>
            {m.channel === 'chat' ? <p className="igr:text-center igr:text-caption igr:text-muted-foreground">{t('flowsWaiting.library.chat')}</p> : null}
        </div>
    );
}
