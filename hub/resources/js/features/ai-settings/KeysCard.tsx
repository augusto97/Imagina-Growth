import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Fold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { MoreMenu } from '@/components/ui/more-menu';
import { errorMessage } from '@/features/contacts/errors';
import { GuideLinks, GuideProblems } from '@/features/guides/GuideParts';
import { type GuideLinkKey, problemList } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { AiProviderMark } from './AiProviderMark';
import { useCheckAiKey, useConnectAiKey, useDisconnectAiKey } from './api';
import { AI_PROVIDERS, type AiProviderState, type AiSettingsData, keyLooksWrong, keyProblem, providerProblems } from './logic';

/*
 * La clave propia del negocio (0.70.0): primero los proveedores, uno por fila; un toque abre su formulario con la ayuda y los enlaces de
 * ese proveedor y de ninguno más (0.84.0). «Lo que suele fallar» solo sale cuando la clave falló.
 */

/** Dónde se crea la clave de cada proveedor y dónde se recarga el saldo (0.81.0). */
const KEY_LINKS: Record<AiProviderState['key'], { keys: GuideLinkKey; billing: GuideLinkKey | null }> = {
    anthropic: { keys: 'anthropicKeys', billing: 'anthropicBilling' },
    openai: { keys: 'openaiKeys', billing: 'openaiBilling' },
    gemini: { keys: 'geminiKeys', billing: null },
    openrouter: { keys: 'openrouterKeys', billing: 'openrouterCredits' },
};

const linksOf = (key: AiProviderState['key']): GuideLinkKey[] => Object.values(KEY_LINKS[key]).filter((l): l is GuideLinkKey => l !== null);
/** Los de todos: en «Lo que suele fallar» no van, los del proveedor ya están arriba y los demás no son suyos. */
const SHOWN: readonly string[] = AI_PROVIDERS.flatMap(linksOf);

/** `told`: el aviso de arriba ya dice que la plataforma no incluye IA; aquí no se repite. */
export function KeysCard({ data, told }: { data: AiSettingsData; told: boolean }) {
    const { t } = useTranslation();
    const [connecting, setConnecting] = useState<AiProviderState | null>(null);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('aiSettings.keys.title')} description={t(data.access.platform_pays ? 'aiSettings.keys.descriptionMixed' : told ? 'aiSettings.keys.descriptionTold' : 'aiSettings.keys.descriptionOwn')} />
            <ul className={CARD_ROWS}>
                {data.providers.map((p) => (
                    <ProviderRow key={p.key} provider={p} canManage={data.can_manage} onConnect={() => setConnecting(p)} />
                ))}
            </ul>
            {connecting ? <ConnectKeyDialog provider={connecting} onClose={() => setConnecting(null)} /> : null}
        </Card>
    );
}

function ProviderRow({ provider, canManage, onConnect }: { provider: AiProviderState; canManage: boolean; onConnect: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const check = useCheckAiKey(workspace.id);
    const disconnect = useDisconnectAiKey(workspace.id);
    const [confirm, setConfirm] = useState(false);
    const failing = provider.connected && provider.status === 'error';

    return (
        <li>
            <div className="igr:flex igr:gap-3 igr:px-4 igr:py-3 igr:sm:px-5">
                <AiProviderMark provider={provider.key} />
                <div className="igr:min-w-0 igr:flex-1 igr:space-y-2 igr:text-support">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                        <div className="igr:min-w-0 igr:flex-1 igr:basis-40">
                            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1 igr:font-medium">
                                {provider.label}
                                {failing ? (
                                    <Badge variant="destructive">{t('aiSettings.keys.statusError')}</Badge>
                                ) : provider.connected ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-2 igr:font-normal igr:text-muted-foreground">
                                        <StatusDot tone="success" />
                                        {t('aiSettings.keys.statusOk', { hint: provider.hint ?? '' })}
                                    </span>
                                ) : null}
                            </p>
                            <p className="igr:text-muted-foreground">
                                {provider.connected
                                    ? t('aiSettings.keys.models', { count: provider.models.length }) +
                                      (provider.checked_at ? ` · ${t('aiSettings.keys.checked', { at: formatDateTime(provider.checked_at, workspace.locale) })}` : '')
                                    : t(`aiSettings.providers.${provider.key}.help`)}
                            </p>
                        </div>
                        {canManage ? (
                            <div className="igr:flex igr:flex-wrap igr:gap-2">
                                {provider.connected ? (
                                    <>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            loading={check.isPending}
                                            aria-label={t('aiSettings.keys.checkOf', { provider: provider.label })}
                                            onClick={() =>
                                                check.mutate(provider.key, {
                                                    onSuccess: (r) => (r.ok ? toast.success(t('aiSettings.keys.checkOk')) : toast.error(t('aiSettings.keys.checkFailed'), r.message)),
                                                    onError: (e) => toast.error(t('aiSettings.keys.checkFailed'), errorMessage(e, t)),
                                                })
                                            }
                                        >
                                            {t('aiSettings.keys.check')}
                                        </Button>
                                        {failing ? (
                                            <Button size="sm" variant="outline" onClick={onConnect}>
                                                {t('aiSettings.keys.change')}
                                            </Button>
                                        ) : null}
                                        <MoreMenu size="sm" label={t('aiSettings.keys.more', { provider: provider.label })}>
                                            {failing ? null : <DropdownMenuItem onSelect={onConnect}>{t('aiSettings.keys.change')}</DropdownMenuItem>}
                                            <DropdownMenuItem className="igr:text-destructive igr:[&_svg]:text-destructive" onSelect={() => setConfirm(true)}>
                                                <Trash2 aria-hidden />
                                                {t('aiSettings.keys.removeConfirm')}
                                            </DropdownMenuItem>
                                        </MoreMenu>
                                    </>
                                ) : (
                                    <Button size="sm" variant="outline" aria-label={t('aiSettings.keys.connectOf', { provider: provider.label })} onClick={onConnect}>
                                        {t('aiSettings.keys.connect')}
                                    </Button>
                                )}
                            </div>
                        ) : null}
                    </div>
                    {provider.error ? (
                        <>
                            <p className="igr:text-destructive">{provider.error.message}</p>
                            <GuideLinks links={linksOf(provider.key)} />
                            {provider.error.detail ? <p className="igr:font-mono igr:text-caption igr:break-words igr:text-muted-foreground">{provider.error.detail}</p> : null}
                        </>
                    ) : null}
                </div>
            </div>
            {provider.error ? <OftenFails provider={provider.key} code={provider.error.code} className="igr:border-t" /> : null}
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                tone="danger"
                title={t('aiSettings.keys.removeTitle', { provider: provider.label })}
                description={t('aiSettings.keys.removeBody')}
                confirmLabel={t('aiSettings.keys.removeConfirm')}
                loading={disconnect.isPending}
                onConfirm={() =>
                    disconnect.mutate(provider.key, {
                        onSuccess: () => {
                            setConfirm(false);
                            toast.success(t('aiSettings.keys.removed', { provider: provider.label }));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </li>
    );
}

/** Lo que suele fallar con la clave de ese proveedor, cerrado; los enlaces para crearla y recargar ya están arriba. */
function OftenFails({ provider, code, className }: { provider: AiProviderState['key']; code?: string; className?: string }) {
    const { t } = useTranslation();
    const problems = providerProblems(problemList(t('guides.connections.aiKey.problems', { returnObjects: true })), provider).map((p) => ({ ...p, links: (p.links ?? []).filter((l) => !SHOWN.includes(l)) }));
    if (problems.length === 0) return null;
    return (
        <Fold label={t('guides.ui.connection.problems')} {...(className ? { className } : {})}>
            <div className="igr:px-4 igr:pt-1 igr:pb-4 igr:sm:px-5">
                <GuideProblems problems={problems} focus={code ?? null} />
            </div>
        </Fold>
    );
}

function ConnectKeyDialog({ provider, onClose }: { provider: AiProviderState; onClose: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectAiKey(workspace.id);
    const [key, setKey] = useState('');
    const [error, setError] = useState<string | null>(null);
    // La probamos y no sirvió: es cuando ayuda saber qué suele fallar.
    const [refused, setRefused] = useState(false);
    const looksWrong = keyProblem(key) === null && keyLooksWrong(provider.key, key);
    const need = `aiSettings.providers.${provider.key}.need`;

    const submit = () => {
        const problem = keyProblem(key);
        if (problem !== null) {
            setError(t(`aiSettings.connect.problem.${problem}`));
            return;
        }
        setError(null);
        connect.mutate(
            { provider: provider.key, key: key.trim() },
            {
                onSuccess: () => {
                    toast.success(t('aiSettings.connect.done', { provider: provider.label }));
                    onClose();
                },
                onError: (e) => {
                    setRefused(true);
                    setError(isApiError(e) && e.fieldErrors.key ? e.fieldErrors.key : errorMessage(e, t));
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t(provider.connected ? 'aiSettings.connect.titleChange' : 'aiSettings.connect.title', { provider: provider.label })}</DialogTitle>
                    <DialogDescription>
                        {t(`aiSettings.providers.${provider.key}.where`)}
                        {i18n.exists(need) ? ` ${t(need)}` : null}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <GuideLinks links={linksOf(provider.key)} />
                    <Field label={t('aiSettings.connect.key')} hint={looksWrong ? <span className="igr:text-warning">{t(`aiSettings.providers.${provider.key}.prefix`)}</span> : t('aiSettings.connect.help')} error={error ?? undefined}>
                        {(field) => (
                            <Input
                                {...field}
                                type="password"
                                autoComplete="off"
                                spellCheck={false}
                                value={key}
                                onChange={(e) => setKey(e.target.value)}
                                placeholder={t(`aiSettings.providers.${provider.key}.placeholder`)}
                            />
                        )}
                    </Field>
                    {refused ? (
                        <div className="igr:overflow-hidden igr:rounded-lg igr:bg-muted/60">
                            <OftenFails provider={provider.key} />
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={connect.isPending}>
                            {t('aiSettings.connect.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
