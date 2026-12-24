import type { PortableKind } from '@/features/agency/api';

/** «Llevar a mis clientes» de una plantilla o un kit; con `client`, abre a ese cliente comparado con la plantilla. */
export const rolloutPath = (ws: string, template: string, client?: string): string =>
    `/w/${ws}/agencia/plantillas/${encodeURIComponent(template)}${client ? `?cliente=${encodeURIComponent(client)}` : ''}`;

const EDITORS: Record<PortableKind, (id: string) => string> = {
    flow: (id) => `flujos/${id}`,
    segment: (id) => `segmentos/${id}`,
    widget: (id) => `en-el-sitio/${id}`,
    template: (id) => `plantillas/${id}`,
    campaign: (id) => `campanas/${id}/editar`,
    agent: () => 'bandeja/agente',
};

/** El editor de una pieza en la cuenta de ese cliente: para lo que se hace allá, como completar algo suyo o prenderla. */
export const piecePath = (client: string, kind: PortableKind, piece: string): string => `/w/${client}/${EDITORS[kind](encodeURIComponent(piece))}`;
