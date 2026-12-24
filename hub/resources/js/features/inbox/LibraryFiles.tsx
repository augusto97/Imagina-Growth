import { FileText, ImageIcon, Paperclip } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useLibraryFiles, useLibraryFileUse } from './api';
import type { useComposerFiles } from './ComposerFiles';
import { formatBytes } from './lib';
import { libraryQuery, matchLibraryFiles, withLibraryLink, withoutLibraryQuery } from './libraryFiles';
import type { ConversationDetail, LibraryFileUse, SuggestedFile } from './types';

/*
 * Los archivos de la biblioteca en el chat (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): quien atiende los saca escribiendo
 * «@» y quedan adjuntos como cualquier otro; una respuesta de la IA que todavía mira una persona dice cuáles lleva.
 */

/** Con las flechas, el elegido no se sale de la lista. */
function keepInView(el: HTMLElement | null) {
    if (el && 'scrollIntoView' in el) el.scrollIntoView({ block: 'nearest' });
}

/**
 * «@» en el editor. Se maneja como `/`: filtra al escribir, flechas, Enter o Tab, y Escape la cierra hasta el próximo «@». Al
 * elegir, el archivo se ve adjunto al instante; donde el editor no puede adjuntar, quedan su nombre y el enlace en el texto.
 */
export function useLibrary(
    c: ConversationDetail,
    opts: {
        id: string;
        text: string;
        /** ¿Se le puede escribir al cliente ahora? En una nota interna «@» no hace nada. */
        enabled: boolean;
        canAttach: boolean;
        files: ReturnType<typeof useComposerFiles>;
        getText: () => string;
        setText: (value: string) => void;
        focus: () => void;
    },
) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const known = useLibraryFiles(workspace.id, opts.enabled).data?.data ?? [];
    const use = useLibraryFileUse(workspace.id, c.id);
    const found = opts.enabled ? libraryQuery(opts.text) : null;
    const [moved, setMoved] = useState<{ text: string; to: string } | null>(null);
    // Escape vale para este «@»: si lo borran y escriben otro, la lista vuelve a abrirse.
    const [closed, setClosed] = useState(false);
    const at = found?.at ?? null;
    const [last, setLast] = useState(at);
    if (at !== last) {
        setLast(at);
        setClosed(false);
    }
    const entries = found === null || closed ? [] : matchLibraryFiles(known, found.query);
    const chosen = moved?.text === opts.text ? entries.findIndex((f) => f.id === moved.to) : -1;
    const highlight = Math.max(chosen, 0);
    const optionId = (n: number) => `${opts.id}-${n}`;

    /** Lo prepara el hub: el adjunto listo o, donde no salen archivos, el texto con su enlace. */
    const prepare = (id: string): Promise<LibraryFileUse> => use.mutateAsync({ id, link: !opts.canAttach });
    const write = (text: string) => opts.setText(withLibraryLink(opts.getText(), text));
    const add = async (file: SuggestedFile): Promise<void> => {
        const more = known.find((f) => f.id === file.id);
        try {
            if (!opts.canAttach) {
                write((await prepare(file.id)).text);
                return;
            }
            const ready = await opts.files.addLibrary({ id: file.id, name: more?.name ?? file.name, kind: more?.kind ?? 'document', size: more?.size ?? 0 }, () => prepare(file.id));
            if (ready !== null && ready.upload === null) write(ready.text);
        } catch (e) {
            toast.error(errorMessage(e, t));
        }
    };
    const pick = (n: number) => {
        const file = entries[n];
        if (!file) return;
        opts.setText(withoutLibraryQuery(opts.getText()));
        void add(file);
        opts.focus();
    };

    /** true: la tecla ya hizo lo suyo. */
    const onKey = (key: string): boolean => {
        if (entries.length === 0) return false;
        if (key === 'ArrowDown' || key === 'ArrowUp') {
            const next = entries[(highlight + (key === 'ArrowDown' ? 1 : -1) + entries.length) % entries.length];
            if (next) setMoved({ text: opts.text, to: next.id });
        } else if (key === 'Enter' || key === 'Tab') pick(highlight);
        else if (key === 'Escape') setClosed(true);
        else return false;
        return true;
    };

    const list =
        entries.length > 0 ? (
            <div className="igr:absolute igr:bottom-full igr:left-0 igr:z-10 igr:mb-1.5 igr:max-h-[min(22rem,45vh)] igr:w-88 igr:max-w-full igr:overflow-y-auto igr:overscroll-contain igr:rounded-lg igr:border igr:bg-popover igr:shadow-lg">
                <p id={`${opts.id}-title`} className="igr:px-3 igr:pt-2 igr:pb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                    {t('inbox.composer.library.title')}
                </p>
                <ul id={opts.id} role="listbox" aria-labelledby={`${opts.id}-title`}>
                    {entries.map((file, n) => {
                        const Icon = file.kind === 'image' ? ImageIcon : FileText;
                        return (
                            <li key={file.id} id={optionId(n)} ref={n === highlight ? keepInView : undefined} role="option" aria-selected={n === highlight}>
                                <button
                                    type="button"
                                    tabIndex={-1}
                                    className={cn('igr:flex igr:w-full igr:items-start igr:gap-2.5 igr:px-3 igr:py-2 igr:text-left igr:text-caption igr:pointer-coarse:min-h-10', n === highlight && 'igr:bg-accent')}
                                    onMouseDown={(e) => {
                                        e.preventDefault();
                                        pick(n);
                                    }}
                                >
                                    <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                            <span className="igr:min-w-0 igr:font-medium igr:break-words">{file.label}</span>
                                            <span className="igr:shrink-0 igr:text-muted-foreground">
                                                {t(file.kind === 'image' ? 'inbox.attachment.image' : 'inbox.composer.library.pdf')} · {formatBytes(file.size, workspace.locale)}
                                            </span>
                                        </span>
                                        {file.when ? <span className="igr:block igr:truncate igr:text-muted-foreground">{file.when}</span> : null}
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                </ul>
            </div>
        ) : null;

    return {
        list,
        onKey,
        field: entries.length > 0 ? { 'aria-controls': opts.id, 'aria-activedescendant': optionId(highlight) } : {},
        /** ¿Hay archivos para sacar con «@» en este momento? */
        offered: opts.enabled && known.length > 0,
        /** El enlace viene en camino: «Enviar» espera para no dejarlo por fuera. */
        loading: use.isPending,
        add,
        prepare,
    };
}

/** «Lista de precios 2027.pdf»: los archivos que lleva una respuesta de la IA, debajo de su texto. */
export function WithFiles({ files, className }: { files: SuggestedFile[] | undefined; className?: string }) {
    const { t } = useTranslation();
    if (!files || files.length === 0) return null;
    return (
        <ul aria-label={t('inbox.composer.library.goesWith')} className={cn('igr:flex igr:flex-wrap igr:gap-1.5', className)}>
            {files.map((file) => (
                <li key={file.id} className="igr:inline-flex igr:max-w-full igr:items-center igr:gap-1.5 igr:rounded-md igr:border igr:bg-card igr:px-2 igr:py-1 igr:text-caption igr:text-foreground">
                    <Paperclip className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span className="igr:truncate" title={file.name}>
                        {file.name}
                    </span>
                </li>
            ))}
        </ul>
    );
}
