import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { describeNode } from './builder/describe';
import { metaOf } from './catalog';
import { sendMoments, stepMoments, whenText } from './moments';
import { SheetSection } from './reviewParts';
import type { FlowOptions, Graph } from './types';

/**
 * Lo que va a pasar al activarla: los mensajes que salen (`children`, 0.84.0) y lo que le hace al chat, al cliente o al equipo (0.93.0), cada cosa con su
 * momento. La que cierra chats sin escribirle a nadie tiene que decirlo antes de prenderla. Lo usan «Revisar y activar» y la biblioteca.
 */
export function WhatHappens({ graph, options, children }: { graph: Graph; options: FlowOptions | undefined; children: ReactNode }) {
    const { t } = useTranslation();
    const steps = stepMoments(graph);
    const writes = sendMoments(graph).length > 0;
    return (
        <>
            {writes || steps.length === 0 ? <SheetSection title={t('flows.moments.title')}>{children}</SheetSection> : null}
            {steps.length > 0 ? (
                <SheetSection title={t('flowsWaiting.does.title')}>
                    <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:bg-muted/60">
                        {steps.map(({ node, when, choice }) => {
                            const Icon = metaOf(node.type).icon;
                            const { title, summary, incomplete } = describeNode(t, node, { options });
                            return (
                                <li key={node.id} className="igr:flex igr:items-start igr:gap-3 igr:px-4 igr:py-3">
                                    <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-support igr:text-muted-foreground">
                                            <span className="igr:font-medium igr:text-foreground">{whenText(t, when)}</span>
                                            {' · '}
                                            {title}
                                            {choice ? ` · ${t('flows.moments.choice')}` : null}
                                        </span>
                                        <span className={cn('igr:mt-0.5 igr:line-clamp-2', incomplete && 'igr:text-warning')}>{summary}</span>
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                    {writes ? null : <p className="igr:text-support igr:text-muted-foreground">{t('flowsWaiting.does.quiet')}</p>}
                </SheetSection>
            ) : null}
        </>
    );
}
