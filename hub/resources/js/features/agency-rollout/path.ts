/** «Llevar a mis clientes» de una plantilla o un kit; con `client`, abre a ese cliente comparado con la plantilla. */
export const rolloutPath = (ws: string, template: string, client?: string): string =>
    `/w/${ws}/agencia/plantillas/${encodeURIComponent(template)}${client ? `?cliente=${encodeURIComponent(client)}` : ''}`;
