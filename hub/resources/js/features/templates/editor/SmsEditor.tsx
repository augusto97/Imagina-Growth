import { Languages } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { Checkbox, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { SuggestVariantsButton } from '@/features/copilot/Suggest';
import { useVariableExamples } from '../api';
import { readableExcerpt } from '../content';
import { PhoneMock, SmsBubble } from './MessageMock';
import { estimateSms, maxParts, measureSms, smsOverflow, transliterateSms, type SmsLimits } from '../sms';
import { useTokenText } from '../wa/useTokenText';
import { WA_FAINT } from '../waColors';
import { VariablePicker } from './VariablePicker';

/** Cómo se muestran las letras que pasan el SMS a UCS-2: «á», «ó». */
export function quoteChars(chars: string[]): string {
    return chars.map((c) => `«${c === '\n' ? '↵' : c}»`).join(', ');
}

/**
 * El texto de un SMS (modulos.md M08): el contador del peor caso (variables a su largo máximo, como el hub), qué
 * letra lo pasa a 70 caracteres con el botón para cambiarlas por letras sin tilde, y el permiso de 2 partes, que solo
 * da el dueño. Sin ese permiso el hub no guarda ni envía un SMS que se partiría. Desde la 0.61.0, al lado, el celular
 * con el mensaje como le llega a la persona (con los datos de ejemplo en lugar de las variables).
 */
export function SmsEditor({
    text,
    allowMultipart,
    limits,
    canEdit,
    error,
    allowError,
    onChange,
}: {
    text: string;
    allowMultipart: boolean;
    limits: SmsLimits | null;
    canEdit: boolean;
    error?: string | undefined;
    allowError?: string | undefined;
    onChange: (patch: { body_text?: string; sms_allow_multipart?: boolean }) => void;
}) {
    const { t } = useTranslation();
    const isOwner = useCan('manageBilling');
    const fieldId = useId();
    const allowId = useId();
    const field = useTokenText(text, (body_text) => onChange({ body_text }));
    const info = estimateSms(text, limits);
    const overflow = smsOverflow(info, allowMultipart);
    const limit = maxParts(allowMultipart) === 1 ? info.singleLimit : maxParts(allowMultipart) * info.partLimit;
    const plain = transliterateSms(text);
    const canTransliterate = plain !== text;
    const leftover = canTransliterate ? measureSms(plain).offenders : info.offenders;
    const ratio = limit > 0 ? Math.min(1, info.length / limit) : 0;
    const tone = overflow ? 'destructive' : info.encoding === 'UCS-2' ? 'warning' : 'success';
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    const preview = readableExcerpt(text, { business: workspace.name, examples });

    return (
        <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px] igr:lg:items-start">
            <Card>
                <CardHeading title={t('templates.sms.title')} description={t('templates.sms.help')} className="igr:grid-cols-1" />
                <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <Label htmlFor={fieldId}>{t('templates.sms.text')}</Label>
                        {canEdit ? (
                            <div className="igr:flex igr:flex-wrap igr:gap-2">
                                {text.trim() !== '' ? <SuggestVariantsButton text={text} kind="sms" onPick={(body_text) => onChange({ body_text })} /> : null}
                                <VariablePicker onPick={(expr) => field.insert(expr, fieldId)} />
                            </div>
                        ) : null}
                    </div>
                    <Textarea id={fieldId} rows={5} value={field.text} onChange={(e) => field.write(e.target.value)} disabled={!canEdit} aria-invalid={error ? true : undefined} />
                    <FieldError message={error} htmlFor={fieldId} />

                    <div className="igr:space-y-1.5">
                        <div className="igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden="true">
                            <div
                                className={cn('igr:h-full igr:rounded-full igr:transition-all', tone === 'destructive' ? 'igr:bg-destructive-icon' : tone === 'warning' ? 'igr:bg-warning-icon' : 'igr:bg-success-icon')}
                                style={{ width: `${String(Math.round(ratio * 100))}%` }}
                            />
                        </div>
                        <p className={cn('igr:text-caption igr:tabular-nums', overflow ? 'igr:text-destructive' : 'igr:text-muted-foreground')} aria-live="polite" data-testid="sms-counter">
                            {t(info.hasVariables && limits ? 'templates.sms.counterWorst' : 'templates.sms.counter', { length: info.length, limit, count: Math.max(1, info.segments) })}
                        </p>
                        {info.hasVariables && limits ? (
                            <p className="igr:text-caption igr:text-muted-foreground">{t('templates.sms.variablesNote', { link: limits.link_length, store: limits.store_name_length })}</p>
                        ) : null}
                    </div>

                    {overflow ? (
                        <Callout tone="danger" title={t('templates.sms.tooLongTitle')}>
                            {t('templates.sms.tooLong', { over: overflow.over, limit: overflow.limit })}
                        </Callout>
                    ) : null}

                    {info.encoding === 'UCS-2' ? (
                        <Callout
                            tone="warning"
                            title={t('templates.sms.unicodeTitle', { chars: quoteChars(info.offenders) })}
                            action={
                                canEdit && canTransliterate ? (
                                    <Button type="button" size="sm" variant="outline" onClick={() => onChange({ body_text: plain })}>
                                        <Languages />
                                        {t('templates.sms.transliterate')}
                                    </Button>
                                ) : undefined
                            }
                        >
                            {t('templates.sms.unicodeBody')}
                            {canTransliterate && leftover.length > 0 ? ` ${t('templates.sms.unicodeLeft', { chars: quoteChars(leftover) })}` : ''}
                        </Callout>
                    ) : null}

                    <div className="igr:border-t igr:pt-3">
                        <label className="igr:flex igr:items-start igr:gap-2.5 igr:text-body">
                            <Checkbox className="igr:mt-1" checked={allowMultipart} disabled={!canEdit || !isOwner} aria-describedby={`${allowId}-help`} onChange={(e) => onChange({ sms_allow_multipart: e.target.checked })} />
                            <span className="igr:font-medium">{t('templates.sms.allowMultipart')}</span>
                        </label>
                        <p id={`${allowId}-help`} className="igr:pl-[26px] igr:text-support igr:text-muted-foreground">
                            {isOwner ? t('templates.sms.allowMultipartHelp') : t('templates.sms.allowMultipartOwner')}
                        </p>
                        <FieldError message={allowError} />
                    </div>
                </div>
            </Card>
            <aside className="igr:space-y-2 igr:lg:sticky igr:lg:top-4" aria-label={t('templates.sms.previewTitle')}>
                <PhoneMock business={workspace.name} variant="sms">
                    {preview !== '' ? <SmsBubble text={preview} /> : <p className={cn('igr:self-center igr:pt-8 igr:text-center igr:text-support', WA_FAINT)}>{t('templates.sms.previewEmpty')}</p>}
                </PhoneMock>
                <p className="igr:text-center igr:text-caption igr:text-muted-foreground">{t('templates.sms.previewHelp')}</p>
            </aside>
        </div>
    );
}
