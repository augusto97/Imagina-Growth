import { FileText, ImageOff, LoaderCircle, Mic, Paperclip, Video, X } from 'lucide-react';
import { type ClipboardEvent, type DragEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button, type ButtonProps } from '@/components/ui/button';
import { TOUCH_AROUND, TOUCH_TALL } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { caseFileUrl } from './api';
import { fits, weight } from './cases';
import { ACCEPT, lighter } from './photos';
import type { CaseFile, CaseLimits } from './types';

/*
 * Los archivos de un caso (0.91.0): ver los que ya tiene y elegir los que se van a mandar. Las fotos se achican antes de subirlas
 * (`photos.ts`), así una del celular no tarda ni se pasa del peso.
 */

const kindIcon = (mime: string) => (mime.startsWith('audio/') ? Mic : mime.startsWith('video/') ? Video : FileText);

/** Las fotos se ven de una vez y se abren en otra pestaña; lo demás se descarga. */
export function CaseFileList({ id, files, className }: { id: string; files: CaseFile[]; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [broken, setBroken] = useState<string[]>([]);
    if (files.length === 0) return null;
    const photos = files.filter((f) => f.image);
    const others = files.filter((f) => !f.image);
    return (
        <div className={cn('igr:space-y-2', className)}>
            {photos.length > 0 ? (
                <ul className="igr:flex igr:flex-wrap igr:gap-2" aria-label={t('cases.files.photos')}>
                    {photos.map((f) => (
                        <li key={f.id}>
                            <a
                                href={caseFileUrl(workspace.id, id, f.id, true)}
                                target="_blank"
                                rel="noreferrer"
                                aria-label={t('cases.files.see', { name: f.name })}
                                className="igr:flex igr:size-20 igr:items-center igr:justify-center igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted igr:outline-none igr:transition-shadow igr:hover:shadow-md igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                            >
                                {broken.includes(f.id) ? (
                                    <ImageOff className="igr:size-5 igr:text-muted-foreground" aria-hidden />
                                ) : (
                                    <img src={caseFileUrl(workspace.id, id, f.id, true)} alt="" loading="lazy" className="igr:size-full igr:object-cover" onError={() => setBroken((b) => [...b, f.id])} />
                                )}
                            </a>
                        </li>
                    ))}
                </ul>
            ) : null}
            {others.length > 0 ? (
                <ul className="igr:space-y-1">
                    {others.map((f) => {
                        const Icon = kindIcon(f.mime);
                        return (
                            <li key={f.id}>
                                <a
                                    href={caseFileUrl(workspace.id, id, f.id)}
                                    download
                                    className={cn(TOUCH_TALL, 'igr:inline-flex igr:max-w-full igr:items-center igr:gap-1.5 igr:rounded-md igr:border igr:bg-card igr:px-2.5 igr:py-1.5 igr:text-support igr:hover:bg-accent')}
                                >
                                    <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    <span className="igr:min-w-0 igr:truncate">{f.name}</span>
                                    <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{weight(f.size, workspace.locale)}</span>
                                </a>
                            </li>
                        );
                    })}
                </ul>
            ) : null}
        </div>
    );
}

export interface PickedFiles {
    files: File[];
    /** Se están achicando. */
    busy: boolean;
    full: boolean;
    add: (files: readonly File[]) => void;
    remove: (file: File) => void;
    clear: () => void;
    /** Pegar una captura o arrastrar un archivo a la caja. */
    drop: { onPaste: (e: ClipboardEvent) => void; onDragOver: (e: DragEvent) => void; onDrop: (e: DragEvent) => void };
}

/** Los archivos que se van a mandar. `have`: los que ya ocupan lugar en el mismo envío (los del chat). */
export function usePickedFiles(limits: CaseLimits, start: File[] = [], have: readonly { name: string; type: string; size: number }[] = []): PickedFiles {
    const { t } = useTranslation();
    const [files, setFiles] = useState(start);
    const [working, setWorking] = useState(0);
    const now = useRef(files);
    const set = (next: File[]) => {
        now.current = next;
        setFiles(next);
    };
    const add = (picked: readonly File[]) => {
        if (picked.length === 0) return;
        setWorking((n) => n + 1);
        void Promise.all(picked.map((file) => lighter(file, limits)))
            .then((light) => {
                const { ok, skipped } = fits(light, [...have, ...now.current], limits);
                if (ok.length > 0) set([...now.current, ...ok]);
                const say = (why: keyof typeof skipped, values: Record<string, unknown> = {}) =>
                    skipped[why].length > 0 ? toast.error(t(`cases.files.skipped.${why}`, { count: skipped[why].length, ...values }), skipped[why].join(', ')) : undefined;
                say('type');
                say('size', { mb: limits.fileMb });
                say('many', { max: limits.files });
                say('total', { mb: limits.totalMb });
            })
            .finally(() => setWorking((n) => n - 1));
    };
    const taken = (list: FileList) => Array.from(list);
    return {
        files,
        busy: working > 0,
        full: have.length + files.length >= limits.files,
        add,
        remove: (file) => set(now.current.filter((f) => f !== file)),
        clear: () => set([]),
        drop: {
            onPaste: (e) => {
                if (e.clipboardData.files.length === 0) return;
                e.preventDefault();
                add(taken(e.clipboardData.files));
            },
            onDragOver: (e) => (Array.from(e.dataTransfer.types).includes('Files') ? e.preventDefault() : undefined),
            onDrop: (e) => {
                if (e.dataTransfer.files.length === 0) return;
                e.preventDefault();
                add(taken(e.dataTransfer.files));
            },
        },
    };
}

/** El botón de adjuntar. En el celular ofrece la cámara y las fotos. */
export function AttachButton({ picked, label, children, ...props }: { picked: PickedFiles; label?: string } & Omit<ButtonProps, 'onClick'>) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement>(null);
    const name = label ?? t('cases.files.attach');
    return (
        <>
            <Button type="button" variant="ghost" size={children ? 'sm' : 'icon'} loading={picked.busy} aria-label={children ? undefined : name} title={children ? undefined : name} {...props} onClick={() => input.current?.click()}>
                <Paperclip aria-hidden />
                {children}
            </Button>
            <input
                ref={input}
                type="file"
                multiple
                accept={ACCEPT}
                className="igr:hidden"
                tabIndex={-1}
                aria-label={name}
                onChange={(e) => {
                    picked.add(Array.from(e.target.files ?? []));
                    // Elegir otra vez el mismo archivo también cuenta.
                    e.target.value = '';
                }}
            />
        </>
    );
}

/** Los elegidos, con su foto, su peso y cómo quitarlos. */
export function PickedList({ picked, className }: { picked: PickedFiles; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (picked.files.length === 0 && !picked.busy) return null;
    return (
        <ul className={cn('igr:flex igr:flex-wrap igr:gap-2', className)} aria-label={t('cases.files.chosen')}>
            {picked.files.map((file, i) => (
                <li key={`${file.name}-${file.size}-${file.lastModified}-${i}`} className="igr:flex igr:max-w-full igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:bg-card igr:p-1 igr:pr-2 igr:text-caption">
                    <Thumb file={file} />
                    <span className="igr:min-w-0">
                        <span className="igr:block igr:max-w-32 igr:truncate" title={file.name}>
                            {file.name}
                        </span>
                        <span className="igr:text-muted-foreground">{weight(file.size, workspace.locale)}</span>
                    </span>
                    <button
                        type="button"
                        onClick={() => picked.remove(file)}
                        aria-label={t('cases.files.remove', { name: file.name })}
                        className={cn(TOUCH_AROUND, 'igr:rounded igr:p-1 igr:text-muted-foreground igr:outline-none igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}
                    >
                        <X className="igr:size-3.5" aria-hidden />
                    </button>
                </li>
            ))}
            {picked.busy ? (
                <li className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground" role="status">
                    <LoaderCircle className="igr:size-3.5 igr:animate-spin" aria-hidden />
                    {t('cases.files.preparing')}
                </li>
            ) : null}
        </ul>
    );
}

function Thumb({ file }: { file: File }) {
    const img = useRef<HTMLImageElement>(null);
    const photo = file.type.startsWith('image/') && typeof URL.createObjectURL === 'function';
    useEffect(() => {
        const node = img.current;
        if (!photo || node === null) return;
        const url = URL.createObjectURL(file);
        node.src = url;
        return () => URL.revokeObjectURL(url);
    }, [file, photo]);
    if (photo) return <img ref={img} alt="" className="igr:size-9 igr:rounded-md igr:bg-muted igr:object-cover" />;
    return (
        <span className="igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-md igr:bg-muted igr:text-muted-foreground">
            <FileText className="igr:size-4" aria-hidden />
        </span>
    );
}
