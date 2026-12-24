import { ListChecks, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useInboxAgents } from '../api';
import { useStatusClock } from '../statusClock';
import { statusText } from '../teamStatus';
import type { AfterSend } from './afterSend';
import { doesText, problemsText } from './steps';

/** Lo que se hace con el chat cuando salga el mensaje, arriba de lo escrito, con una ✕ para que esta vez no (0.88.0). */
export function AfterSendLine({ id, after, onSkip }: { id: string; after: AfterSend; onSkip: () => void }) {
    const { t } = useTranslation();
    const does = doesText(after.does);
    const why = problemsText(after.does);
    return (
        <div className="igr:flex igr:items-start igr:gap-2 igr:border-b igr:py-1.5 igr:pr-1.5 igr:pl-3 igr:pointer-coarse:items-center">
            <ListChecks className="igr:mt-1.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground igr:pointer-coarse:mt-0" aria-hidden />
            <div id={id} className="igr:min-w-0 igr:flex-1 igr:py-1 igr:text-caption">
                {does !== '' ? <p className="igr:font-medium igr:break-words">{t('inboxBulk.after.line', { does })}</p> : null}
                {after.user !== null ? <Away user={after.user} /> : null}
                {why !== null ? <p className="igr:break-words igr:text-warning">{t('inboxBulk.after.wont', { why })}</p> : null}
            </div>
            <Button type="button" size="icon" variant="ghost" className="igr:size-7 igr:shrink-0" onClick={onSkip} aria-label={t('inboxBulk.after.skip')} title={t('inboxBulk.after.skip')}>
                <X aria-hidden />
            </Button>
        </div>
    );
}

/** Lo mismo en un mensaje programado: se hace cuando salga. */
export function DoesLater({ does }: { does: string }) {
    const { t } = useTranslation();
    if (does === '') return null;
    return (
        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
            <ListChecks className="igr:mt-0.5 igr:size-3 igr:shrink-0" aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{t('inboxBulk.after.later', { does })}</span>
        </p>
    );
}

/** Si quien va a recibir el chat no está ahora, en qué anda: se le puede pasar igual, sabiéndolo. */
function Away({ user }: { user: string }) {
    const { workspace } = useWorkspace();
    const clock = useStatusClock();
    const person = useInboxAgents(workspace.id, false).data?.data.find((a) => a.id === user);
    if (person === undefined || person.online) return null;
    return (
        <p className="igr:break-words igr:text-muted-foreground">
            {person.name}: {statusText(person, clock)}
        </p>
    );
}
