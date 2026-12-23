import { useQuery } from '@tanstack/react-query';
import { Loader2, MessageSquarePlus, Phone, UserRound } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { errorMessage } from '@/features/contacts/errors';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useStartChat } from './api';
import { LoadFailed } from './LoadFailed';
import { CONTACT_PARAM, looksLikePhone, startableAccounts, startChatBody } from './newChat';
import type { InboxAccount } from './types';

/*
 * «Nuevo chat» (C1, 0.27.0): buscar a la persona (GET contacts/search, como ⌘K) o escribir su número con el nombre, y
 * `bandeja?contacto={id}`, que abre o crea el chat de esa persona. El chat se abre vacío: el editor decide texto libre o
 * plantilla según la ventana de 24 h.
 */

interface ContactHit {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
}

function useContactHits(ws: string, q: string, enabled: boolean) {
    const term = useDebounced(q.trim(), 250);
    return useQuery({
        queryKey: ['ws', ws, 'contacts', 'search', term],
        queryFn: async ({ signal }) => (await api.get<{ data: ContactHit[] }>(`${wsPath(ws)}/contacts/search?q=${encodeURIComponent(term)}`, signal)).data,
        enabled: enabled && term.length >= 2,
        staleTime: 30_000,
    });
}

/** El botón «Nuevo chat» de la bandeja con su diálogo. */
export function NewChatButton({ accounts, compact = false }: { accounts: InboxAccount[] | undefined; /** Solo el ícono (la cabecera del celular). */ compact?: boolean }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            {compact ? (
                <Button size="icon" variant="soft" className="igr:size-8 igr:pointer-coarse:size-10" onClick={() => setOpen(true)} aria-label={t('inbox.newChat.open')} title={t('inbox.newChat.open')}>
                    <MessageSquarePlus aria-hidden />
                </Button>
            ) : (
                // Con borde y no relleno (v5): en la bandeja manda atender; el botón lleno es «Tomar el chat» o «Enviar».
                <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                    <MessageSquarePlus aria-hidden />
                    {t('inbox.newChat.open')}
                </Button>
            )}
            {open ? <NewChatDialog accounts={accounts} onClose={() => setOpen(false)} /> : null}
        </>
    );
}

function NewChatDialog({ accounts, onClose }: { accounts: InboxAccount[] | undefined; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const start = useStartChat(workspace.id);
    const [q, setQ] = useState('');
    const [name, setName] = useState('');
    const whatsapps = startableAccounts(accounts);
    const [accountId, setAccountId] = useState('');
    const phone = looksLikePhone(q);
    const hits = useContactHits(workspace.id, q, !phone);
    const ids = { q: useId(), name: useId(), account: useId() };

    const go = (input: { contactId?: string; phone?: string }) =>
        start.mutate(startChatBody({ ...input, name, accountId: whatsapps.length > 1 ? accountId || null : null }), {
            onSuccess: (r) => {
                onClose();
                void navigate(`/w/${workspace.id}/bandeja/${r.conversation_id}`);
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });

    return (
        <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('inbox.newChat.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.newChat.help')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (phone) go({ phone: q });
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={ids.q}>{t('inbox.newChat.searchLabel')}</Label>
                        <Input id={ids.q} autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('inbox.newChat.searchPlaceholder')} autoComplete="off" />
                    </div>
                    {phone ? (
                        <>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={ids.name}>{t('inbox.newChat.nameLabel')}</Label>
                                <Input id={ids.name} value={name} onChange={(e) => setName(e.target.value)} maxLength={120} placeholder={t('inbox.newChat.namePlaceholder')} />
                                <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.newChat.nameHelp')}</p>
                            </div>
                            {whatsapps.length > 1 ? (
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor={ids.account}>{t('inbox.newChat.accountLabel')}</Label>
                                    <Select id={ids.account} value={accountId} onChange={(e) => setAccountId(e.target.value)}>
                                        <option value="">{t('inbox.newChat.accountDefault')}</option>
                                        {whatsapps.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.identity ? `${a.name} · ${a.identity}` : a.name}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                            ) : null}
                            <Button type="submit" className="igr:w-full" disabled={start.isPending}>
                                {start.isPending ? <Loader2 className="igr:animate-spin" aria-hidden /> : <Phone aria-hidden />}
                                {t('inbox.newChat.startWithNumber')}
                            </Button>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.newChat.templateHint')}</p>
                        </>
                    ) : (
                        <ContactResults
                            hits={hits.data}
                            loading={hits.isFetching}
                            failed={blockedByError(hits)}
                            onRetry={() => void hits.refetch()}
                            searched={q.trim().length >= 2}
                            disabled={start.isPending}
                            onPick={(id) => go({ contactId: id })}
                        />
                    )}
                </form>
            </DialogContent>
        </Dialog>
    );
}

function ContactResults({
    hits,
    loading,
    failed,
    onRetry,
    searched,
    disabled,
    onPick,
}: {
    hits: ContactHit[] | undefined;
    loading: boolean;
    failed: boolean;
    onRetry: () => void;
    searched: boolean;
    disabled: boolean;
    onPick: (id: string) => void;
}) {
    const { t } = useTranslation();
    if (!searched) return <p className="igr:text-support igr:text-muted-foreground">{t('inbox.newChat.typeToSearch')}</p>;
    if (failed && !loading && hits === undefined) return <LoadFailed text={t('inbox.newChat.failed')} onRetry={onRetry} />;
    if (hits === undefined || (loading && hits.length === 0)) return <p className="igr:text-support igr:text-muted-foreground">{t('inbox.newChat.searching')}</p>;
    if (hits.length === 0) return <p className="igr:text-support igr:text-muted-foreground">{t('inbox.newChat.noResults')}</p>;
    return (
        <ul className="igr:max-h-72 igr:space-y-1 igr:overflow-y-auto" aria-label={t('inbox.newChat.results')}>
            {hits.slice(0, 8).map((h) => (
                <li key={h.id}>
                    <button
                        type="button"
                        disabled={disabled}
                        onClick={() => onPick(h.id)}
                        className="igr:flex igr:w-full igr:items-center igr:gap-3 igr:rounded-lg igr:px-2 igr:py-2 igr:text-left igr:hover:bg-accent igr:focus-visible:bg-accent igr:focus-visible:outline-none igr:disabled:opacity-60"
                    >
                        <UserRound className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:block igr:truncate igr:text-body igr:font-medium">{h.name || t('inbox.unknownContact')}</span>
                            <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{h.phone ?? t('inbox.newChat.noPhone')}</span>
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

/**
 * `bandeja?contacto={id}` (el contrato de C1): pide el chat de esa persona (lo crea si no tiene) y lo abre en su lugar;
 * si no se puede, dice por qué y quita el parámetro. Devuelve si lo está buscando (el centro dice «Abriendo el chat…»).
 */
export function useContactParamChat(): boolean {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const navigate = useNavigate();
    const start = useStartChat(workspace.id);
    const contact = params.get(CONTACT_PARAM);
    const asked = useRef<string | null>(null);
    useEffect(() => {
        if (!contact || asked.current === contact) return;
        asked.current = contact;
        start.mutate(
            { contact_id: contact },
            {
                onSuccess: (r) => void navigate(`/w/${workspace.id}/bandeja/${r.conversation_id}`, { replace: true }),
                onError: (e) => {
                    toast.error(errorMessage(e, t));
                    const next = new URLSearchParams(params);
                    next.delete(CONTACT_PARAM);
                    setParams(next, { replace: true });
                },
            },
        );
        // Solo cuando cambia la persona pedida.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [contact]);
    return contact !== null && start.isPending;
}
