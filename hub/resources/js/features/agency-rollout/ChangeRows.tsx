import { Minus, Pencil, Plus } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Marked } from '@/features/agent/ChangeRow';
import { wordDiff } from '@/features/agent/wordDiff';
import { cn } from '@/lib/cn';
import { byPiece, near, sides } from './describe';
import type { ChangedPart } from './types';

const MARK = {
    added: { Icon: Plus, tone: 'igr:text-success-icon' },
    changed: { Icon: Pencil, tone: 'igr:text-info-icon' },
    removed: { Icon: Minus, tone: 'igr:text-destructive-icon' },
} as const;

/** Lo que cambia, frase por frase, con el antes y el después. En un kit, pieza por pieza (0.94.0). */
export function ChangeRows({ rows, className }: { rows: ChangedPart[]; className?: string }) {
    return (
        <div className={cn('igr:space-y-5', className)}>
            {byPiece(rows).map(({ piece, rows: list }, i) => (
                <div key={piece ?? i}>
                    {piece !== null ? <h4 className="igr:mb-2.5 igr:text-support igr:font-semibold igr:break-words">{piece}</h4> : null}
                    <ul className="igr:space-y-3.5">
                        {list.map((row) => (
                            <Changed key={`${row.unit ?? ''}|${row.key}`} row={row} />
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}

function Changed({ row }: { row: ChangedPart }) {
    const { t } = useTranslation();
    const { before, after } = useMemo(() => sides(t, row), [t, row]);
    const diff = useMemo(() => (before !== null && after !== null ? wordDiff(before, after) : null), [before, after]);
    const { Icon, tone } = MARK[row.change];
    return (
        <li className="igr:flex igr:gap-2.5">
            <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', tone)} aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium igr:break-words">{row.text}</p>
                {before !== null || after !== null ? (
                    <div className="igr:mt-1.5 igr:overflow-hidden igr:rounded-lg igr:text-support">
                        {before !== null ? (
                            <Side was>{diff ? <Marked parts={near(diff.before)} className="igr:bg-destructive/15" /> : <Whole text={before} />}</Side>
                        ) : null}
                        {after !== null ? <Side>{diff ? <Marked parts={near(diff.after)} className="igr:bg-success/20 igr:font-medium" /> : <Whole text={after} />}</Side> : null}
                    </div>
                ) : null}
            </div>
        </li>
    );
}

function Side({ was = false, children }: { was?: boolean; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className={cn('igr:flex igr:gap-2 igr:px-3 igr:py-2', was ? 'igr:bg-destructive-soft igr:text-muted-foreground' : 'igr:bg-success-soft')}>
            <span className={cn('igr:font-mono', was ? 'igr:text-destructive' : 'igr:text-success')} aria-hidden>
                {was ? '−' : '+'}
            </span>
            <span className="igr:sr-only">{t(was ? 'agencyRollout.change.before' : 'agencyRollout.change.after')}</span>
            <div className="igr:min-w-0 igr:flex-1 igr:whitespace-pre-line igr:break-words">{children}</div>
        </div>
    );
}

const LONG = 320;

/** Un texto entero (nuevo, o tan distinto que marcar palabras no ayuda): el comienzo, y lo demás si lo piden. */
function Whole({ text }: { text: string }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    if (text.length <= LONG + 60) {
        return text;
    }
    return (
        <>
            {all ? text : `${text.slice(0, LONG).trimEnd()}…`}{' '}
            <Button type="button" variant="link" size="sm" className="igr:h-auto igr:px-0 igr:align-baseline" onClick={() => setAll(!all)}>
                {t(all ? 'agencyRollout.change.less' : 'agencyRollout.change.more')}
            </Button>
        </>
    );
}
