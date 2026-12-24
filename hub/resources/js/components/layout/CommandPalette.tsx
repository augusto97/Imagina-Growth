import { useQuery } from '@tanstack/react-query';
import { Command } from 'cmdk';
import {
    CalendarPlus,
    CreditCard,
    FileText,
    LifeBuoy,
    Loader2,
    Lock,
    type LucideIcon,
    Megaphone,
    MessageSquarePlus,
    Moon,
    PanelLeftClose,
    PanelLeftOpen,
    Plug,
    Plus,
    Settings2,
    Sparkles,
    Sun,
    SunMoon,
    User,
    UserPlus,
} from 'lucide-react';
import { useCallback, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate } from 'react-router';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { wsPath } from '@/api/queries';
import { OVERLAY } from '@/components/ui/dialog-frame';
import { Kbd } from '@/components/ui/kbd';
import { useAssistant } from '@/features/assistant/model';
import { type CreateKey, createOptions, useQuick } from '@/features/quick/model';
import { useQuoteSheet } from '@/features/sales-quotes/open';
import { useDebounced } from '@/hooks/useDebounced';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import { useReturnFocus } from '@/hooks/useReturnFocus';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { useUi } from '@/stores/ui';
import { useCommandContext } from './commandContext';
import { commandFilter, FALLBACK_HIT, SERVER_HIT } from './commandSearch';
import { isMacPlatform, workspaceInitials } from './Sidebar';
import { itemLock, itemPath, navContext, sectionName, sectionPath, sectionPurpose, textBusinessType, visibleSections } from './nav';

interface ContactHit {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
    city: string | null;
    orders_count: number;
}

/** Contactos por nombre, correo o teléfono (índice ciego del hub; GET contacts/search). */
function useContactSearch(ws: string, q: string, enabled: boolean) {
    const term = useDebounced(q.trim(), 250);
    return useQuery({
        queryKey: ['ws', ws, 'contacts', 'search', term],
        queryFn: async ({ signal }) => (await api.get<{ data: ContactHit[] }>(`${wsPath(ws)}/contacts/search?q=${encodeURIComponent(term)}`, signal)).data,
        enabled: enabled && term.length >= 2,
        staleTime: 30_000,
    });
}

/**
 * Una entrada de ⌘K. `value` la identifica (único); `keywords[0]` es su nombre y el resto, las palabras de apoyo con que
 * también se encuentra (`commandSearch.ts`).
 */
function Item({ onSelect, children, value, keywords = [] }: { onSelect: () => void; children: ReactNode; value: string; keywords?: string[] }) {
    return (
        <Command.Item
            value={value}
            keywords={keywords}
            onSelect={onSelect}
            className="igr:flex igr:cursor-default igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-2 igr:text-support igr:pointer-coarse:min-h-10 igr:data-[selected=true]:bg-accent igr:[&_svg]:size-4 igr:[&_svg]:text-muted-foreground"
        >
            {children}
        </Command.Item>
    );
}

/** Los atajos con el teclado no se muestran en el celular. */
const SHORTCUT = 'igr:ml-auto igr:text-caption igr:text-muted-foreground igr:pointer-coarse:hidden';

const CREATE_ICONS: Record<CreateKey, LucideIcon> = { contact: UserPlus, booking: CalendarPlus, chat: MessageSquarePlus, charge: CreditCard, quote: FileText, case: LifeBuoy, campaign: Megaphone };

const groupClass =
    'igr:px-1 igr:py-1 igr:[&_[cmdk-group-heading]]:px-2 igr:[&_[cmdk-group-heading]]:py-1.5 igr:[&_[cmdk-group-heading]]:text-caption igr:[&_[cmdk-group-heading]]:font-medium igr:[&_[cmdk-group-heading]]:text-muted-foreground';

/**
 * Paleta ⌘K: buscar personas, crear (`createOptions`), navegar, cambiar de espacio de trabajo y acciones rápidas. Ordena por la calidad de la
 * coincidencia (`commandFilter`): lo que se llama así o empieza así primero; «Preguntar a la IA», siempre al final.
 */
export function CommandPalette() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { pathname } = useLocation();
    const { workspace, me } = useWorkspace();
    const { commandOpen, setCommandOpen, setTheme, sidebarCollapsed, setSidebarCollapsed } = useUi();
    const desktop = useMedia(DESKTOP_QUERY);
    const canSearchContacts = useCan('viewAssignedContacts');
    const canAsk = useCan('useAi');
    const askAi = useAssistant((st) => st.ask);
    const [query, setQuery] = useState('');
    const contacts = useContactSearch(workspace.id, query, commandOpen && canSearchContacts);
    const quotes = useQuoteSheet();
    const base = `/w/${workspace.id}`;

    const close = (open: boolean) => {
        setCommandOpen(open);
        if (!open) {
            setQuery('');
        }
    };
    const go = (path: string) => {
        close(false);
        void navigate(path);
    };
    const nav = navContext(workspace);
    const sections = visibleSections(nav);
    const create = (key: CreateKey) => {
        if (key === 'booking') return go(`${base}/agenda?nueva=`);
        if (key === 'campaign') return go(`${base}/campanas/nueva`);
        close(false);
        if (key === 'quote') return quotes.pick();
        useQuick.getState().start(key, pathname);
    };
    const creates = createOptions(nav);
    const withCases = workspace.abilities.includes('useInbox') && (nav.modules == null || nav.modules.includes('inbox'));
    const searching = canSearchContacts && query.trim().length >= 2;
    // Las acciones de la pantalla (el chat abierto, 0.19.0) van primero, con su atajo.
    const screen = useCommandContext((s) => s.group);
    const mac = isMacPlatform();
    // Al cerrar, el foco vuelve a donde estaba; con una acción del chat (responder, nota) lo pone ella, en el editor.
    const box = useRef<HTMLDivElement>(null);
    const keepFocus = useRef(false);
    const actionTakesFocus = useCallback((e: Event) => {
        if (keepFocus.current) e.preventDefault();
        keepFocus.current = false;
    }, []);
    const onCloseAutoFocus = useReturnFocus(box, actionTakesFocus);

    return (
        <DialogPrimitive.Root open={commandOpen} onOpenChange={close}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className={OVERLAY} />
                <DialogPrimitive.Content
                    ref={box}
                    aria-describedby={undefined}
                    onCloseAutoFocus={onCloseAutoFocus}
                    className="igr-dialog igr:fixed igr:left-1/2 igr:top-[15vh] igr:z-50 igr:w-[calc(100%-2rem)] igr:max-w-xl igr:-translate-x-1/2 igr:overflow-hidden igr:rounded-2xl igr:border igr:bg-popover igr:text-popover-foreground igr:shadow-lg"
                >
                    <DialogPrimitive.Title className="igr:sr-only">{t('command.title')}</DialogPrimitive.Title>
                    <Command label={t('command.title')} loop filter={commandFilter}>
                        <Command.Input
                            value={query}
                            onValueChange={setQuery}
                            placeholder={canSearchContacts ? t('command.placeholderContacts') : t('command.placeholder')}
                            className="igr:h-12 igr:w-full igr:border-b igr:bg-transparent igr:px-4 igr:text-body igr:outline-none igr:placeholder:text-muted-foreground igr:max-sm:text-base"
                        />
                        <Command.List className="igr:max-h-[min(24rem,60dvh)] igr:overflow-y-auto igr:p-1.5">
                            <Command.Empty className="igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground">
                                {searching && contacts.isFetching ? t('command.searchingContacts') : t('command.empty')}
                            </Command.Empty>
                            {screen && screen.commands.length > 0 ? (
                                <Command.Group heading={screen.title} className={groupClass}>
                                    {screen.commands.map((cmd) => (
                                        <Item
                                            key={cmd.id}
                                            value={`pantalla:${screen.owner}:${cmd.id}`}
                                            keywords={[cmd.label, cmd.keywords ?? '', screen.title]}
                                            onSelect={() => {
                                                keepFocus.current = true;
                                                close(false);
                                                cmd.run();
                                            }}
                                        >
                                            {cmd.icon ? <cmd.icon /> : null}
                                            <span className="igr:flex-1 igr:truncate">{cmd.label}</span>
                                            {cmd.keys ? (
                                                <span className="igr:flex igr:gap-0.5" aria-hidden>
                                                    {cmd.keys.map((k) => (
                                                        <Kbd key={k}>{k === 'mod' ? (mac ? '⌘' : 'Ctrl') : k}</Kbd>
                                                    ))}
                                                </span>
                                            ) : null}
                                        </Item>
                                    ))}
                                </Command.Group>
                            ) : null}
                            {searching ? (
                                <Command.Group heading={t('command.contacts')} className={groupClass}>
                                    {contacts.isFetching && !contacts.data ? (
                                        <Command.Loading>
                                            <div className="igr:flex igr:items-center igr:gap-2 igr:px-2 igr:py-2 igr:text-support igr:text-muted-foreground">
                                                <Loader2 className="igr:size-4 igr:animate-spin" />
                                                {t('command.searchingContacts')}
                                            </div>
                                        </Command.Loading>
                                    ) : null}
                                    {(contacts.data ?? []).map((c) => (
                                        // Lo encontró el servidor: la paleta no lo vuelve a filtrar.
                                        <Item key={c.id} value={`${SERVER_HIT}${c.id}`} onSelect={() => go(`${base}/contactos/${c.id}`)}>
                                            <User />
                                            <span className="igr:min-w-0 igr:flex-1">
                                                <span className="igr:block igr:truncate">{c.name || c.email || c.phone || t('contacts.noName')}</span>
                                                <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">
                                                    {[c.email, c.phone, c.city].filter(Boolean).join(' · ')}
                                                </span>
                                            </span>
                                            {c.orders_count > 0 ? (
                                                <span className="igr:text-caption igr:text-muted-foreground">{t('command.orders', { count: c.orders_count })}</span>
                                            ) : null}
                                        </Item>
                                    ))}
                                    {contacts.data && contacts.data.length > 0 ? (
                                        <Item value={`${SERVER_HIT}todos`} onSelect={() => go(`${base}/contactos?q=${encodeURIComponent(query.trim())}`)}>
                                            <User />
                                            {t('command.allContacts', { q: query.trim() })}
                                        </Item>
                                    ) : null}
                                </Command.Group>
                            ) : null}
                            {creates.length > 0 ? (
                                <Command.Group heading={t('command.create')} className={groupClass}>
                                    {creates.map((key) => {
                                        const Icon = CREATE_ICONS[key];
                                        return (
                                            <Item key={key} value={`crear:${key}`} keywords={[t(`command.new.${key}`), t(`command.newKeywords.${key}`)]} onSelect={() => create(key)}>
                                                <Icon />
                                                {t(`command.new.${key}`)}
                                            </Item>
                                        );
                                    })}
                                </Command.Group>
                            ) : null}
                            {/* Cada sección con su página de entrada y sus pantallas; los nombres de antes también encuentran (flujos, segmentos…). */}
                            {/* Las secciones de una sola página juntas en «Ir a»; las demás, cada una con su resumen y sus pantallas. */}
                            <Command.Group heading={t('command.goTo')} className={groupClass}>
                                {sections
                                    .filter((section) => section.items.length === 0)
                                    .map((section) => {
                                        const name = sectionName(t, section.key, nav.vertical);
                                        const SectionIcon = section.icon;
                                        return (
                                            <Item
                                                key={section.key}
                                                value={`seccion:${section.key}`}
                                                keywords={[name, sectionPurpose(t, section.key, nav.vertical, textBusinessType(nav))]}
                                                onSelect={() => go(sectionPath(base, section))}
                                            >
                                                <SectionIcon />
                                                {name}
                                                {section.shortcut ? (
                                                    <span className={SHORTCUT}>G {section.shortcut.toUpperCase()}</span>
                                                ) : null}
                                            </Item>
                                        );
                                    })}
                            </Command.Group>
                            {sections
                                .filter((section) => section.items.length > 0)
                                .map((section) => {
                                    const name = sectionName(t, section.key, nav.vertical);
                                    const SectionIcon = section.icon;
                                    return (
                                        <Command.Group key={section.key} heading={name} className={groupClass}>
                                            <Item
                                                value={`resumen:${section.key}`}
                                                keywords={[name, sectionPurpose(t, section.key, nav.vertical, textBusinessType(nav))]}
                                                onSelect={() => go(sectionPath(base, section))}
                                            >
                                                <SectionIcon />
                                                {t('command.sectionOverview', { section: name })}
                                            </Item>
                                            {section.items.map((item) => {
                                                const Icon = item.icon;
                                                const locked = itemLock(item, nav) !== null;
                                                return (
                                                    <Item
                                                        key={item.key}
                                                        value={`pantalla:${item.key}`}
                                                        keywords={[
                                                            t(`nav.${item.key}`),
                                                            name,
                                                            item.group ? t(`nav.groups.${item.group}`) : '',
                                                            t(`nav.keywords.${item.key}`, { defaultValue: '' }),
                                                        ]}
                                                        onSelect={() => go(itemPath(base, item))}
                                                    >
                                                        <Icon />
                                                        {t(`nav.${item.key}`)}
                                                        {locked ? <Lock className="igr:size-3!" aria-label={t('ui.locked.short.generic')} /> : null}
                                                        {item.shortcut ? (
                                                            <span className={SHORTCUT}>G {item.shortcut.toUpperCase()}</span>
                                                        ) : null}
                                                    </Item>
                                                );
                                            })}
                                        </Command.Group>
                                    );
                                })}
                            <Command.Group heading={t('command.actions')} className={groupClass}>
                                {workspace.abilities.includes('manageSites') ? (
                                    <Item value="accion:conectar" keywords={[t('command.connectSite')]} onSelect={() => go(`${base}/sitios?conectar=1`)}>
                                        <Plug />
                                        {t('command.connectSite')}
                                    </Item>
                                ) : null}
                                {/* «cobrar» sin una pasarela: a donde se conecta. */}
                                {workspace.abilities.includes('manageWorkspace') && workspace.connections?.payments === false ? (
                                    <Item value="accion:cobros" keywords={[t('command.connectCharges'), t('command.connectChargesKeywords')]} onSelect={() => go(`${base}/conexiones?tarjeta=cobros`)}>
                                        <CreditCard />
                                        {t('command.connectCharges')}
                                    </Item>
                                ) : null}
                                {/* Una pestaña de «Leads» que no sale en el menú (0.92.0). */}
                                {creates.includes('quote') ? (
                                    <Item value="accion:cotizaciones" keywords={[t('command.quotes'), t('command.quotesKeywords')]} onSelect={() => go(`${base}/leads?tab=cotizaciones`)}>
                                        <FileText />
                                        {t('command.quotes')}
                                    </Item>
                                ) : null}
                                {/* Una pantalla dentro de «Comentarios» que no sale en el menú (0.86.0). */}
                                {sections.some((section) => section.items.some((item) => item.key === 'comments')) ? (
                                    <Item value="accion:comentarios-ia" keywords={[t('command.commentsAi'), t('command.commentsAiKeywords')]} onSelect={() => go(`${base}/comentarios/ia`)}>
                                        <Sparkles />
                                        {t('command.commentsAi')}
                                    </Item>
                                ) : null}
                                {/* Una parte de «Lo que sabe» el agente (0.91.0). */}
                                {workspace.abilities.includes('manageInbox') && sections.some((section) => section.items.some((item) => item.key === 'agent')) ? (
                                    <Item value="accion:pagina-ayuda" keywords={[t('command.helpPage'), t('command.helpPageKeywords')]} onSelect={() => go(`${base}/bandeja/agente?seccion=conocimiento&parte=ayuda`)}>
                                        <LifeBuoy />
                                        {t('command.helpPage')}
                                    </Item>
                                ) : null}
                                {/* «Casos» no sale en el menú hasta el primero (0.91.0): aquí se encuentra igual, y también sus ajustes. */}
                                {withCases && workspace.connections?.cases !== true ? (
                                    <Item value="accion:casos" keywords={[t('nav.cases'), t('nav.keywords.cases')]} onSelect={() => go(`${base}/casos`)}>
                                        <LifeBuoy />
                                        {t('nav.cases')}
                                    </Item>
                                ) : null}
                                {withCases && workspace.abilities.includes('manageInbox') ? (
                                    <Item value="accion:casos-ajustes" keywords={[t('command.casesSettings'), t('nav.keywords.cases')]} onSelect={() => go(`${base}/casos/ajustes`)}>
                                        <Settings2 />
                                        {t('command.casesSettings')}
                                    </Item>
                                ) : null}
                                {workspace.abilities.includes('manageMembers') ? (
                                    <Item value="accion:invitar" keywords={[t('command.invite')]} onSelect={() => go(`${base}/equipo?invitar=1`)}>
                                        <UserPlus />
                                        {t('command.invite')}
                                    </Item>
                                ) : null}
                                <Item value="accion:espacio" keywords={[t('nav.newWorkspace')]} onSelect={() => go('/onboarding')}>
                                    <Plus />
                                    {t('nav.newWorkspace')}
                                </Item>
                                <Item
                                    value="tema:claro"
                                    keywords={[t('command.themeLight'), t('theme.title'), t('theme.light')]}
                                    onSelect={() => {
                                        setTheme('light');
                                        close(false);
                                    }}
                                >
                                    <Sun />
                                    {t('command.themeLight')}
                                </Item>
                                <Item
                                    value="tema:oscuro"
                                    keywords={[t('command.themeDark'), t('theme.title'), t('theme.dark')]}
                                    onSelect={() => {
                                        setTheme('dark');
                                        close(false);
                                    }}
                                >
                                    <Moon />
                                    {t('command.themeDark')}
                                </Item>
                                <Item
                                    value="tema:sistema"
                                    keywords={[t('command.themeSystem'), t('theme.title'), t('theme.system')]}
                                    onSelect={() => {
                                        setTheme('system');
                                        close(false);
                                    }}
                                >
                                    <SunMoon />
                                    {t('command.themeSystem')}
                                </Item>
                                {desktop ? (
                                    <Item
                                        value="accion:barra"
                                        keywords={[sidebarCollapsed ? t('nav.expandSidebar') : t('nav.collapseSidebar')]}
                                        onSelect={() => {
                                            setSidebarCollapsed(!sidebarCollapsed);
                                            close(false);
                                        }}
                                    >
                                        {sidebarCollapsed ? <PanelLeftOpen /> : <PanelLeftClose />}
                                        {sidebarCollapsed ? t('nav.expandSidebar') : t('nav.collapseSidebar')}
                                        <span className={SHORTCUT}>{isMacPlatform() ? '⌘B' : 'Ctrl+B'}</span>
                                    </Item>
                                ) : null}
                            </Command.Group>
                            {me.workspaces.length > 1 ? (
                                <Command.Group heading={t('nav.workspaces')} className={groupClass}>
                                    {me.workspaces
                                        .filter((ws) => ws.id !== workspace.id)
                                        .map((ws) => (
                                            <Item key={ws.id} value={`espacio:${ws.id}`} keywords={[ws.name, t('command.switchTo', { name: ws.name })]} onSelect={() => go(`/w/${ws.id}`)}>
                                                <span className="igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded igr:bg-muted igr:text-caption igr:font-semibold">
                                                    {workspaceInitials(ws.name)}
                                                </span>
                                                {t('command.switchTo', { name: ws.name })}
                                            </Item>
                                        ))}
                                </Command.Group>
                            ) : null}
                            {canAsk ? (
                                <Command.Group heading={t('nav.askAi')} className={groupClass}>
                                    {/* Siempre aparece, se escriba lo que se escriba, pero de último: lo que coincide va primero. */}
                                    <Item
                                        value={`${FALLBACK_HIT}preguntar`}
                                        keywords={[t('nav.askAi')]}
                                        onSelect={() => {
                                            close(false);
                                            askAi(query);
                                        }}
                                    >
                                        <Sparkles />
                                        {query.trim() !== '' ? t('command.askAi', { q: query.trim() }) : t('command.openAi')}
                                    </Item>
                                </Command.Group>
                            ) : null}
                        </Command.List>
                    </Command>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
