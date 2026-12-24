import { AlertCircle } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { RecoverSteps } from '@/features/channels/OtherAssistant';

/** Un botón de texto debajo de una burbuja, con una zona de toque más grande de lo que se ve. */
export const LINE_ACTION =
    'igr:relative igr:rounded-sm igr:font-medium igr:text-foreground igr:underline-offset-2 igr:outline-none igr:after:absolute igr:after:-inset-x-1.5 igr:after:-inset-y-3 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:text-muted-foreground igr:disabled:no-underline';

/** Qué se puede hacer con lo que no salió: un botón o, con `to`, un enlace. */
export interface FailedAction {
    key: string;
    label: string;
    onClick?: () => void;
    to?: string;
    /** Ya se tocó y sigue en eso. */
    busy?: boolean;
}

/**
 * Debajo de una burbuja que no salió (0.84.0): el motivo en palabras y qué hacer con ella. Va fuera de la burbuja para que se
 * lea igual con cualquier color. Sirve para lo que no salió del navegador (`unsent.ts`) y para lo que WhatsApp o Meta
 * rechazaron después (`problem` del mensaje); `detail` es lo que dijeron, para quien da soporte. `recover` (0.87.0): el chat lo
 * tiene otro asistente en Meta; «Cómo recuperarlo» abre los pasos.
 */
export function FailedLine({ reason, detail, actions: given = [], recover = false }: { reason: string; detail?: string | null; actions?: FailedAction[]; recover?: boolean }) {
    const { t } = useTranslation();
    const [recovering, setRecovering] = useState(false);
    const actions: FailedAction[] = recover ? [...given, { key: 'recover', label: t('otherAssistant.how'), onClick: () => setRecovering(true) }] : given;
    return (
        <div className="igr:flex igr:justify-end">
            <div className="igr:mt-1 igr:flex igr:max-w-[85%] igr:flex-wrap igr:items-center igr:justify-end igr:gap-x-4 igr:gap-y-1 igr:rounded-xl igr:bg-card/90 igr:px-2.5 igr:py-1 igr:text-caption igr:sm:max-w-[72%]">
                <p role="status" title={detail ?? undefined} className="igr:flex igr:items-start igr:gap-1.5 igr:text-pretty igr:text-destructive">
                    <AlertCircle className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t('inbox.delivery.notSentBecause', { reason })}
                </p>
                {actions.length > 0 ? (
                    <span className="igr:flex igr:gap-4">
                        {actions.map((a) =>
                            a.to !== undefined ? (
                                <Link key={a.key} to={a.to} className={LINE_ACTION}>
                                    {a.label}
                                </Link>
                            ) : (
                                <button key={a.key} type="button" className={LINE_ACTION} disabled={a.busy} aria-busy={a.busy || undefined} onClick={a.onClick}>
                                    {a.label}
                                </button>
                            ),
                        )}
                    </span>
                ) : null}
            </div>
            <RecoverSteps open={recovering} onClose={() => setRecovering(false)} />
        </div>
    );
}
