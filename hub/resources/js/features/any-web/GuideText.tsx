/** `\x60` es el acento grave. */
const PARTS = /(\*\*[^*]+\*\*|\x60[^\x60]+\x60)/;

/** Un renglón de los pasos (`lang/es/web_guides.php`): `**así**` es un nombre del menú y `` `así` `` lo que se escribe o se busca tal cual. */
export function GuideText({ text }: { text: string }) {
    return text.split(PARTS).map((part, i) => {
        if (part.startsWith('**')) {
            return (
                <strong key={i} className="igr:font-semibold igr:text-foreground">
                    {part.slice(2, -2)}
                </strong>
            );
        }
        return part.startsWith('`') ? (
            <code key={i} className="igr:rounded igr:bg-muted igr:px-1 igr:py-0.5 igr:font-mono igr:text-caption igr:text-foreground">
                {part.slice(1, -1)}
            </code>
        ) : (
            part
        );
    });
}
