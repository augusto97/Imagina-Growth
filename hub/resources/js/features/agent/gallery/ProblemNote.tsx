import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { sheetsCard } from '@/features/sheets/SheetChooser';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { Trouble } from './types';

/**
 * Lo que le pasó a la hoja o a la otra app, con el botón que lo arregla (0.90.0): volver a conectar la cuenta va a Conexiones y lo demás es cosa de
 * la pantalla (`onFix`: el paso donde se cambia, o intentarlo otra vez). Lo que no está en manos de la persona no lleva botón.
 */
export function ProblemNote({ trouble, title, onFix, busy = false, className }: { trouble: Trouble; title?: string; onFix?: () => void; busy?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const label = trouble.fix === null ? null : t(`actionGallery.fix.${trouble.fix}`);
    return (
        <Callout
            tone="danger"
            title={title}
            className={className}
            action={
                trouble.fix === 'connect' ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={sheetsCard(workspace.id)}>{label}</Link>
                    </Button>
                ) : label !== null && onFix ? (
                    <Button type="button" size="sm" variant="outline" loading={busy} onClick={onFix}>
                        {label}
                    </Button>
                ) : undefined
            }
        >
            {trouble.text}
        </Callout>
    );
}
