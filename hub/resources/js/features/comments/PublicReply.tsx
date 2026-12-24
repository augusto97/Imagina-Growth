import { UserRound } from 'lucide-react';
import { Avatar } from '@/components/ui/avatar';
import { useWorkspace } from '@/hooks/useWorkspace';

const BUBBLE = 'igr:max-w-prose igr:rounded-xl igr:rounded-tl-sm igr:bg-card igr:px-3 igr:py-2 igr:text-support igr:break-words igr:whitespace-pre-line igr:shadow-xs';

/** Un comentario y la respuesta del negocio debajo, como se ven en la red. Va sobre un fondo tenue. */
export function PublicReply({ comment, reply }: { comment: string; reply: string }) {
    const { workspace } = useWorkspace();
    return (
        <div className="igr:space-y-2">
            <div className="igr:flex igr:items-start igr:gap-2">
                <span className="igr:grid igr:size-7 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-secondary igr:text-muted-foreground" aria-hidden>
                    <UserRound className="igr:size-4" />
                </span>
                <p className={BUBBLE}>{comment}</p>
            </div>
            <div className="igr:ml-9 igr:flex igr:items-start igr:gap-2">
                <Avatar name={workspace.name} size="sm" />
                <p className={BUBBLE}>{reply}</p>
            </div>
        </div>
    );
}
