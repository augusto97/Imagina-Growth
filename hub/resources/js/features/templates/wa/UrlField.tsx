import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { VariablePicker } from '../editor/VariablePicker';
import { useTokenText } from './useTokenText';

/** ¿Lo escrito puede llegar a ser una dirección? Mientras se escribe «https://» no se avisa nada. */
function looksLikeLink(sample: string): boolean {
    const text = sample.trim().toLowerCase();
    return text === '' || /^https?:\/\//.test(text) || 'https://'.startsWith(text) || 'http://'.startsWith(text);
}

/**
 * A dónde lleva un botón (0.84.0): una dirección con los datos como fichas («[Página del negocio]/ofertas»), igual que el texto
 * del mensaje, y debajo la dirección de ejemplo. Se guarda en Liquid.
 */
export function UrlField({ n, value, disabled, error, onChange }: { n: number; value: string; disabled: boolean; error?: string | undefined; onChange: (liquid: string) => void }) {
    const { t } = useTranslation();
    const { text, sample, write } = useTokenText(value, onChange);
    const hint = !looksLikeLink(sample) ? <span className="igr:text-warning">{t('templates.wa.compose.urlHelp')}</span> : sample !== text ? <span className="igr:break-all">{sample}</span> : undefined;

    return (
        <Field label={t('templates.wa.compose.buttonUrl', { n })} error={error} hint={hint}>
            {(field) => (
                <div className="igr:flex igr:gap-2">
                    <Input {...field} type="text" inputMode="url" autoCapitalize="none" value={text} maxLength={500} disabled={disabled} placeholder="https://" onChange={(e) => write(e.target.value)} />
                    {/* Un dato de estos ya es la dirección completa: reemplaza lo que haya. */}
                    <VariablePicker links size="icon" disabled={disabled} label={t('templates.wa.compose.addLink', { n })} onPick={onChange} />
                </div>
            )}
        </Field>
    );
}
