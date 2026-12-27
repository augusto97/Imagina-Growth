import { AlertCircle, FileText, ImageIcon, Loader2, Mic, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { formatBytes, MAX_UPLOAD_BYTES, newClientId, uploadKind } from './lib';
import type { InboxUpload, LibraryFileUse } from './types';

/*
 * Los archivos listos para enviar (0.78.0): varios a la vez (elegidos, pegados o arrastrados), que se suben de a uno y salen
 * uno por mensaje en el orden en que se eligieron. El que falla se queda a la vista, con los que faltan después de él.
 */

/** Archivos que se adjuntan juntos, como mucho. */
export const MAX_FILES = 10;

export interface ComposerFile {
    key: string;
    kind: InboxUpload['kind'];
    name: string;
    size: number;
    /** Nota de voz grabada en el editor. */
    voice: boolean;
    /** Vista previa local de una foto o un audio (se libera al enviar o quitar). */
    preview: string | null;
    /** El archivo elegido, para volver a subirlo si falló. Null: ya estaba en el hub (una respuesta rápida o la biblioteca). */
    file: File | null;
    /** Cuál de la biblioteca es, si salió de ahí con «@» (0.87.0). */
    library?: string;
    upload: InboxUpload | null;
    status: 'waiting' | 'uploading' | 'ready' | 'sending' | 'failed';
}

export function useComposerFiles({
    mediaTypes,
    canAttach,
    mail = false,
    upload,
}: {
    mediaTypes: readonly InboxUpload['kind'][];
    canAttach: boolean;
    /** Un correo (0.96.0) lleva además los archivos de una oficina. */
    mail?: boolean;
    upload: (v: { file: File; voice: boolean }) => Promise<InboxUpload>;
}) {
    const { t } = useTranslation();
    const [files, setFiles] = useState<ComposerFile[]>([]);
    // Lo último, también dentro de un envío que ya empezó (el estado de ese momento se quedó atrás).
    const latest = useRef<ComposerFile[]>([]);
    const running = useRef<Promise<void> | null>(null);
    const mounted = useRef(true);

    const change = useCallback((next: ComposerFile[]) => {
        latest.current = next;
        setFiles(next);
    }, []);
    const patch = useCallback((key: string, over: Partial<ComposerFile>) => change(latest.current.map((f) => (f.key === key ? { ...f, ...over } : f))), [change]);
    const drop = useCallback(
        (keep: (f: ComposerFile) => boolean) => {
            latest.current.filter((f) => !keep(f)).forEach((f) => (f.preview ? URL.revokeObjectURL(f.preview) : undefined));
            change(latest.current.filter(keep));
        },
        [change],
    );
    // Las vistas previas se liberan al salir del chat.
    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
            latest.current.forEach((f) => (f.preview ? URL.revokeObjectURL(f.preview) : undefined));
            // Un envío que todavía espera una subida sigue sin ella (0.88.0): ya no hay qué mostrar.
            latest.current = latest.current.map((f) => ({ ...f, preview: null }));
        };
    }, []);

    /** Sube un archivo (o lo vuelve a intentar). Null si no se pudo: queda a la vista. */
    const store = async (f: ComposerFile): Promise<InboxUpload | null> => {
        if (f.upload || !f.file) return f.upload;
        patch(f.key, { status: 'uploading' });
        try {
            const done = await upload({ file: f.file, voice: f.voice });
            patch(f.key, { status: 'ready', upload: done });
            return done;
        } catch (e) {
            patch(f.key, { status: 'failed' });
            toast.error(errorMessage(e, t), f.voice ? undefined : f.name);
            return null;
        }
    };
    // De a uno, en orden: el servidor no recibe diez subidas a la vez.
    const storeWaiting = async (): Promise<void> => {
        for (;;) {
            const next = latest.current.find((f) => f.status === 'waiting');
            if (!next || !mounted.current) return;
            await store(next);
        }
    };

    /** Agrega lo que se puede enviar y lo sube. Dice si todo quedó listo. */
    const add = async (chosen: File[], voice = false): Promise<boolean> => {
        if (chosen.length === 0) return false;
        if (!canAttach) {
            toast.error(t('inbox.composer.noFiles'));
            return false;
        }
        const next: ComposerFile[] = [];
        const skipped = new Map<'fileType' | 'fileTooBig', string[]>();
        for (const file of chosen) {
            const kind = uploadKind(file.type, mediaTypes, mail ? file.name : null);
            if (kind === null || file.size > MAX_UPLOAD_BYTES) {
                const why = kind === null ? 'fileType' : 'fileTooBig';
                skipped.set(why, [...(skipped.get(why) ?? []), file.name]);
                continue;
            }
            // Una foto se ve y un audio (también la nota de voz) se escucha antes de enviarlo.
            const preview = kind === 'image' || kind === 'audio' ? URL.createObjectURL(file) : null;
            next.push({ key: newClientId(), kind, name: file.name, size: file.size, voice, preview, file, upload: null, status: 'waiting' });
        }
        skipped.forEach((names, why) => toast.error(t(mail && why === 'fileType' ? 'inboxEmail.reply.fileType' : `inbox.composer.${why}`), chosen.length > 1 ? t('inbox.composer.filesSkipped', { names: names.join(', ') }) : undefined));
        const room = MAX_FILES - latest.current.length;
        if (next.length > room) {
            next.splice(Math.max(0, room)).forEach((f) => (f.preview ? URL.revokeObjectURL(f.preview) : undefined));
            toast.info(t('inbox.composer.filesMax', { max: MAX_FILES }));
        }
        if (next.length === 0) return false;
        change([...latest.current, ...next]);
        running.current ??= storeWaiting().finally(() => {
            running.current = null;
        });
        await running.current;
        return next.every((n) => latest.current.some((f) => f.key === n.key && f.upload !== null));
    };

    return {
        files,
        /** Los que hay ahora mismo (para un envío en curso). */
        now: () => latest.current,
        add,
        store,
        patch,
        uploading: files.some((f) => f.status === 'waiting' || f.status === 'uploading'),
        /** El archivo de una respuesta rápida: ocupa el lugar del de otra respuesta elegida antes. */
        addStored: (u: InboxUpload) => {
            drop((f) => f.file !== null || f.library !== undefined);
            change([...latest.current, { key: u.id, kind: u.kind, name: u.name, size: u.size, voice: u.voice === true, preview: null, file: null, upload: u, status: 'ready' }]);
        },
        /**
         * Uno de la biblioteca (0.87.0): se ve de una vez y queda listo cuando el hub lo prepara; los que ya había siguen ahí.
         * Devuelve lo que respondió el hub (sin `upload`, este canal no lo recibe) o null si no hizo falta pedirlo.
         */
        addLibrary: async (u: Pick<ComposerFile, 'kind' | 'name' | 'size'> & { id: string }, prepare: () => Promise<LibraryFileUse>): Promise<LibraryFileUse | null> => {
            if (latest.current.some((f) => f.library === u.id)) return null;
            if (latest.current.length >= MAX_FILES) {
                toast.info(t('inbox.composer.filesMax', { max: MAX_FILES }));
                return null;
            }
            const key = newClientId();
            change([...latest.current, { key, kind: u.kind, name: u.name, size: u.size, voice: false, preview: null, file: null, library: u.id, upload: null, status: 'uploading' }]);
            try {
                const ready = await prepare();
                if (ready.upload) patch(key, { status: 'ready', upload: ready.upload, kind: ready.upload.kind, name: ready.upload.name, size: ready.upload.size });
                else drop((f) => f.key !== key);
                return ready;
            } catch (e) {
                drop((f) => f.key !== key);
                throw e;
            }
        },
        remove: (key: string) => drop((f) => f.key !== key),
        clear: () => drop(() => false),
        /** Salen juntos y se van de la caja con su vista previa, que se sigue viendo en el chat (0.88.0, `held.ts`). */
        take: (keys: readonly string[]) => change(latest.current.filter((f) => !keys.includes(f.key))),
        /** Vuelven al deshacer el envío, antes de los que ya se estén adjuntando. */
        putBack: (back: readonly ComposerFile[]) => {
            const here = latest.current;
            change([...back.filter((f) => !here.some((x) => x.key === f.key || (f.library !== undefined && x.library === f.library))), ...here]);
        },
    };
}

/** Lo que se va a enviar: uno solo, con su nombre y su peso; varios, en una fila que se desliza, cada uno con su estado. */
export function PendingFiles({ files, onRemove, together = false }: { files: ComposerFile[]; onRemove: (key: string) => void; /** Salen todos en el mismo mensaje: un correo. */ together?: boolean }) {
    const { t } = useTranslation();
    const only = files.length === 1 ? files[0] : undefined;
    if (files.length === 0) return null;
    if (only) return <PendingFile file={only} onRemove={() => onRemove(only.key)} />;
    return (
        <div className="igr:border-b igr:px-3 igr:py-2">
            <ul aria-label={t('inbox.composer.filesLabel', { count: files.length })} className="igr:flex igr:gap-2 igr:overflow-x-auto igr:pt-1.5 igr:pr-1.5 igr:scrollbar-none">
                {files.map((f) => (
                    <li key={f.key} className="igr:relative igr:w-20 igr:shrink-0">
                        <Thumb file={f} className={cn('igr:h-16 igr:w-20', f.status === 'failed' && 'igr:ring-2 igr:ring-destructive')} />
                        <p className="igr:mt-0.5 igr:truncate igr:text-caption" title={f.name}>
                            {f.name}
                        </p>
                        <FileStatus file={f} />
                        <button
                            type="button"
                            onClick={() => onRemove(f.key)}
                            disabled={f.status === 'sending'}
                            aria-label={t('inbox.composer.removeFileNamed', { name: f.name })}
                            // Con el dedo crece y se toca 10 px a la redonda: quitar el archivo que no era, sin abrir el de al lado.
                            className={cn(
                                TOUCH_AROUND,
                                'igr:absolute igr:-top-1.5 igr:-right-1.5 igr:flex igr:size-6 igr:items-center igr:justify-center igr:rounded-full igr:border igr:bg-card igr:text-muted-foreground igr:shadow-sm igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-50 igr:pointer-coarse:size-8',
                            )}
                        >
                            <X className="igr:size-3.5" aria-hidden />
                        </button>
                    </li>
                ))}
            </ul>
            {together ? null : <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('inbox.composer.filesOrder')}</p>}
        </div>
    );
}

function Thumb({ file, className }: { file: ComposerFile; className: string }) {
    if (file.preview && file.kind === 'image') return <img src={file.preview} alt="" className={cn('igr:rounded-lg igr:object-cover', className)} />;
    const Icon = file.kind === 'audio' ? Mic : file.kind === 'image' ? ImageIcon : FileText;
    return (
        <span className={cn('igr:flex igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground', className)}>
            <Icon className="igr:size-5" aria-hidden />
        </span>
    );
}

/** «Subiendo…», «Enviando…» o «No salió»; listo no dice nada. */
function FileStatus({ file }: { file: ComposerFile }) {
    const { t } = useTranslation();
    if (file.status === 'ready') return null;
    const failed = file.status === 'failed';
    return (
        <p className={cn('igr:flex igr:items-center igr:gap-1 igr:text-caption', failed ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground')}>
            {failed ? <AlertCircle className="igr:size-3 igr:shrink-0" aria-hidden /> : file.status === 'waiting' ? null : <Loader2 className="igr:size-3 igr:shrink-0 igr:animate-spin" aria-hidden />}
            {t(`inbox.composer.fileStatus.${file.status}`)}
        </p>
    );
}

/** Un archivo solo: miniatura o ícono, nombre, peso y quitar; un audio (o la nota de voz) se escucha. */
function PendingFile({ file, onRemove }: { file: ComposerFile; onRemove: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const label = file.voice ? t('inbox.voice.voiceNote') : t(`inbox.attachment.${file.kind}`);
    return (
        <div className="igr:flex igr:items-center igr:gap-3 igr:border-b igr:px-3 igr:py-2">
            <Thumb file={file} className="igr:size-12" />
            <div className="igr:min-w-0 igr:flex-1">
                {file.kind === 'audio' && file.preview ? (
                    <audio controls preload="metadata" src={file.preview} className="igr:h-9 igr:w-full igr:max-w-80" aria-label={label} />
                ) : (
                    <p className="igr:truncate igr:text-support igr:font-medium">{file.name}</p>
                )}
                <p className="igr:text-caption igr:text-muted-foreground">
                    {label} · {formatBytes(file.size, workspace.locale)}
                </p>
                <FileStatus file={file} />
            </div>
            <Button size="icon" variant="ghost" className="igr:size-7 igr:pointer-coarse:size-10" onClick={onRemove} disabled={file.status === 'sending'} aria-label={t('inbox.composer.removeFile')}>
                <X aria-hidden />
            </Button>
        </div>
    );
}
