import { Plus } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { AskWho } from '@/features/connections/AskWho';
import { GuideBullets } from '@/features/guides/GuideParts';
import { textList } from '@/features/guides/model';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { type Mailbox, useMailboxes } from './api';
import { MailboxRow } from './MailboxRow';
import type { WizardStep } from './MailboxWizard';

const MailboxWizard = lazy(() => import('./MailboxWizard'));

/**
 * «Recibir» en la tarjeta del correo (0.96.0, docs/diseno/correo-que-entra.md §2): para qué sirve, las direcciones del negocio que se
 * reenvían a la bandeja y cómo va cada una. `canReply`: ya hay con qué enviar, así que se puede contestar desde el chat.
 */
export function ReceivePanel({ canReply, onConnectSending }: { canReply: boolean; onConnectSending: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const canAttend = useCan('useInbox');
    const boxes = useMailboxes(workspace.id);
    const [wizard, setWizard] = useState<{ box: Mailbox | null; step: WizardStep } | null>(null);
    if (blockedByError(boxes)) return <ErrorState error={boxes.error} onRetry={() => void boxes.refetch()} />;
    if (boxes.data === undefined) return <Skeleton className="igr:h-40 igr:w-full" />;
    const { data: list, ready, max, auto_assign: autoAssign } = boxes.data;
    const full = list.length >= max;
    const add = () => setWizard({ box: null, step: 'address' });
    return (
        <div className="igr:space-y-4">
            <StaleLine query={boxes} />
            {list.length === 0 ? (
                <>
                    <p className="igr:text-support igr:text-muted-foreground">{t('emailIn.intro.lead')}</p>
                    <GuideBullets items={textList(t('emailIn.intro.points', { returnObjects: true }))} />
                    {canManage ? (
                        <Button type="button" onClick={add} aria-haspopup="dialog">
                            <Plus aria-hidden />
                            {t('emailIn.intro.start')}
                        </Button>
                    ) : null}
                </>
            ) : (
                <section aria-labelledby="correos-recibidos">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <h3 id="correos-recibidos" className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                            {t('emailIn.list.title')}
                        </h3>
                        {canManage && ready && !full ? (
                            <Button type="button" size="sm" variant="outline" onClick={add} aria-haspopup="dialog">
                                <Plus aria-hidden />
                                {t('emailIn.list.add')}
                            </Button>
                        ) : null}
                    </div>
                    <ul className="igr:divide-y igr:divide-border/70">
                        {list.map((box) => (
                            <MailboxRow key={box.id} box={box} autoAssign={autoAssign} canManage={canManage} onContinue={(step) => setWizard({ box, step })} />
                        ))}
                    </ul>
                </section>
            )}
            {!ready ? <p className="igr:text-support igr:text-muted-foreground">{t('emailIn.intro.notReady')}</p> : full ? <p className="igr:text-support igr:text-muted-foreground">{t('emailIn.list.full', { count: max })}</p> : null}
            {list.length > 0 ? (
                <p className="igr:border-t igr:pt-4 igr:text-support igr:text-muted-foreground">
                    {t('emailIn.list.others')}{' '}
                    {canAttend ? (
                        <Link to={`/w/${workspace.id}/bandeja/otros-correos`} className="igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline">
                            {t('emailIn.list.openOthers')}
                        </Link>
                    ) : null}
                </p>
            ) : null}
            {canManage ? null : (
                <p className="igr:text-support igr:text-muted-foreground">
                    <AskWho what="connect" />
                </p>
            )}
            {wizard !== null ? (
                <Suspense fallback={null}>
                    <MailboxWizard
                        start={wizard.box}
                        at={wizard.step}
                        canReply={canReply}
                        onClose={() => setWizard(null)}
                        onConnectSending={() => {
                            setWizard(null);
                            onConnectSending();
                        }}
                    />
                </Suspense>
            ) : null}
        </div>
    );
}
