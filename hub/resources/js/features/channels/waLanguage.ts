/** El idioma de una plantilla de Meta en palabras: «es_CO» → «Español (Colombia)» (0.84.0). Si no se reconoce, el código. */
export function waLanguageName(code: string, locale = 'es-CO'): string {
    try {
        const name = new Intl.DisplayNames([locale], { type: 'language', fallback: 'none' }).of(code.replace('_', '-'));
        return name ? name.charAt(0).toLocaleUpperCase(locale) + name.slice(1) : code;
    } catch {
        return code;
    }
}
