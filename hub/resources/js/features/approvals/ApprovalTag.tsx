import { CheckCheck, Clock, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { approvalLine } from './status';

const LOOK = {
    info: { Icon: Clock, text: 'igr:text-info' },
    success: { Icon: CheckCheck, text: 'igr:text-success' },
    warning: { Icon: TriangleAlert, text: 'igr:text-warning' },
};

/** «Esperando que Laura la apruebe», junto al estado de la campaña (0.94.0): en la lista y en el calendario. */
export function ApprovalTag({ campaign, className }: { campaign: Parameters<typeof approvalLine>[1]; className?: string }) {
    const { t } = useTranslation();
    const line = approvalLine(t, campaign);
    if (line === null) return null;
    const { Icon, text } = LOOK[line.tone];
    return (
        <span className={cn('igr:inline-flex igr:min-w-0 igr:items-start igr:gap-1 igr:text-caption igr:font-medium', text, className)}>
            <Icon className="igr:mt-0.5 igr:size-3 igr:shrink-0" strokeWidth={2.4} aria-hidden />
            {line.text}
        </span>
    );
}
