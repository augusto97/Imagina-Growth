import { CircleAlert, CircleCheck, CloudOff, LoaderCircle } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import type { SaveState } from './useQuoteDraft';

/** Cómo va lo que se escribe: se guarda solo, y si no se puede se dice por qué. Nadie tiene que adivinar si quedó. */
export function SaveLine({ state, dirty, explicit, touched, conflict }: { state: SaveState; dirty: boolean; explicit: boolean; touched: boolean; conflict: boolean }) {
    const { t } = useTranslation();
    const key =
        state.kind === 'offline' ? 'offline'
        : state.kind === 'failed' ? 'failed'
        : conflict ? 'conflict'
        : state.kind === 'blocked' && dirty ? 'blocked'
        : explicit ? (dirty ? 'unsaved' : null)
        : state.kind === 'saving' ? 'saving'
        : dirty ? 'typing'
        : state.kind === 'saved' ? 'saved'
        : touched ? null
        : 'auto';
    const bad = key === 'offline' || key === 'failed' || key === 'blocked' || key === 'conflict';
    const Icon = key === 'offline' ? CloudOff : bad ? CircleAlert : key === 'saving' ? LoaderCircle : key === 'saved' ? CircleCheck : null;
    return (
        <span role="status" className={cn('igr:flex igr:min-h-5 igr:items-center igr:gap-1.5', bad && 'igr:font-medium igr:text-warning')}>
            {Icon === null ? null : <Icon className={cn('igr:size-3.5 igr:shrink-0', key === 'saving' && 'igr:animate-spin igr:motion-reduce:animate-none')} aria-hidden />}
            {key === null ? null : state.kind === 'failed' ? state.message : t(`salesQuotes.save.${key}`)}
        </span>
    );
}
