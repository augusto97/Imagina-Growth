import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { BubbleText } from '../Bubble';
import { Marked } from '../search/Marked';
import type { ConversationNote } from '../types';
import { markNames } from './names';

/** El texto de una nota interna con los nombres del equipo resaltados (0.88.0); el de quien la lee, con el color de la marca. Lo que se busca en el chat se resalta también aquí. */
export function NoteText({ n, meta }: { n: ConversationNote; meta: ReactNode }) {
    const mark = (text: string): ReactNode =>
        markNames(text, n.mentions).map((p, i) =>
            p.mention ? (
                <mark key={i} className={cn('igr:rounded-sm igr:bg-card igr:box-decoration-clone igr:px-1 igr:font-medium', p.mention.me ? 'igr:text-primary' : 'igr:text-foreground')}>
                    <Marked text={p.text} />
                </mark>
            ) : (
                <Marked key={i} text={p.text} />
            ),
        );
    return <BubbleText text={n.body} meta={meta} mark={mark} />;
}
