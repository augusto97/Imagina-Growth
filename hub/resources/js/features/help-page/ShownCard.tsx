import { ArrowDown, ArrowUp, ChevronRight, ExternalLink, EyeOff, Folders, Pencil, Plus, ScanSearch, ThumbsDown, Trash2 } from 'lucide-react';
import { type SyntheticEvent, useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { MoreMenu } from '@/components/ui/more-menu';
import { TOUCH_TALL } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useChooseHelp, useSaveHelp } from './api';
import { groupByTopic, MAX_TOPICS, movedTopic, OTHER, PAGE, policyPlace, TOPIC_NAME_MAX, type TopicGroup, votesSummary } from './logic';
import type { HelpItem, HelpPage, HelpTopic } from './types';

/** Con pocas respuestas se ven todas; con muchas, los temas cerrados. */
const FEW = 8;

/**
 * Lo que se muestra (0.91.0): los temas en su orden y, dentro de cada uno, sus respuestas con lo que dijo la gente. Cada cosa se guarda al
 * tocarla. Lo que alguien eligió y dejó de verse porque cambió se dice arriba.
 */
export function ShownCard({ page, items, onChoose, onRead, onEdit }: { page: HelpPage; items: HelpItem[]; onChoose: () => void; onRead: (id?: string) => void; onEdit: (item: HelpItem) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveHelp(workspace.id);
    const { topics } = page.settings;
    const canManage = page.can_manage;
    const groups = groupByTopic(topics, items);
    const shown = items.filter((item) => item.state !== 'off');
    const held = shown.filter((item) => item.state === 'held');
    const [openAll] = useState(shown.length <= FEW);
    const [naming, setNaming] = useState<HelpTopic | 'new' | null>(null);
    const [removing, setRemoving] = useState<TopicGroup | null>(null);
    const [moving, setMoving] = useState<HelpItem | null>(null);
    const [said, setSaid] = useState('');
    // Al cambiar de lugar, el botón que se tocó sigue con el foco: se puede subir varias veces seguidas.
    const pressed = useRef<{ key: string; by: -1 | 1 } | null>(null);
    useEffect(() => {
        if (pressed.current === null) return;
        const { key, by } = pressed.current;
        pressed.current = null;
        const button = (direction: number) => document.getElementById(`help-topic-${key}-${direction < 0 ? 'up' : 'down'}`) as HTMLButtonElement | null;
        const same = button(by);
        (same?.disabled ? button(-by) : same)?.focus();
    }, [topics]);

    const move = (topic: HelpTopic, by: -1 | 1) => {
        const next = movedTopic(topics, topic.key, by);
        pressed.current = { key: topic.key, by };
        setSaid(t('helpPage.topic.moved', { name: topic.name, position: next.findIndex((x) => x.key === topic.key) + 1, total: next.length }));
        save.mutate({ topics: next });
    };

    return (
        <Card className="igr:min-w-0 igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('helpPage.shown.title')}
                description={t('helpPage.shown.description')}
                action={
                    canManage ? (
                        <Button type="button" size="sm" variant={shown.length === 0 ? 'default' : 'outline'} onClick={onChoose}>
                            {t('helpPage.shown.choose')}
                        </Button>
                    ) : undefined
                }
            />
            {held.length > 0 ? (
                <div className="igr:px-4 igr:pb-4 igr:sm:px-5">
                    <Callout
                        tone="warning"
                        title={t('helpPage.shown.heldTitle', { count: held.length })}
                        action={
                            canManage ? (
                                <Button type="button" size="sm" variant="outline" onClick={() => onRead(held.length === 1 ? held[0]?.id : undefined)}>
                                    {t('helpPage.shown.read')}
                                </Button>
                            ) : undefined
                        }
                    >
                        {t('helpPage.shown.heldBody')}
                    </Callout>
                </div>
            ) : null}
            {shown.length === 0 ? <p className="igr:border-t igr:px-4 igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('helpPage.shown.empty')}</p> : null}
            <ul className={CARD_ROWS} aria-label={t('helpPage.shown.title')}>
                {groups.map((group, i) => (
                    <TopicRow
                        key={group.key}
                        group={group}
                        defaultOpen={openAll}
                        canManage={canManage}
                        first={i === 0}
                        last={i === topics.length - 1}
                        onMove={(by) => move({ key: group.key, name: group.name ?? '' }, by)}
                        onRename={() => setNaming({ key: group.key, name: group.name ?? '' })}
                        onRemove={() => setRemoving(group)}
                        onRead={onRead}
                        onEdit={onEdit}
                        onChangeTopic={setMoving}
                    />
                ))}
            </ul>
            {canManage ? (
                <div className="igr:border-t igr:px-2 igr:py-2 igr:sm:px-3">
                    <Button type="button" size="sm" variant="ghost" onClick={() => (topics.length >= MAX_TOPICS ? toast.info(t('helpPage.topic.full', { max: MAX_TOPICS })) : setNaming('new'))}>
                        <Plus aria-hidden />
                        {t('helpPage.topic.add')}
                    </Button>
                </div>
            ) : null}
            <p className="igr:sr-only" aria-live="polite">
                {said}
            </p>
            {naming ? <TopicDialog topic={naming === 'new' ? null : naming} topics={topics} onClose={() => setNaming(null)} /> : null}
            {moving ? <MoveDialog item={moving} topics={topics} onClose={() => setMoving(null)} /> : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => (open ? null : setRemoving(null))}
                title={t('helpPage.topic.removeTitle', { name: removing?.name ?? '' })}
                description={removing?.items.length ? t('helpPage.topic.removeBody', { count: removing.items.length }) : t('helpPage.topic.removeNone')}
                confirmLabel={t('helpPage.topic.remove')}
                loading={save.isPending}
                onConfirm={() =>
                    removing &&
                    save.mutate(
                        { topics: topics.filter((topic) => topic.key !== removing.key) },
                        {
                            onSuccess: () => {
                                setRemoving(null);
                                toast.success(t('helpPage.topic.removed'));
                            },
                        },
                    )
                }
            />
        </Card>
    );
}

function TopicRow({
    group,
    defaultOpen,
    canManage,
    first,
    last,
    onMove,
    onRename,
    onRemove,
    onRead,
    onEdit,
    onChangeTopic,
}: {
    group: TopicGroup;
    defaultOpen: boolean;
    canManage: boolean;
    first: boolean;
    last: boolean;
    onMove: (by: -1 | 1) => void;
    onRename: () => void;
    onRemove: () => void;
    onRead: (id: string) => void;
    onEdit: (item: HelpItem) => void;
    onChangeTopic: (item: HelpItem) => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    const [open, setOpen] = useState(defaultOpen);
    const [limit, setLimit] = useState(PAGE);
    const name = group.name ?? t('helpPage.shown.other');
    const held = group.items.filter((item) => item.state === 'held').length;
    const poor = group.items.filter((item) => item.state === 'on' && votesSummary(item.votes)?.poor).length;
    const empty = group.items.length === 0;
    return (
        <li>
            <div className="igr:flex igr:items-center igr:gap-1 igr:py-1 igr:pr-3 igr:pl-4 igr:sm:pr-4 igr:sm:pl-5">
                {empty ? (
                    <p className="igr:min-w-0 igr:flex-1 igr:py-1.5 igr:pl-6 igr:text-support">
                        <span className="igr:font-medium igr:break-words">{name}</span>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('helpPage.shown.none')}</span>
                    </p>
                ) : (
                    <button
                        type="button"
                        aria-expanded={open}
                        aria-controls={id}
                        onClick={() => setOpen(!open)}
                        className={cn('igr:-ml-1 igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-2 igr:rounded-md igr:py-2 igr:pl-1 igr:text-left igr:text-support igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none', TOUCH_TALL)}
                    >
                        <ChevronRight className={cn('igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform', open && 'igr:rotate-90')} aria-hidden />
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:mr-1 igr:font-medium igr:break-words">{name}</span>{' '}
                            <span className="igr:text-caption igr:text-muted-foreground igr:max-sm:block">
                                {t('helpPage.shown.count', { count: group.items.length })}
                                {/* Lo que hay que mirar se ve sin abrir el tema. */}
                                {held > 0 ? <span className="igr:text-warning"> · {t('helpPage.shown.heldCount', { count: held })}</span> : null}
                                {poor > 0 ? <span className="igr:text-warning"> · {t('helpPage.shown.poorCount', { count: poor })}</span> : null}
                            </span>
                        </span>
                    </button>
                )}
                {canManage && group.key !== OTHER ? (
                    <>
                        <Button id={`help-topic-${group.key}-up`} type="button" size="icon" variant="ghost" className="igr:size-8" disabled={first} aria-label={t('helpPage.topic.up', { name })} onClick={() => onMove(-1)}>
                            <ArrowUp aria-hidden />
                        </Button>
                        <Button id={`help-topic-${group.key}-down`} type="button" size="icon" variant="ghost" className="igr:size-8" disabled={last} aria-label={t('helpPage.topic.down', { name })} onClick={() => onMove(1)}>
                            <ArrowDown aria-hidden />
                        </Button>
                        <MoreMenu size="sm" label={t('helpPage.topic.options', { name })}>
                            <DropdownMenuItem onSelect={onRename}>
                                <Pencil aria-hidden />
                                {t('helpPage.topic.rename')}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={onRemove}>
                                <Trash2 aria-hidden />
                                {t('helpPage.topic.remove')}
                            </DropdownMenuItem>
                        </MoreMenu>
                    </>
                ) : null}
            </div>
            {open && !empty ? (
                <ul id={id} className="igr:pb-2" aria-label={name}>
                    {group.items.slice(0, limit).map((item) => (
                        <AnswerRow key={item.id} item={item} canManage={canManage} onRead={() => onRead(item.id)} onEdit={() => onEdit(item)} onChangeTopic={() => onChangeTopic(item)} />
                    ))}
                    {group.items.length > limit ? (
                        <li className="igr:py-1.5 igr:pl-10 igr:sm:pl-11">
                            <Button type="button" size="sm" variant="outline" onClick={() => setLimit(limit + PAGE)}>
                                {t('helpPage.shown.more')}
                            </Button>
                        </li>
                    ) : null}
                </ul>
            ) : null}
        </li>
    );
}

function AnswerRow({ item, canManage, onRead, onEdit, onChangeTopic }: { item: HelpItem; canManage: boolean; onRead: () => void; onEdit: () => void; onChangeTopic: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const choose = useChooseHelp(workspace.id);
    const votes = votesSummary(item.votes);
    const place = policyPlace(workspace.id, item.id);
    const held = item.state === 'held';
    const hide = () =>
        choose.mutate([{ id: item.id, show: false }], {
            onSuccess: () => toast.undo(t('helpPage.answer.hidden'), t('common.undo'), () => choose.mutate([{ id: item.id, show: true }])),
        });
    return (
        <li className="igr:flex igr:items-start igr:gap-3 igr:py-2 igr:pr-3 igr:pl-10 igr:sm:pr-4 igr:sm:pl-11">
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:break-words">
                    {item.title}
                    {held ? (
                        <Badge variant="warning" className="igr:ml-2 igr:align-middle">
                            {t('helpPage.shown.heldBadge')}
                        </Badge>
                    ) : null}
                </p>
                <p className="igr:line-clamp-2 igr:text-caption igr:break-words igr:text-muted-foreground">{item.lead}</p>
                {votes ? (
                    <p className={cn('igr:mt-0.5 igr:flex igr:items-center igr:gap-1 igr:text-caption', votes.poor ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                        {votes.poor ? <ThumbsDown className="igr:size-3 igr:shrink-0" aria-hidden /> : null}
                        {t('helpPage.answer.helped', { yes: votes.yes, count: votes.total })}
                    </p>
                ) : null}
                {item.votes.wanted.length > 0 ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{t('helpPage.answer.wanted', { list: item.votes.wanted.join(' · ') })}</p> : null}
            </div>
            {canManage || item.url !== null ? (
                <MoreMenu size="sm" label={t('helpPage.answer.options', { title: item.title })}>
                    {item.url !== null ? (
                        <DropdownMenuItem asChild>
                            <a href={item.url} target="_blank" rel="noopener noreferrer">
                                <ExternalLink aria-hidden />
                                {t('helpPage.answer.see')}
                            </a>
                        </DropdownMenuItem>
                    ) : null}
                    {canManage ? (
                        <>
                            {held ? (
                                <DropdownMenuItem onSelect={onRead}>
                                    <ScanSearch aria-hidden />
                                    {t('helpPage.shown.read')}
                                </DropdownMenuItem>
                            ) : null}
                            {place !== null ? (
                                <DropdownMenuItem asChild>
                                    <Link to={place}>
                                        <Pencil aria-hidden />
                                        {t('helpPage.answer.edit')}
                                    </Link>
                                </DropdownMenuItem>
                            ) : (
                                <DropdownMenuItem onSelect={onEdit}>
                                    <Pencil aria-hidden />
                                    {t('helpPage.answer.edit')}
                                </DropdownMenuItem>
                            )}
                            <DropdownMenuItem onSelect={onChangeTopic}>
                                <Folders aria-hidden />
                                {t('helpPage.answer.move')}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={hide}>
                                <EyeOff aria-hidden />
                                {t('helpPage.answer.hide')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                </MoreMenu>
            ) : null}
        </li>
    );
}

/** El nombre de un tema, nuevo o de antes. La dirección de uno que ya existe no cambia con su nombre. */
function TopicDialog({ topic, topics, onClose }: { topic: HelpTopic | null; topics: HelpTopic[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveHelp(workspace.id);
    const [name, setName] = useState(topic?.name ?? '');
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const clean = name.trim();
        if (clean === '') return;
        save.mutate(
            { topics: topic === null ? [...topics, { key: null, name: clean }] : topics.map((x) => (x.key === topic.key ? { key: x.key, name: clean } : x)) },
            {
                onSuccess: () => {
                    if (topic === null) toast.success(t('helpPage.topic.added'));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-md">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t(topic === null ? 'helpPage.topic.addTitle' : 'helpPage.topic.renameTitle')}</DialogTitle>
                        <DialogDescription>{t(topic === null ? 'helpPage.topic.addHelp' : 'helpPage.topic.renameHelp')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('helpPage.topic.name')}>
                        {(field) => <Input {...field} required maxLength={TOPIC_NAME_MAX} placeholder={t('helpPage.topic.placeholder')} value={name} onChange={(e) => setName(e.target.value)} />}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending} disabled={name.trim() === ''}>
                            {t(topic === null ? 'helpPage.topic.saveNew' : 'common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function MoveDialog({ item, topics, onClose }: { item: HelpItem; topics: HelpTopic[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const choose = useChooseHelp(workspace.id);
    const [topic, setTopic] = useState(item.topic ?? OTHER);
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        choose.mutate([{ id: item.id, topic }], {
            onSuccess: () => {
                toast.success(t('helpPage.answer.moved', { topic: topics.find((x) => x.key === topic)?.name ?? t('helpPage.shown.other') }));
                onClose();
            },
        });
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-md">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('helpPage.answer.moveTitle')}</DialogTitle>
                        <DialogDescription>{item.title}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('helpPage.answer.topic')}>
                        {(field) => (
                            <Select {...field} value={topic} onChange={(e) => setTopic(e.target.value)}>
                                {topics.map((x) => (
                                    <option key={x.key} value={x.key}>
                                        {x.name}
                                    </option>
                                ))}
                                <option value={OTHER}>{t('helpPage.shown.other')}</option>
                            </Select>
                        )}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={choose.isPending}>
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
