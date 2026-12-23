import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { ConnectionStatus } from './api';

/** Lista desplegable con su etiqueta y ayuda (el `Select` del panel). */
export function SelectField({
    id,
    label,
    value,
    onChange,
    options,
    placeholder,
    help,
    disabled,
}: {
    id: string;
    label: ReactNode;
    value: string;
    onChange: (value: string) => void;
    options: { value: string; label: string }[];
    placeholder: string;
    help?: ReactNode;
    disabled?: boolean;
}) {
    return (
        <div className="igr:space-y-1">
            <Label htmlFor={id}>{label}</Label>
            <Select id={id} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
                <option value="">{placeholder}</option>
                {options.map((o) => (
                    <option key={o.value} value={o.value}>
                        {o.label}
                    </option>
                ))}
            </Select>
            {help ? <p className="igr:text-xs igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

export function StatusBadge({ status }: { status: ConnectionStatus | 'none' | 'unavailable' }) {
    const { t } = useTranslation();
    const variant = status === 'active' ? 'success' : status === 'expired' || status === 'error' ? 'warning' : 'outline';
    return <Badge variant={variant}>{t(`connections.status.${status}`)}</Badge>;
}
