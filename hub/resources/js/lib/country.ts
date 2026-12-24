/** El país por su nombre («CO» → «Colombia»); si el navegador no lo sabe, su código. */
export function countryName(code: string, locale: string): string {
    try {
        return new Intl.DisplayNames([locale], { type: 'region' }).of(code) ?? code;
    } catch {
        return code;
    }
}
