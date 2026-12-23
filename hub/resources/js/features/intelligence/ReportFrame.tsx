import { Mail, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type MonthlyReportsIndex, type ReportKind, useReportEmail } from './reportsApi';

/* Lo que comparten el informe del mes y el de la semana (0.84.0): la hoja con su encabezado y a quién le llega. */

/** La hoja de un informe: cuál es, en qué va, lo que se puede hacer con él y su contenido, de borde a borde. */
export function ReportSheet({ id, title, status, actions, children }: { id: string; title: string; status: ReactNode; actions: ReactNode; children: ReactNode }) {
    return (
        <Card role="region" aria-labelledby={id} className="igr:overflow-hidden">
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-x-4 igr:gap-y-3 igr:p-4 igr:sm:p-5">
                <div className="igr:min-w-0">
                    <h2 id={id} data-step-title className="igr:text-section igr:font-semibold igr:outline-none igr:first-letter:uppercase">
                        {title}
                    </h2>
                    <div className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-support igr:text-muted-foreground">{status}</div>
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:empty:hidden">{actions}</div>
            </div>
            {children}
        </Card>
    );
}

/** Enviado es lo normal y va en texto, con la fecha al pasar el mouse; sin enviar sí lleva insignia. */
export function SentStatus({ at }: { at: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    if (at === null) {
        return <Badge variant="outline">{t('intelligence.hub.notSent')}</Badge>;
    }
    return <span title={formatDateTime(at, workspace.locale, workspace.timezone)}>{t('intelligence.hub.sentAt', { when: formatRelative(at, workspace.locale, now) })}</span>;
}

/** Cuántos correos se nombran antes de «y N más». */
const NAMED = 3;

/** Cuándo y a quién le llega por correo, y el interruptor de quien mira (cada persona cambia solo lo suyo). */
export function ReportDelivery({ kind, index }: { kind: ReportKind; index: MonthlyReportsIndex }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useReportEmail(workspace.id);
    const { count, masked } = index.recipients[kind];
    const names = masked.slice(0, NAMED);
    const rest = count - names.length;
    const who = new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format([...names, ...(rest > 0 ? [t('intelligence.hub.moreRecipients', { count: rest })] : [])]);
    const Icon = count === 0 ? TriangleAlert : Mail;
    return (
        // El correo trae el enlace a este interruptor (`#correo`).
        <Card id="correo" className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-3 igr:px-4 igr:py-3 igr:sm:px-5">
            <p className="igr:flex igr:min-w-0 igr:flex-[1_1_18rem] igr:gap-2 igr:text-support igr:text-muted-foreground">
                <Icon className={count === 0 ? 'igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning' : 'igr:mt-0.5 igr:size-4 igr:shrink-0'} aria-hidden />
                <span className="igr:min-w-0 igr:break-words">{count === 0 ? t('intelligence.hub.nobody') : t(`intelligence.hub.${kind}When`, { who })}</span>
            </p>
            {index.emails ? (
                <Switch
                    size="sm"
                    checked={index.emails[kind]}
                    onCheckedChange={(on) => save.mutate({ report: kind, on }, { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) })}
                    label={t('intelligence.hub.receive')}
                />
            ) : null}
        </Card>
    );
}
