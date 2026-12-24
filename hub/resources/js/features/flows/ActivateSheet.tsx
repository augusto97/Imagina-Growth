import { Play } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useFlowEntry, usePublishFlow } from './api';
import { describeNode } from './builder/describe';
import { PHONE_QUERY } from './builder/prefs';
import { asksWho, EntryQuestions } from './EntryDialog';
import { couponText } from './moments';
import { SheetSection, WhenFacts } from './reviewParts';
import { SendList } from './SendList';
import type { FlowDetail, FlowOptions } from './types';
import { WhatHappens } from './WhatHappens';

interface Props {
    flow: FlowDetail;
    options: FlowOptions | undefined;
    onClose: () => void;
    /** Quedó activa (`activated`) o, si Meta tiene que revisar sus mensajes, esperando. */
    onDone: (next: FlowDetail) => void;
    onError: (error: unknown) => void;
}

/** ¿Se puede activar? No le falta nada o solo falta que Meta apruebe sus mensajes: ahí queda esperando y se activa sola. */
export function readyToActivate(flow: Pick<FlowDetail, 'issues' | 'waits_for_meta'>): boolean {
    return flow.waits_for_meta === true || Object.keys(flow.issues).length === 0;
}

/**
 * «Revisar y activar» (0.84.0, revisiones M16 y U6): antes de prender una automatización se ve cuándo empieza, qué va a salir y a hacer, qué
 * descuento da y a quién le escribiría ya. La publica y la activa en un paso; la misma en el constructor y en el celular.
 */
export function ActivateSheet({ flow, options, onClose, onDone, onError }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const publish = usePublishFlow(workspace.id, flow.id);
    const entry = useFlowEntry(workspace.id, flow.id, flow.revision ?? '');
    const [picked, setPicked] = useState<{ finish?: boolean; onlyNew?: boolean }>({});
    const finish = picked.finish ?? entry.data?.stale ?? false;
    const onlyNew = picked.onlyNew ?? true;
    const coupon = flow.graph.nodes.find((n) => n.type === 'coupon');
    const days = Number(coupon?.config.expires_in_days ?? 0);
    const missing = flow.missing_channels ?? [];
    const confirm = () =>
        publish.mutate(
            {
                activate: true,
                ...(entry.data?.waiting && finish ? { waiting: 'finish' as const } : {}),
                ...(entry.data && asksWho(entry.data) ? { only_new: onlyNew } : {}),
                ...(flow.revision === undefined ? {} : { base_revision: flow.revision }),
            },
            { onSuccess: onDone, onError },
        );

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side={phone ? 'bottom' : 'right'} className="igr:overflow-hidden igr:sm:max-w-xl" dirty={false}>
                <SheetHeader>
                    <SheetTitle>{flow.name}</SheetTitle>
                    <SheetDescription>{t('flows.activate.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-6">
                    <WhenFacts trigger={flow.trigger} goal={flow.goal} reentry={flow.reentry_policy} />
                    <WhatHappens graph={flow.graph} options={options}>
                        <SendList graph={flow.graph} textOf={(node) => describeNode(t, node, { options, trigger: flow.trigger, goal: flow.goal }).message ?? null} />
                    </WhatHappens>
                    {coupon ? (
                        <SheetSection title={t('discount.title')}>
                            <p>{t('flows.activate.gives', { coupon: couponText(t, coupon, workspace.currency, workspace.locale) })}</p>
                            {days > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('discount.about', { count: days })}</p> : null}
                        </SheetSection>
                    ) : null}
                    {blockedByError(entry) ? (
                        <ErrorState error={entry.error} onRetry={() => void entry.refetch()} />
                    ) : entry.isPending ? (
                        <Skeleton className="igr:h-10 igr:rounded-lg" />
                    ) : (
                        <EntryQuestions
                            flowId={flow.id}
                            entry={entry.data}
                            finish={finish}
                            onlyNew={onlyNew}
                            alone={flow.waits_for_meta === true}
                            onFinish={(v) => setPicked({ ...picked, finish: v })}
                            onOnlyNew={(v) => setPicked({ ...picked, onlyNew: v })}
                            onLeave={onClose}
                        />
                    )}
                    {missing.length > 0 ? (
                        <Callout
                            tone="warning"
                            title={missing.map((c) => t(`flows.list.missing.${c}`)).join(' · ')}
                            action={
                                <Button asChild size="sm" variant="outline">
                                    <Link to={`/w/${workspace.id}/conexiones`}>{t('flows.activate.connect')}</Link>
                                </Button>
                            }
                        >
                            {t('flows.activate.connectHelp')}
                        </Callout>
                    ) : null}
                    {flow.waits_for_meta ? <Callout tone="info">{t('flows.library.previewSheet.approval')}</Callout> : null}
                </SheetBody>
                <SheetFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button loading={publish.isPending} disabled={entry.data === undefined || missing.length > 0} onClick={confirm}>
                        <Play />
                        {t(flow.has_draft || flow.current_version === null ? 'flows.activate.publish' : 'flows.builder.activate')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
