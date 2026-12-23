import { Clock, ImageUp, MessageCircle } from 'lucide-react';
import { type ChangeEvent, type ReactNode, type SyntheticEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import type { ChannelAccount } from '../api';
import { fieldError } from '../shared';
import {
    bodyFrom,
    type FieldProblem,
    formFrom,
    formProblems,
    hoursText,
    photoProblem,
    useSaveWaProfile,
    useUploadWaPhoto,
    useWaProfile,
    type WaProfileData,
    type WaProfileForm,
    withHours,
} from '../waProfile';

/* Perfil de WhatsApp Business y preguntas sugeridas de un número oficial (0.32.0, C11). Se monta al abrirse. */

export default function WhatsAppProfileDialog({ account, onClose }: { account: ChannelAccount | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useWaProfile(workspace.id, account?.id ?? null);
    const data = query.data?.data;

    return (
        <Dialog open={account !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('channels.waProfile.title', { name: account?.display_name ?? '' })}</DialogTitle>
                    <DialogDescription>{t('channels.waProfile.description')}</DialogDescription>
                </DialogHeader>
                {query.isPending ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-16" />
                        <Skeleton className="igr:h-24" />
                        <Skeleton className="igr:h-24" />
                    </div>
                ) : blockedByError(query) || !data || !account ? (
                    <Callout tone="danger" title={t('channels.waProfile.loadFailed')}>
                        {isApiError(query.error) ? (query.error.fieldErrors.account ?? query.error.message) : null}
                    </Callout>
                ) : (
                    <ProfileForm key={account.id} account={account} data={data} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function ProfileForm({ account, data, onClose }: { account: ChannelAccount; data: WaProfileData; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveWaProfile(workspace.id, account.id);
    const upload = useUploadWaPhoto(workspace.id, account.id);
    const [form, setForm] = useState<WaProfileForm>(() => formFrom(data));
    const [tried, setTried] = useState(false);
    const [hoursNote, setHoursNote] = useState<string | null>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const limits = data.limits;
    const problems = formProblems(form, limits);
    const hours = hoursText(data.hours, t);
    const set = <K extends keyof WaProfileForm>(key: K, value: WaProfileForm[K]) => setForm((f) => ({ ...f, [key]: value }));
    const setAt = (key: 'websites' | 'prompts', i: number, value: string) => setForm((f) => ({ ...f, [key]: f[key].map((v, j) => (j === i ? value : v)) }));

    useEffect(() => () => (preview ? URL.revokeObjectURL(preview) : undefined), [preview]);

    // Lo que dice el formulario antes de llamar; si no, lo que dijo el hub (que repite los topes y trae lo de Meta).
    const problem = (key: string): string | undefined => {
        const local: FieldProblem | undefined = problems[key];
        if (local && (tried || local === 'tooLong')) return t(`channels.waProfile.problem.${local}`);
        return fieldError(save.error, key);
    };
    const general = fieldError(save.error, 'profile') ?? fieldError(save.error, 'prompts');

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        setTried(true);
        if (Object.keys(problems).length > 0) return;
        save.mutate(bodyFrom(form, limits), {
            onSuccess: () => {
                toast.success(t('channels.waProfile.saved'));
                onClose();
            },
        });
    };

    const pickPhoto = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        const bad = photoProblem(file, limits);
        if (bad) {
            toast.error(t(`channels.waProfile.photo.${bad}`, { mb: Math.round(limits.photo_bytes / 1048576) }));
            return;
        }
        upload.mutate(file, {
            onSuccess: () => {
                setPreview(URL.createObjectURL(file));
                toast.success(t('channels.waProfile.photo.saved'));
            },
            onError: (error) => toast.error(t('channels.waProfile.photo.failed'), isApiError(error) ? (error.fieldErrors.photo ?? error.message) : undefined),
        });
    };

    const addHours = () => {
        if (!hours) return;
        const next = withHours(form.description, hours, limits.description);
        if (next === null) {
            setHoursNote(t('channels.waProfile.hoursNoRoom'));
            return;
        }
        setHoursNote(null);
        set('description', next);
    };

    const photo = preview ?? data.profile.photo_url;
    const prompts = bodyFrom(form, limits).prompts;

    return (
        <form onSubmit={submit} className="igr:space-y-5" noValidate>
            <div className="igr:grid igr:gap-5 igr:md:grid-cols-[1fr_220px]">
                <div className="igr:space-y-4">
                    <div className="igr:flex igr:items-center igr:gap-3">
                        {photo ? (
                            <img src={photo} alt={t('channels.waProfile.photo.current')} className="igr:size-14 igr:rounded-full igr:object-cover" />
                        ) : (
                            <span className="igr:flex igr:size-14 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted" aria-hidden="true">
                                <MessageCircle className="igr:size-5 igr:text-muted-foreground" />
                            </span>
                        )}
                        <div className="igr:space-y-1.5">
                            <Button type="button" size="sm" variant="outline" loading={upload.isPending} onClick={() => fileRef.current?.click()}>
                                <ImageUp aria-hidden />
                                {t('channels.waProfile.photo.change')}
                            </Button>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('channels.waProfile.photo.help', { min: limits.photo_min_side })}</p>
                            <input ref={fileRef} type="file" accept="image/jpeg,image/png" className="igr:hidden" aria-label={t('channels.waProfile.photo.change')} onChange={pickPhoto} />
                        </div>
                    </div>

                    <Field id="wa-about" label={t('channels.waProfile.about')} count={form.about.trim().length} max={limits.about} error={problem('about')}>
                        <Input id="wa-about" value={form.about} onChange={(e) => set('about', e.target.value)} />
                    </Field>

                    <Field id="wa-description" label={t('channels.waProfile.descriptionField')} count={form.description.trim().length} max={limits.description} error={problem('description')}>
                        <Textarea id="wa-description" rows={4} value={form.description} onChange={(e) => set('description', e.target.value)} />
                    </Field>
                    <div className="igr:-mt-2 igr:space-y-1">
                        <Button type="button" size="sm" variant="ghost" disabled={!hours} onClick={addHours}>
                            <Clock aria-hidden />
                            {t('channels.waProfile.addHours')}
                        </Button>
                        <p className="igr:text-caption igr:text-muted-foreground">{hours ? t('channels.waProfile.hoursHelp', { line: hours }) : t('channels.waProfile.noHours')}</p>
                        {hoursNote ? <p className="igr:text-caption igr:text-destructive">{hoursNote}</p> : null}
                    </div>

                    <Field id="wa-address" label={t('channels.waProfile.address')} count={form.address.trim().length} max={limits.address} error={problem('address')}>
                        <Input id="wa-address" value={form.address} onChange={(e) => set('address', e.target.value)} />
                    </Field>
                    <Field id="wa-email" label={t('channels.waProfile.email')} error={problem('email')}>
                        <Input id="wa-email" type="email" value={form.email} onChange={(e) => set('email', e.target.value)} />
                    </Field>
                    {form.websites.map((w, i) => (
                        <Field key={`web-${i}`} id={`wa-web-${i}`} label={t('channels.waProfile.website', { n: i + 1 })} error={problem(`websites.${i}`)}>
                            <Input id={`wa-web-${i}`} type="url" placeholder="https://" value={w} onChange={(e) => setAt('websites', i, e.target.value)} />
                        </Field>
                    ))}
                    <Field id="wa-vertical" label={t('channels.waProfile.vertical')} error={problem('vertical')}>
                        <Select id="wa-vertical" value={form.vertical} onChange={(e) => set('vertical', e.target.value)}>
                            <option value="">{t('channels.waProfile.noVertical')}</option>
                            {data.verticals.map((v) => (
                                <option key={v} value={v}>
                                    {t(`channels.waProfile.verticals.${v}`, { defaultValue: v })}
                                </option>
                            ))}
                        </Select>
                    </Field>
                </div>

                <div className="igr:space-y-3">
                    <div>
                        <h3 className="igr:text-support igr:font-semibold">{t('channels.waProfile.prompts.title')}</h3>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('channels.waProfile.prompts.help', { max: limits.prompts })}</p>
                    </div>
                    {form.prompts.map((p, i) => (
                        <Field key={`prompt-${i}`} id={`wa-prompt-${i}`} label={t('channels.waProfile.prompts.label', { n: i + 1 })} count={p.trim().length} max={limits.prompt} error={problem(`prompts.${i}`)}>
                            <Input id={`wa-prompt-${i}`} value={p} placeholder={t(`channels.waProfile.prompts.example${i + 1}`)} onChange={(e) => setAt('prompts', i, e.target.value)} />
                        </Field>
                    ))}
                    {prompts.length > 0 ? (
                        <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted igr:p-3" aria-label={t('channels.waProfile.prompts.preview')}>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('channels.waProfile.prompts.preview')}</p>
                            <ul className="igr:flex igr:flex-col igr:gap-1.5">
                                {prompts.map((p) => (
                                    <li key={p} className="igr:rounded-full igr:border igr:bg-background igr:px-3 igr:py-1 igr:text-center igr:text-caption igr:text-primary">
                                        {p}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </div>
            </div>

            {general ? <Callout tone="danger">{general}</Callout> : null}

            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending}>
                    {t('channels.waProfile.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

function Field({ id, label, count, max, error, children }: { id: string; label: string; count?: number; max?: number; error?: string | undefined; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-1.5">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <Label htmlFor={id}>{label}</Label>
                {max !== undefined && count !== undefined ? (
                    <span className={count > max ? 'igr:text-caption igr:text-destructive igr:tabular-nums' : 'igr:text-caption igr:text-muted-foreground igr:tabular-nums'}>
                        {t('channels.waProfile.count', { count, max })}
                    </span>
                ) : null}
            </div>
            {children}
            <FieldError message={error} />
        </div>
    );
}
