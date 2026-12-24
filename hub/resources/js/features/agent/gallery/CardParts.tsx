import { FlaskConical, RefreshCw, SquareArrowOutUpRight, Wrench } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { TOUCH_LINE } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { sheetsCard } from '@/features/sheets/SheetChooser';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import type { AgentAction } from '../actions';
import { useRereadAction } from './api';
import { galleryIcon } from './icons';
import { appDetail, sheetDetail, type Trouble } from './types';

/* Lo de las hojas y las apps en la lista de acciones (0.90.0): con qué trabaja cada una y qué la arregla. */

const usesSheet = (a: Pick<AgentAction, 'type'>): boolean => a.type === 'sheet_lookup' || a.type === 'sheet_append';
const fromList = (a: AgentAction): boolean => a.type === 'http' && typeof (a.detail as { template?: unknown }).template === 'string';

const troubleIn = (a: AgentAction): Trouble | null => (usesSheet(a) || fromList(a) ? ((a.detail as { problem?: Trouble | null }).problem ?? null) : null);

/** Con qué trabaja: la hoja con sus columnas (y el enlace para abrirla), o la app. */
export function ActionSource({ a }: { a: AgentAction }) {
    const { t } = useTranslation();
    if (fromList(a)) {
        const detail = appDetail(a);
        const { icon: Icon } = galleryIcon(detail.icon);
        return (
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {detail.app}
            </p>
        );
    }
    if (!usesSheet(a)) return null;
    const { sheet, columns, hidden } = sheetDetail(a);
    if (sheet === null) return null;
    const { icon: Icon } = galleryIcon(a.type);
    const titles = columns.map((c) => c.title);
    return (
        <div className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
            <Icon className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
            <div className="igr:min-w-0 igr:space-y-0.5">
                <p>
                    <a
                        href={sheet.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className={cn(TOUCH_LINE, 'igr:inline-flex igr:max-w-full igr:items-center igr:gap-1 igr:rounded igr:font-medium igr:text-foreground igr:underline-offset-2 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none')}
                    >
                        <span className="igr:min-w-0 igr:break-words">{t('actionGallery.card.sheet', { file: sheet.file_name, tab: sheet.tab_name })}</span>
                        <SquareArrowOutUpRight className="igr:size-3 igr:shrink-0" aria-hidden />{' '}
                        <span className="igr:sr-only">{t('guides.ui.opensNewTab')}</span>
                    </a>
                </p>
                <p className="igr:line-clamp-2 igr:break-words">
                    {t(a.type === 'sheet_lookup' ? 'actionGallery.card.says' : 'actionGallery.card.fills', { list: titles.join(', ') })}
                    {hidden !== undefined && hidden > 0 ? ` ${t('actionGallery.card.hidden', { count: hidden })}` : null}
                </p>
            </div>
        </div>
    );
}

/** Lo que le pasa a una que todavía no está en pausa (de una en pausa ya lo dice su aviso). */
export function ActionTrouble({ a }: { a: AgentAction }) {
    const trouble = troubleIn(a);
    return trouble === null || a.down ? null : <Callout tone="warning">{trouble.text}</Callout>;
}

/** El botón que la arregla: volver a conectar, leer otra vez la hoja, ir al paso donde se cambia o, si falla el sistema, probarla. */
export function FixButton({ a, onOpen }: { a: AgentAction; onOpen: (at: 'fix' | 'test') => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const trouble = troubleIn(a);
    const reread = useReread();
    if (trouble === null) {
        return a.down ? (
            <Button type="button" size="sm" onClick={() => onOpen('test')}>
                <FlaskConical aria-hidden />
                {t('agent.actions.test.run')}
            </Button>
        ) : null;
    }
    if (trouble.fix === null) return null;
    if (trouble.fix === 'connect') {
        return (
            <Button asChild size="sm">
                <Link to={sheetsCard(workspace.id)}>{t('actionGallery.fix.connect')}</Link>
            </Button>
        );
    }
    if (trouble.fix === 'retry' && usesSheet(a)) {
        return (
            <Button type="button" size="sm" loading={reread.busy} onClick={() => reread.run(a)}>
                <RefreshCw aria-hidden />
                {t('actionGallery.fix.retry')}
            </Button>
        );
    }
    return (
        <Button type="button" size="sm" onClick={() => onOpen('fix')}>
            <Wrench aria-hidden />
            {t(`actionGallery.fix.${trouble.fix}`)}
        </Button>
    );
}

/**
 * «Leer ahora»: el agente contesta con lo que dice la hoja en este momento, sin esperar los cinco minutos. En una pausada por su hoja, también es la
 * manera de decir que ya se arregló en Google (volver a poner el título o la pestaña).
 */
export function ReadNow({ a }: { a: AgentAction }) {
    const { t } = useTranslation();
    const reread = useReread();
    const trouble = troubleIn(a);
    const useful = trouble === null ? a.type === 'sheet_lookup' && !a.down : usesSheet(a) && (trouble.fix === 'columns' || trouble.fix === 'sheet');
    if (a.status !== 'active' || !useful) return null;
    return (
        <Button type="button" size="sm" variant="ghost" loading={reread.busy} onClick={() => reread.run(a)}>
            <RefreshCw aria-hidden />
            {t('actionGallery.card.readNow')}
        </Button>
    );
}

function useReread(): { busy: boolean; run: (a: AgentAction) => void } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const reread = useRereadAction(workspace.id);
    return {
        busy: reread.isPending,
        run: (a) =>
            reread.mutate(a.id, {
                onSuccess: ({ ok, problem }) => {
                    if (ok) toast.success(t(a.type === 'sheet_lookup' ? 'actionGallery.card.readDone' : 'actionGallery.card.fineNow'));
                    else toast.error(problem?.text ?? t('errors.generic'));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            }),
    };
}
