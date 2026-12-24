/** Lo que hace el cliente, dicho de una vez: «pide que…», «no puede pagar», «ya pagó». Sin las palabras que además son cosas («compra», «cuenta», «reserva»). */
const TELLS =
    /^(?:(?:no|ya|todavía|aún|se) )*(?:acepta|agradece|avisa|busca|cancela|confirma|cree|cuenta que|desea|dice|está|exige|insiste|menciona|necesita|pagó|pide|piensa|prefiere|pregunta|puede|quiere|quisiera|rechaza|recibió|reclama|recomienda|reporta|responde|se queja|sigue|solicita|tiene)(?= |$)/iu;

/**
 * Cómo se lee una idea dentro de una frase (0.93.0): la que ya cuenta qué hace el cliente va de corrido («Un cliente pide que le devuelvan el dinero») y la que
 * no, entre comillas («Un cliente dice «devolución»»). Devuelve lo que recibe `t()`: la clave del texto que toca (`key` o `keyTold`) y la idea lista para ponerla ahí.
 */
export function phraseText(key: string, phrase: string): [key: string, values: { phrase: string }] {
    const clean = phrase.trim().replace(/[.\s]+$/, '');
    return TELLS.test(clean) ? [`${key}Told`, { phrase: clean.charAt(0).toLowerCase() + clean.slice(1) }] : [key, { phrase: clean }];
}
