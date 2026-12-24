import { Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input } from '@/components/ui/input';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useChooseHelp } from './api';
import { FindingsList } from './HelpFields';
import { findItems, PAGE, readFirst, readyToShow } from './logic';
import { ReadAnswer } from './ReadAnswer';
import type { HelpItem, HelpTopic } from './types';

/** Desde cuántas respuestas hace falta un buscador. */
const MANY = 8;

/** Cómo se abre: en qué lista, o leyendo una. */
export interface Choosing {
    review?: boolean;
    reading?: string;
}

/**
 * «Elegir qué mostrar» (0.91.0): lo que está listo se elige de a una o todas de una vez; lo que parece del equipo, o salió de un chat, va
 * aparte con su motivo y se lee antes. Nada queda elegido de fábrica.
 */
export function ChooseDialog({ items, topics, published, start, onEdit, onClose }: { items: HelpItem[]; topics: HelpTopic[]; published: boolean; start: Choosing; onEdit: (item: HelpItem) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const choose = useChooseHelp(workspace.id);
    const [review, setReview] = useState(start.review === true || start.reading !== undefined);
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState<ReadonlySet<string>>(new Set());
    const [limit, setLimit] = useState(PAGE);
    const [readingId, setReadingId] = useState(start.reading ?? null);
    const ready = readyToShow(items);
    const toRead = readFirst(items);
    const list = review ? toRead : ready;
    const found = findItems(list, query);
    const chosen = ready.filter((item) => selected.has(item.id));
    // La que se lee sigue a la vista aunque ya no traiga nada: alguien la corrigió desde aquí.
    const reading = items.find((item) => item.id === readingId && item.state !== 'on');
    const topicName = new Map(topics.map((topic) => [topic.key, topic.name]));
    // «Corregir» una política va a la ficha: lo elegido y sin guardar se pregunta antes de irse.
    useUnsaved(chosen.length > 0, undefined, { within: ['seccion', 'parte'] });

    const see = (next: boolean) => {
        setReview(next);
        setQuery('');
        setLimit(PAGE);
    };
    const said = (count: number) => toast.success(t(published ? 'helpPage.choose.shown' : 'helpPage.choose.ready', { count }));
    const toggle = (id: string) => {
        const next = new Set(selected);
        if (!next.delete(id)) next.add(id);
        setSelected(next);
    };
    const submit = () =>
        choose.mutate(
            chosen.map((item) => ({ id: item.id, show: true })),
            {
                onSuccess: ({ pending }) => {
                    const done = chosen.length - pending.length;
                    if (done > 0) said(done);
                    if (pending.length === 0) return onClose();
                    // Alguien las cambió mientras se elegían: quedan en la otra lista.
                    toast.info(t('helpPage.choose.left', { count: pending.length }));
                    setSelected(new Set());
                    see(true);
                },
            },
        );

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-2xl" dirty={chosen.length > 0}>
                {reading ? (
                    <ReadAnswer
                        key={reading.id}
                        item={reading}
                        onBack={start.reading === undefined ? () => setReadingId(null) : undefined}
                        onEdit={onEdit}
                        onDone={(shown) => {
                            if (shown) said(1);
                            if (start.reading !== undefined) return onClose();
                            setReadingId(null);
                        }}
                    />
                ) : (
                    <div className="igr:space-y-4">
                        <DialogHeader>
                            <DialogTitle>{t('helpPage.choose.title')}</DialogTitle>
                            <DialogDescription>{t('helpPage.choose.help')}</DialogDescription>
                        </DialogHeader>
                        <div className="igr:space-y-3">
                            {review || toRead.length > 0 ? (
                                <ChipGroup label={t('helpPage.choose.filter')}>
                                    <Chip pressed={!review} count={formatNumber(ready.length)} onClick={() => see(false)}>
                                        {t('helpPage.choose.readyName')}
                                    </Chip>
                                    <Chip pressed={review} count={formatNumber(toRead.length)} onClick={() => see(true)}>
                                        {t('helpPage.choose.review')}
                                    </Chip>
                                </ChipGroup>
                            ) : null}
                            {list.length > MANY ? (
                                <div className="igr:relative">
                                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                                    <Input
                                        type="search"
                                        className="igr:pl-9"
                                        aria-label={t('helpPage.choose.search')}
                                        placeholder={t('helpPage.choose.search')}
                                        maxLength={120}
                                        value={query}
                                        onChange={(e) => {
                                            setQuery(e.target.value);
                                            setLimit(PAGE);
                                        }}
                                    />
                                </div>
                            ) : null}
                            {review && toRead.length > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('helpPage.choose.reviewHelp')}</p> : null}
                            {!review && ready.length > 0 ? (
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:text-support igr:text-muted-foreground">
                                    <span aria-live="polite">{chosen.length === 0 ? t('helpPage.choose.selectedNone') : t('helpPage.choose.selected', { count: chosen.length })}</span>
                                    <span className="igr:flex igr:gap-1">
                                        {chosen.length > 0 ? (
                                            <Button type="button" size="sm" variant="ghost" onClick={() => setSelected(new Set())}>
                                                {t('helpPage.choose.clear')}
                                            </Button>
                                        ) : null}
                                        {found.some((item) => !selected.has(item.id)) ? (
                                            <Button type="button" size="sm" variant="ghost" onClick={() => setSelected(new Set([...selected, ...found.map((item) => item.id)]))}>
                                                {t('helpPage.choose.all', { count: found.length })}
                                            </Button>
                                        ) : null}
                                    </span>
                                </div>
                            ) : null}
                            {list.length === 0 ? (
                                <p className="igr:rounded-lg igr:bg-muted/60 igr:px-4 igr:py-8 igr:text-center igr:text-support igr:text-pretty igr:text-muted-foreground">
                                    {t(review ? 'helpPage.choose.reviewEmpty' : toRead.length > 0 ? 'helpPage.choose.readyEmptyReview' : 'helpPage.choose.readyEmpty')}
                                </p>
                            ) : found.length === 0 ? (
                                <p className="igr:rounded-lg igr:bg-muted/60 igr:px-4 igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground">{t('helpPage.choose.noMatch', { query: query.trim() })}</p>
                            ) : (
                                <ul className="igr:divide-y igr:rounded-lg igr:border">
                                    {found.slice(0, limit).map((item) =>
                                        review ? (
                                            <li key={item.id} className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:p-3">
                                                <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                                                    <p className="igr:text-support igr:font-medium igr:break-words">
                                                        {item.title}
                                                        {item.state === 'held' ? (
                                                            <Badge variant="warning" className="igr:ml-2 igr:align-middle">
                                                                {t('helpPage.choose.held')}
                                                            </Badge>
                                                        ) : null}
                                                    </p>
                                                    <div className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                                                        <FindingsList findings={item.findings} />
                                                    </div>
                                                </div>
                                                <Button type="button" size="sm" variant="outline" aria-label={t('helpPage.choose.readLabel', { title: item.title })} onClick={() => setReadingId(item.id)}>
                                                    {t('helpPage.choose.read')}
                                                </Button>
                                            </li>
                                        ) : (
                                            <li key={item.id}>
                                                <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-3 igr:p-3 igr:hover:bg-accent/60">
                                                    <Checkbox className="igr:mt-0.5" checked={selected.has(item.id)} onChange={() => toggle(item.id)} />
                                                    <span className="igr:min-w-0 igr:flex-1">
                                                        <span className="igr:block igr:text-support igr:font-medium igr:break-words">{item.title}</span>
                                                        <span className="igr:line-clamp-2 igr:text-caption igr:break-words igr:text-muted-foreground">{item.lead}</span>
                                                    </span>
                                                    <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:max-sm:hidden">{topicName.get(item.topic ?? '') ?? t('helpPage.shown.other')}</span>
                                                </label>
                                            </li>
                                        ),
                                    )}
                                </ul>
                            )}
                            {found.length > limit ? (
                                <Button type="button" size="sm" variant="outline" onClick={() => setLimit(limit + PAGE)}>
                                    {t('helpPage.shown.more')}
                                </Button>
                            ) : null}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={onClose}>
                                {t(chosen.length > 0 || !review ? 'common.cancel' : 'common.close')}
                            </Button>
                            {chosen.length > 0 || !review ? (
                                <Button type="button" disabled={chosen.length === 0} loading={choose.isPending} onClick={submit}>
                                    {chosen.length === 0 ? t('helpPage.choose.show') : t('helpPage.choose.showCount', { count: chosen.length })}
                                </Button>
                            ) : null}
                        </DialogFooter>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
