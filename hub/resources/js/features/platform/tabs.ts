/*
 * Las pestañas de Plataforma en cuatro grupos (0.81.0). Cada una conserva su clave en la dirección (`?pestana=doctor`): los
 * enlaces de antes abren la pestaña y su grupo.
 */
export type PlatformTab = 'accounts' | 'requests' | 'invoices' | 'cobros' | 'plans' | 'ia' | 'fx' | 'health' | 'doctor' | 'updates' | 'backups' | 'ajustes' | 'marca';
export type PlatformGroup = 'clients' | 'money' | 'server' | 'settings';

export const PLATFORM_GROUPS: readonly { key: PlatformGroup; tabs: readonly { key: PlatformTab; label: string }[] }[] = [
    {
        key: 'clients',
        tabs: [
            { key: 'accounts', label: 'accounts' },
            { key: 'requests', label: 'requests' },
        ],
    },
    {
        key: 'money',
        tabs: [
            { key: 'invoices', label: 'invoices' },
            { key: 'cobros', label: 'collections' },
            { key: 'plans', label: 'plans' },
            { key: 'ia', label: 'ai' },
            { key: 'fx', label: 'fx' },
        ],
    },
    {
        key: 'server',
        tabs: [
            { key: 'doctor', label: 'doctor' },
            { key: 'health', label: 'health' },
            { key: 'updates', label: 'updates' },
            { key: 'backups', label: 'backups' },
        ],
    },
    {
        key: 'settings',
        tabs: [
            { key: 'ajustes', label: 'settings' },
            { key: 'marca', label: 'brand' },
        ],
    },
];

/** La pestaña de la dirección y su grupo; una que no existe abre la primera (Clientes) en lugar de una pantalla vacía. */
export function platformTab(raw: string | null): { tab: PlatformTab; group: (typeof PLATFORM_GROUPS)[number] } {
    for (const group of PLATFORM_GROUPS) {
        const found = group.tabs.find((tab) => tab.key === raw);
        if (found) return { tab: found.key, group };
    }
    const group = PLATFORM_GROUPS[0] as (typeof PLATFORM_GROUPS)[number];
    return { tab: 'accounts', group };
}
