import { Pencil, Sparkles } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SIDE_ACTION, SideSection } from '@/components/ui/side-section';
import { Tooltip } from '@/components/ui/tooltip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useUpdateBrief } from './api';
import { briefDraft, briefEdits, briefFilled } from './logic';
import { BRIEF_KEYS, type Brief, type BriefField, type BriefKey } from './types';

/**
 * La ficha del lead que llena la IA con la conversación (M18): cada dato dice si lo
 * llenó la IA (con la frase del cliente de la que salió) o una persona. Editar un
 * dato lo deja como tuyo: la IA ya no lo cambia.
 */
export function BriefCard({ leadId, brief, editable, compact = false, intro }: { leadId: string; brief: Brief; editable: boolean; compact?: boolean; intro?: ReactNode }) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState(false);
    const filled = briefFilled(brief);

    return (
        <SideSection
            title={t('leads.brief.title')}
            titleId={`brief-${leadId}`}
            action={
                editable && !editing ? (
                    <Button type="button" size="sm" variant="ghost" className={SIDE_ACTION} onClick={() => setEditing(true)}>
                        <Pencil aria-hidden className="igr:size-3.5" />
                        {t('leads.brief.edit')}
                    </Button>
                ) : null
            }
        >
            {intro}
            {editing ? (
                <BriefForm leadId={leadId} brief={brief} compact={compact} onDone={() => setEditing(false)} />
            ) : filled === 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('leads.brief.empty')}</p>
            ) : (
                <dl className={cn('igr:grid igr:gap-x-4 igr:gap-y-3 igr:text-support', compact ? 'igr:grid-cols-2' : 'igr:sm:grid-cols-2')}>
                    {BRIEF_KEYS.map((key) => {
                        const field = brief[key];
                        if (!field || field.value === null) return null;
                        return <BriefRow key={key} field={field} name={key} compact={compact} />;
                    })}
                </dl>
            )}
            {!compact && !editing ? <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('leads.brief.help')}</p> : null}
        </SideSection>
    );
}

/** Lo que pide más de unas palabras va a todo el ancho; lo corto (ciudad, cantidad, para cuándo), de a dos. */
const WIDE: readonly BriefKey[] = ['need'];

function BriefRow({ name, field, compact }: { name: BriefKey; field: BriefField; compact: boolean }) {
    const { t } = useTranslation();
    const value = name === 'temperature' ? t(`leads.temperature.${field.value ?? 'cold'}`) : (field.value ?? '');
    return (
        <div className={cn('igr:min-w-0', WIDE.includes(name) && 'igr:col-span-full')}>
            <dt className="igr:text-caption igr:text-muted-foreground">{t(`leads.brief.fields.${name}`)}</dt>
            <dd className="igr:mt-0.5 igr:flex igr:min-w-0 igr:flex-wrap igr:items-baseline igr:gap-x-1.5">
                <span className="igr:min-w-0 igr:font-medium igr:break-words">{value}</span>
                {field.by === 'ai' ? (
                    // La marca de la IA: pequeña, con su color, y la frase del cliente al pasar el mouse o con el teclado.
                    <Tooltip content={field.quote ? t('leads.brief.fromQuote', { quote: field.quote }) : t('leads.brief.fromAi')}>
                        <span
                            role="img"
                            tabIndex={0}
                            aria-label={t('leads.brief.aiLabel')}
                            className="igr:inline-flex igr:self-center igr:rounded-sm igr:text-ai-icon igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
                        >
                            <Sparkles className="igr:size-3" aria-hidden />
                        </span>
                    </Tooltip>
                ) : (
                    <span className="igr:text-caption igr:text-muted-foreground">{t('leads.brief.byPerson')}</span>
                )}
            </dd>
            {name === 'temperature' && field.reason ? <p className="igr:text-caption igr:text-muted-foreground">{field.reason}</p> : null}
            {/* En el panel del chat la frase queda a un clic, en el mensaje mismo: aquí solo en el detalle del lead. */}
            {!compact && field.by === 'ai' && field.quote ? <p className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">«{field.quote}»</p> : null}
        </div>
    );
}

function BriefForm({ leadId, brief, compact, onDone }: { leadId: string; brief: Brief; compact: boolean; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateBrief(workspace.id);
    const [draft, setDraft] = useState(() => briefDraft(brief));
    return (
        <form
            className="igr:space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                const fields = briefEdits(brief, draft);
                if (Object.keys(fields).length === 0) {
                    onDone();
                    return;
                }
                update.mutate(
                    { id: leadId, fields },
                    {
                        onSuccess: () => {
                            toast.success(t('leads.brief.saved'));
                            onDone();
                        },
                        onError: (err) => toast.error(errorMessage(err, t)),
                    },
                );
            }}
        >
            <p className="igr:text-support igr:text-muted-foreground">{t('leads.brief.editHelp')}</p>
            <div className={cn('igr:grid igr:gap-3', !compact && 'igr:sm:grid-cols-2')}>
                {BRIEF_KEYS.map((key) => (
                    <div key={key} className="igr:space-y-1">
                        <Label htmlFor={`brief-${leadId}-${key}`}>{t(`leads.brief.fields.${key}`)}</Label>
                        {key === 'temperature' ? (
                            <Select id={`brief-${leadId}-${key}`} value={draft.temperature} onChange={(e) => setDraft({ ...draft, temperature: e.target.value })}>
                                <option value="">—</option>
                                {(['hot', 'warm', 'cold'] as const).map((k) => (
                                    <option key={k} value={k}>
                                        {t(`leads.temperature.${k}`)}
                                    </option>
                                ))}
                            </Select>
                        ) : (
                            <Input
                                id={`brief-${leadId}-${key}`}
                                maxLength={key === 'need' ? 160 : 80}
                                value={draft[key]}
                                onChange={(e) => setDraft({ ...draft, [key]: e.target.value })}
                            />
                        )}
                    </div>
                ))}
            </div>
            <div className="igr:flex igr:gap-2">
                <Button type="submit" size="sm" loading={update.isPending}>
                    {t('common.save')}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={onDone}>
                    {t('leads.brief.cancel')}
                </Button>
            </div>
        </form>
    );
}
