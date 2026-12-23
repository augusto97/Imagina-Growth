import { useTranslation } from 'react-i18next';
import { Select } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { type ChatFormKind, type ChatFormRef, useWhatsAppForms } from './api';

const REF = '|';

/**
 * Elegir un formulario de WhatsApp del negocio (0.81.0): agendar un servicio, un cotizador o un juego de preguntas. Lo usan
 * el paso «Enviar un formulario» de una automatización y el botón «Abrir un formulario» de una plantilla.
 */
export function ChatFormPicker({ id, kinds, value, onChange, disabled = false }: { id: string; kinds: readonly ChatFormKind[]; value: ChatFormRef | null; onChange: (value: ChatFormRef | null) => void; disabled?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const forms = useWhatsAppForms(workspace.id);
    if (forms.isPending) return <Skeleton className="igr:h-9" />;
    if (blockedByError(forms)) return <p className="igr:text-caption igr:text-destructive">{t('channels.forms.loadError')}</p>;

    const groups = forms.data.kinds.filter((k) => kinds.includes(k.kind));
    const current = value ? `${value.kind}${REF}${value.source}` : '';
    const known = groups.some((g) => g.sources.some((s) => `${g.kind}${REF}${s.id}` === current));
    const empty = groups.every((g) => g.sources.length === 0);

    return (
        <div className="igr:space-y-1">
            <Select
                id={id}
                aria-label={t('channels.forms.label')}
                value={current}
                disabled={disabled || (empty && current === '')}
                onChange={(e) => {
                    const [kind, source] = e.target.value.split(REF);
                    onChange(kind && source ? { kind: kind as ChatFormKind, source } : null);
                }}
            >
                <option value="">{t('channels.forms.choose')}</option>
                {/* El elegido ya no está activo: se dice, en vez de mostrar otro. */}
                {current !== '' && !known ? <option value={current}>{t('channels.forms.gone')}</option> : null}
                {groups
                    .filter((g) => g.sources.length > 0)
                    .map((g) => (
                        <optgroup key={g.kind} label={t(`channels.forms.kinds.${g.kind}`)}>
                            {g.sources.map((s) => (
                                <option key={s.id} value={`${g.kind}${REF}${s.id}`}>
                                    {s.name}
                                </option>
                            ))}
                        </optgroup>
                    ))}
            </Select>
            {empty ? <p className="igr:text-caption igr:text-muted-foreground">{t(kinds.includes('booking') ? 'channels.forms.emptyAll' : 'channels.forms.empty')}</p> : null}
            {!forms.data.available ? <p className="igr:text-caption igr:text-muted-foreground">{t('channels.forms.official')}</p> : null}
        </div>
    );
}
