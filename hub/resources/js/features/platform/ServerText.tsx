import { CopyButton } from '@/components/ui/copy-field';
import { cn } from '@/lib/cn';
import { serverText } from './doctor-api';

/** Un aviso de la plataforma con su comando aparte, para copiarlo sin llevarse el punto final ni media frase (0.84.0). */
export function ServerText({ text, className }: { text: string; className?: string }) {
    const { lines, commands } = serverText(text);
    if (commands.length === 0) return <p className={cn('igr:max-w-2xl igr:text-support igr:break-words igr:text-muted-foreground', className)}>{text}</p>;
    return (
        <div className={cn('igr:max-w-2xl igr:space-y-1.5 igr:text-support igr:break-words igr:text-muted-foreground', className)}>
            {lines.map((line, i) => (
                <div key={i}>
                    <p>{line}</p>
                    {commands[i] !== undefined ? <Command value={commands[i]} /> : null}
                </div>
            ))}
        </div>
    );
}

function Command({ value }: { value: string }) {
    return (
        <span className="igr:mt-1 igr:flex igr:w-fit igr:max-w-full igr:items-center igr:gap-1 igr:rounded-md igr:border igr:bg-muted/60 igr:pl-2.5">
            <code className="igr:min-w-0 igr:py-1 igr:font-mono igr:text-caption igr:break-words igr:text-foreground">{value}</code>
            <CopyButton value={value} variant="ghost" size="icon" className="igr:size-7 igr:shrink-0 igr:pointer-coarse:size-10" />
        </span>
    );
}
