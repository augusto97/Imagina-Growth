import { FileText, Film, Music, Trash2, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { ErrorState } from '@/components/ui/misc';
import { SIDE_LINK, SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { leadFileUrl, useLeadFileActions, useLeadFiles } from './api';
import { FILE_TYPES, fileSize, uploadProblem } from './files';
import type { LeadFile } from './types';

/** Los que se ven de una vez; el resto, detrás de un botón. */
const FIRST = 5;

/**
 * Los archivos de una venta (0.92.0, docs/diseno/venta-en-el-chat.md §7): los que se guardaron desde el chat y los que subió el equipo. Van aparte de los
 * del chat, que se vencen. Los ve, los sube y los borra quien puede abrir la venta.
 */
export function LeadFilesCard({ leadId }: { leadId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const files = useLeadFiles(workspace.id, leadId);
    const { upload, remove } = useLeadFileActions(workspace.id);
    const input = useRef<HTMLInputElement>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [all, setAll] = useState(false);
    const [removing, setRemoving] = useState<LeadFile | null>(null);
    const list = files.data?.files ?? [];
    const shown = all ? list : list.slice(0, FIRST);
    const number = (n: number) => formatNumber(n, workspace.locale);

    const send = (picked: File[]) => {
        if (picked.length === 0 || files.data === undefined) return;
        const wrong = uploadProblem(picked, list.length, files.data.limits);
        setProblem(wrong === null ? null : t(`leadClose.files.problems.${wrong.key}`, wrong.values));
        if (wrong !== null) return;
        upload.mutate(
            { lead: leadId, files: picked },
            {
                onSuccess: ({ saved, already }) => {
                    const before = already > 0 ? t('leadClose.files.already', { count: already, formatted: number(already) }) : undefined;
                    if (saved > 0) toast.success(t('leadClose.files.saved', { count: saved, formatted: number(saved) }), before);
                    else toast.info(before ?? '');
                },
                onError: (e) => setProblem(errorMessage(e, t)),
            },
        );
    };

    return (
        <SideSection
            title={t('leadClose.files.title')}
            titleId={`files-${leadId}`}
            meta={list.length > 0 ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{number(list.length)}</span> : null}
            action={
                <>
                    <input
                        ref={input}
                        type="file"
                        multiple
                        accept={FILE_TYPES}
                        className="igr:sr-only"
                        tabIndex={-1}
                        aria-label={t('leadClose.files.uploadFiles')}
                        onChange={(e) => {
                            send([...(e.target.files ?? [])]);
                            e.target.value = ''; // el mismo archivo se puede volver a elegir
                        }}
                    />
                    <Button type="button" size="sm" variant="ghost" loading={upload.isPending} disabled={files.data === undefined} onClick={() => input.current?.click()}>
                        <Upload aria-hidden />
                        {t('leadClose.files.upload')}
                    </Button>
                </>
            }
        >
            {blockedByError(files) ? (
                <ErrorState error={files.error} onRetry={() => void files.refetch()} />
            ) : files.data === undefined ? (
                <Skeleton className="igr:h-10" />
            ) : list.length === 0 ? (
                <p className="igr:text-muted-foreground">{t('leadClose.files.empty')}</p>
            ) : (
                <ul className="igr:space-y-2">
                    {shown.map((f) => (
                        <FileRow key={f.id} file={f} onRemove={() => setRemoving(f)} />
                    ))}
                </ul>
            )}
            {problem !== null ? (
                <p role="alert" className="igr:mt-2 igr:text-destructive">
                    {problem}
                </p>
            ) : null}
            {list.length > FIRST ? (
                <Button variant="link" size="sm" className="igr:h-8 igr:text-caption igr:pointer-coarse:h-10" aria-expanded={all} onClick={() => setAll(!all)}>
                    {all ? t('leadClose.files.less') : t('leadClose.files.more', { count: list.length - FIRST, formatted: number(list.length - FIRST) })}
                </Button>
            ) : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => !open && setRemoving(null)}
                title={t('leadClose.files.removeTitle', { name: removing?.name ?? '' })}
                description={t(removing?.from === 'chat' ? 'leadClose.files.removeHelpChat' : 'leadClose.files.removeHelp')}
                confirmLabel={t('leadClose.files.remove')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    removing !== null &&
                    remove.mutate(removing.id, {
                        onSuccess: () => {
                            setRemoving(null);
                            toast.success(t('leadClose.files.removed'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </SideSection>
    );
}

function FileRow({ file, onRemove }: { file: LeadFile; onRemove: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usesInbox = useCan('useInbox');
    const Icon = file.mime.startsWith('audio/') ? Music : file.mime.startsWith('video/') ? Film : FileText;
    const about = [fileSize(file.size, workspace.locale), file.added_by, formatDateTime(file.at, workspace.locale, workspace.timezone)].filter(Boolean).join(' · ');
    return (
        <li className="igr:flex igr:items-center igr:gap-2.5">
            {file.image ? (
                <img src={leadFileUrl(workspace.id, file.id, true)} alt="" loading="lazy" className="igr:size-10 igr:shrink-0 igr:rounded-md igr:border igr:object-cover" />
            ) : (
                <span className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-muted igr:text-muted-foreground">
                    <Icon className="igr:size-4" aria-hidden />
                </span>
            )}
            <div className="igr:min-w-0 igr:flex-1">
                <a
                    href={leadFileUrl(workspace.id, file.id, file.image)}
                    {...(file.image ? { target: '_blank', rel: 'noreferrer' } : {})}
                    title={file.name}
                    className="igr:block igr:truncate igr:rounded-sm igr:font-medium igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    {file.name}
                </a>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {about}
                    {file.conversation !== null && usesInbox ? (
                        <>
                            {' · '}
                            <Link to={`/w/${workspace.id}/bandeja/${file.conversation}`} className={cn(SIDE_LINK, 'igr:text-caption')}>
                                {t('leadClose.files.seeChat')}
                            </Link>
                        </>
                    ) : null}
                </p>
            </div>
            <Button type="button" variant="ghost" size="icon" className="igr:size-8 igr:shrink-0" aria-label={t('leadClose.files.removeFor', { name: file.name })} title={t('leadClose.files.remove')} onClick={onRemove}>
                <Trash2 />
            </Button>
        </li>
    );
}
