import { ArrowLeft, Pencil } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useChooseHelp, useHelpItem } from './api';
import { FindingsList } from './HelpFields';
import { markFindings, policyPlace } from './logic';
import type { HelpFinding, HelpItem } from './types';

/**
 * Una respuesta que parece del equipo o que salió de un chat, entera y con lo que se encontró marcado, para decidir: corregirla, mostrarla
 * así o no (0.91.0). Se acepta exactamente lo que se leyó: si alguien la cambia entretanto, el hub la devuelve y se lee otra vez.
 */
export function ReadAnswer({ item, onBack, onEdit, onDone }: { item: HelpItem; onBack?: () => void; onEdit: (item: HelpItem) => void; onDone: (shown: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const answer = useHelpItem(workspace.id, item.id);
    const choose = useChooseHelp(workspace.id);
    const [changed, setChanged] = useState(false);
    const now = answer.data;
    const findings = now?.findings ?? item.findings;
    const place = policyPlace(workspace.id, item.id);

    const decide = (show: boolean) =>
        choose.mutate([show ? { id: item.id, show, reviewed: findings.map((finding) => finding.mark) } : { id: item.id, show }], {
            onSuccess: ({ pending }) => {
                if (pending.length === 0) return onDone(show);
                setChanged(true);
                void answer.refetch();
            },
        });

    return (
        <div className="igr:space-y-4">
            <DialogHeader>
                {onBack ? (
                    <Button type="button" variant="ghost" size="sm" className="igr:-ml-2.5 igr:w-fit" onClick={onBack}>
                        <ArrowLeft aria-hidden />
                        {t('helpPage.read.back')}
                    </Button>
                ) : null}
                <DialogTitle>{item.title}</DialogTitle>
                <DialogDescription>{t('helpPage.read.help')}</DialogDescription>
            </DialogHeader>
            {changed ? <Callout tone="info">{t('helpPage.read.changed')}</Callout> : null}
            {findings.length > 0 ? (
                <Callout tone="warning" title={t('helpPage.read.why')}>
                    <FindingsList findings={findings} />
                </Callout>
            ) : null}
            {blockedByError(answer) ? (
                <ErrorState error={answer.error} onRetry={() => void answer.refetch()} />
            ) : now ? (
                <Marked text={now.body} findings={findings} label={t('helpPage.read.text')} />
            ) : (
                <Skeleton className="igr:h-32 igr:w-full igr:rounded-lg" />
            )}
            <DialogFooter>
                {item.state === 'held' ? (
                    <Button type="button" variant="ghost" loading={choose.isPending && choose.variables[0]?.show === false} onClick={() => decide(false)}>
                        {t('helpPage.answer.hide')}
                    </Button>
                ) : null}
                {place !== null ? (
                    <Button variant="outline" asChild>
                        <Link to={place}>
                            <Pencil aria-hidden />
                            {t('helpPage.read.edit')}
                        </Link>
                    </Button>
                ) : (
                    <Button type="button" variant="outline" onClick={() => onEdit(item)}>
                        <Pencil aria-hidden />
                        {t('helpPage.read.edit')}
                    </Button>
                )}
                <Button type="button" disabled={now === undefined} loading={choose.isPending && choose.variables[0]?.show === true} onClick={() => decide(true)}>
                    {t('helpPage.read.asIs')}
                </Button>
            </DialogFooter>
        </div>
    );
}

function Marked({ text, findings, label }: { text: string; findings: readonly HelpFinding[]; label: string }) {
    return (
        // Una región con su propio desplazamiento se recorre también con el teclado.
        <div role="region" aria-label={label} tabIndex={0} className="igr:max-h-[46vh] igr:overflow-y-auto igr:rounded-lg igr:bg-muted/60 igr:p-3.5 igr:text-body igr:break-words igr:whitespace-pre-wrap igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none">
            {markFindings(text, findings).map((piece, i) =>
                piece.marked ? (
                    <mark key={i} className="igr:box-decoration-clone igr:rounded-sm igr:bg-warning-soft igr:px-0.5 igr:text-foreground igr:ring-1 igr:ring-warning-line">
                        {piece.text}
                    </mark>
                ) : (
                    <span key={i}>{piece.text}</span>
                ),
            )}
        </div>
    );
}
