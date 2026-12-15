import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { SegmentedControl } from '@/components/ui/segmented';
import { errorMessage } from '@/features/contacts/errors';
import { CountedField } from '@/features/onsite/push/PushFields';
import { NotificationPreviewPanel } from '@/features/onsite/push/PushPreview';
import { NOTIFICATION_LIMITS, pushTextOf, pushTextProblems, type PushText } from '@/features/onsite/push/push';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useSaveWatchSettings, type WatchKind, type WatchSettings } from './api';

const KINDS: WatchKind[] = ['back_in_stock', 'price_drop'];
const LIQUID = { product: '{{ producto.nombre }}', price: '{{ producto.precio }}', store: '{{ tienda.nombre }}' };

type Drafts = Record<WatchKind, PushText>;

function draftsOf(settings: WatchSettings): Drafts {
    return { back_in_stock: pushTextOf(settings.templates.back_in_stock.push), price_drop: pushTextOf(settings.templates.price_drop.push) };
}

const same = (a: PushText, b: PushText) => a.title.trim() === b.title.trim() && a.body.trim() === b.body.trim();

/**
 * El texto del aviso del navegador de «Avísame» por tipo (`templates.{kind}.push`, 0.57.0): título (60) y texto (140)
 * con su vista previa en Android y en la computadora. Se guarda con un botón, como un formulario, porque se escribe.
 */
export function WatchPushTexts({ settings, canManage }: { settings: WatchSettings; canManage: boolean }) {
    // El borrador se vuelve a armar cuando el servidor devuelve otros textos.
    return <PushTextsForm key={JSON.stringify(draftsOf(settings))} settings={settings} canManage={canManage} />;
}

function PushTextsForm({ settings, canManage }: { settings: WatchSettings; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveWatchSettings(workspace.id);
    const saved = draftsOf(settings);
    const [drafts, setDrafts] = useState<Drafts>(saved);
    const [kind, setKind] = useState<WatchKind>('back_in_stock');
    const [serverErrors, setServerErrors] = useState<Record<string, string>>({});
    const changed = KINDS.filter((k) => !same(drafts[k], saved[k]));
    const invalid = changed.some((k) => Object.keys(pushTextProblems(drafts[k])).length > 0);
    const draft = drafts[kind];
    const problems = pushTextProblems(draft);
    const placeholder = {
        title: t(`onsiteCommerce.watches.settings.push.placeholder.${kind}.title`, LIQUID),
        body: t(`onsiteCommerce.watches.settings.push.placeholder.${kind}.body`, LIQUID),
    };

    const problemText = (field: keyof PushText): string | null => {
        const server = serverErrors[`templates.${kind}.push.${field}`];
        if (server) return server;
        const p = problems[field];
        // Un texto vacío solo se marca si se está cambiando: el que no se tocó no estorba.
        if (!p || !changed.includes(kind)) return null;
        return p.problem === 'required' ? t('webPush.prompt.required') : t('webPush.prompt.tooLong', { max: p.max });
    };

    const set = (field: keyof PushText, value: string) => setDrafts({ ...drafts, [kind]: { ...draft, [field]: value } });

    const submit = () => {
        const templates: Partial<Record<WatchKind, { push: PushText }>> = {};
        for (const k of changed) templates[k] = { push: { title: drafts[k].title.trim(), body: drafts[k].body.trim() } };
        setServerErrors({});
        save.mutate(
            { templates },
            {
                onSuccess: () => toast.success(t('onsiteCommerce.watches.settings.push.saved')),
                onError: (e) => {
                    if (isApiError(e, 'validation')) setServerErrors(e.fieldErrors);
                    toast.error(errorMessage(e, t));
                },
            },
        );
    };

    return (
        <section aria-labelledby="watch-push-texts" className="igr:space-y-3 igr:rounded-lg igr:border igr:p-4" data-watch-push>
            <div>
                <h3 id="watch-push-texts" className="igr:text-[13px] igr:font-semibold">
                    {t('onsiteCommerce.watches.settings.push.title')}
                </h3>
                <p className="igr:text-xs igr:text-muted-foreground">{t('onsiteCommerce.watches.settings.push.help')}</p>
            </div>
            <SegmentedControl
                size="sm"
                label={t('onsiteCommerce.watches.settings.push.kind')}
                value={kind}
                onChange={setKind}
                options={KINDS.map((k) => ({ value: k, label: t(`onsiteCommerce.watchKind.${k}`) }))}
            />
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="igr:space-y-3">
                    <CountedField
                        id={`watch-push-${kind}-title`}
                        label={t('onsiteCommerce.watches.settings.push.fieldTitle')}
                        value={draft.title}
                        max={NOTIFICATION_LIMITS.title}
                        disabled={!canManage || save.isPending}
                        placeholder={placeholder.title}
                        error={problemText('title')}
                        onChange={(v) => set('title', v)}
                    />
                    <CountedField
                        id={`watch-push-${kind}-body`}
                        label={t('onsiteCommerce.watches.settings.push.fieldBody')}
                        value={draft.body}
                        max={NOTIFICATION_LIMITS.body}
                        multiline
                        disabled={!canManage || save.isPending}
                        placeholder={placeholder.body}
                        error={problemText('body')}
                        help={t('onsiteCommerce.watches.settings.push.variables', LIQUID)}
                        onChange={(v) => set('body', v)}
                    />
                    {canManage ? (
                        <Button size="sm" onClick={submit} disabled={changed.length === 0 || invalid} loading={save.isPending}>
                            {t('common.save')}
                        </Button>
                    ) : null}
                </div>
                <NotificationPreviewPanel title={draft.title || placeholder.title} body={draft.body || placeholder.body} image />
            </div>
        </section>
    );
}
