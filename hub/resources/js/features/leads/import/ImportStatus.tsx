import { useTranslation } from 'react-i18next';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import type { ImportStatus as Status } from './api';

const TONE: Record<Status, BadgeProps['variant']> = {
    reading: 'default',
    draft: 'secondary',
    checking: 'default',
    ready: 'default',
    queued: 'default',
    running: 'default',
    completed: 'success',
    failed: 'destructive',
    undoing: 'default',
    undone: 'secondary',
};

/** En qué va un embudo que se está trayendo. */
export function ImportStatus({ status }: { status: Status }) {
    const { t } = useTranslation();
    return <Badge variant={TONE[status]}>{t(`leadsImport.status.${status}`)}</Badge>;
}
