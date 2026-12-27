import type { LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';

/* Lo que comparten las tarjetas de «Mi cuenta». */

export function Section({ icon, title, description, children }: { icon: LucideIcon; title: string; description: string; children: ReactNode }) {
    return (
        <Card>
            <CardHeader>
                <div className="igr:flex igr:items-start igr:gap-3">
                    <IconTile icon={icon} tone="slate" size="sm" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <CardTitle className="igr:text-body">{title}</CardTitle>
                        <CardDescription className="igr:mt-1">{description}</CardDescription>
                    </div>
                </div>
            </CardHeader>
            <CardContent>{children}</CardContent>
        </Card>
    );
}

type Errors = Record<string, string | undefined>;

/** Envía un formulario corto: los errores van a su campo; lo que no es de un campo, a un aviso. */
export function useSubmit(fields: readonly string[]) {
    const { t } = useTranslation();
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);
    const run = async (action: () => Promise<void>) => {
        setBusy(true);
        setErrors({});
        try {
            await action();
        } catch (e) {
            const own = isApiError(e) ? Object.fromEntries(Object.entries(e.fieldErrors).filter(([field]) => fields.includes(field))) : {};
            if (Object.keys(own).length > 0) {
                setErrors(own);
            } else {
                toast.error(t('errors.title'), isApiError(e, 'rate_limited') ? t('auth.tooManyAttempts') : isApiError(e) && e.message !== '' ? e.message : t('errors.generic'));
            }
        } finally {
            setBusy(false);
        }
    };
    return { errors, setErrors, busy, run };
}

export function Field({ id, label, error, ...input }: { id: string; label: string; error?: string | undefined } & Omit<React.ComponentProps<typeof Input>, 'id'>) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} aria-invalid={error ? true : undefined} {...input} />
            <FieldError message={error} />
        </div>
    );
}
