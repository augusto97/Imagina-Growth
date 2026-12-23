import { RefreshCw, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { AiBadge } from '@/features/copilot/AiBadge';
import { copilotError } from '@/features/copilot/CopilotDialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { type TemplateCategory, useAiEmail, useAiEmailPreview } from '../api';
import { AI_BRIEF_MAX, AI_EMAIL_KINDS, type AiEmail, type AiEmailKind, aiBriefBody, aiCategory, aiSubjectLine } from './aiEmail';
import { EmailMock } from './MessageMock';

/*
 * «Crear con IA» del editor de correo (0.63.0, modulos.md M08). Primero el pedido (tipo de correo, qué quiere lograr,
 * la oferta y a quién va); después el correo armado con los bloques del editor, con los datos de ejemplo, para verlo
 * antes de usarlo. «Usar este correo» reemplaza el lienzo (se deshace con «Deshacer») y, si se deja marcado, llena el
 * asunto y el preencabezado. Se monta al abrirse.
 */

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    category: TemplateCategory;
    /** El nombre del negocio para la bandeja de entrada de la vista previa. */
    business: string;
    /** Arma el correo con el estilo del correo abierto y lo compila a HTML (sin tocar el lienzo). */
    compose: (email: AiEmail) => string;
    onUse: (email: AiEmail, withSubject: boolean) => void;
    /** Si se ofrece llenar el asunto y el preencabezado. */
    canFillSubject: boolean;
}

export function AiEmailDialog({ open, onOpenChange, category, business, compose, onUse, canFillSubject }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const write = useAiEmail(workspace.id);
    const preview = useAiEmailPreview(workspace.id);
    const [form, setForm] = useState({ goal: '', offer: '', audience: '', kind: 'promo' as AiEmailKind });
    const [result, setResult] = useState<{ email: AiEmail; html: string } | null>(null);
    const [withSubject, setWithSubject] = useState(true);
    const brief = aiBriefBody(form, category);
    const utility = aiCategory(category) === 'utility';

    const run = () => {
        if (!brief) return;
        write.mutate(brief, {
            onSuccess: (email) => {
                const html = compose(email);
                setResult({ email, html });
                preview.mutate({ category, ...aiSubjectLine(email), body_html: html });
            },
        });
    };

    const lines = result ? aiSubjectLine(result.email) : null;
    const shown = preview.data?.html ?? (preview.isError ? (result?.html ?? null) : null);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="igr:flex igr:items-center igr:gap-2">
                        <Sparkles className="igr:size-4 igr:text-brand" aria-hidden />
                        {t('templates.ai.title')}
                    </DialogTitle>
                    <DialogDescription>{t('templates.ai.description')}</DialogDescription>
                </DialogHeader>

                {result === null ? (
                    <form
                        id="ai-email-brief"
                        className="igr:space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            run();
                        }}
                    >
                        <div className="igr:space-y-1.5">
                            <p className="igr:text-support igr:font-medium">{t('templates.ai.kindLabel')}</p>
                            <ChipGroup label={t('templates.ai.kindLabel')}>
                                {AI_EMAIL_KINDS.map((kind) => (
                                    <Chip key={kind} pressed={form.kind === kind} disabled={write.isPending} onClick={() => setForm((f) => ({ ...f, kind }))}>
                                        {t(`templates.ai.kinds.${kind}`)}
                                    </Chip>
                                ))}
                            </ChipGroup>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="ai-email-goal">{t('templates.ai.goal')}</Label>
                            <Textarea
                                id="ai-email-goal"
                                rows={3}
                                value={form.goal}
                                maxLength={AI_BRIEF_MAX.goal}
                                disabled={write.isPending}
                                placeholder={t(`templates.ai.goalExamples.${form.kind}`)}
                                onChange={(e) => setForm((f) => ({ ...f, goal: e.target.value }))}
                            />
                        </div>
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="ai-email-offer">{t('templates.ai.offer')}</Label>
                                <Input
                                    id="ai-email-offer"
                                    value={form.offer}
                                    maxLength={AI_BRIEF_MAX.offer}
                                    disabled={write.isPending}
                                    placeholder={t(utility ? 'templates.ai.offerPlaceholderInfo' : 'templates.ai.offerPlaceholder')}
                                    onChange={(e) => setForm((f) => ({ ...f, offer: e.target.value }))}
                                />
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="ai-email-audience">{t('templates.ai.audience')}</Label>
                                <Input
                                    id="ai-email-audience"
                                    value={form.audience}
                                    maxLength={AI_BRIEF_MAX.audience}
                                    disabled={write.isPending}
                                    placeholder={t('templates.ai.audiencePlaceholder')}
                                    onChange={(e) => setForm((f) => ({ ...f, audience: e.target.value }))}
                                />
                            </div>
                        </div>
                        <p className="igr:text-caption igr:leading-relaxed igr:text-muted-foreground">{t(utility ? 'templates.ai.utilityNote' : 'templates.ai.offerHelp')}</p>
                        {write.isPending ? (
                            <p className="igr:flex igr:items-center igr:gap-2 igr:rounded-lg igr:bg-brand-soft igr:px-3 igr:py-2 igr:text-support igr:text-brand-soft-foreground" role="status">
                                <Sparkles className="igr:size-4 igr:shrink-0 igr:animate-pulse" aria-hidden />
                                {t('templates.ai.writing')}
                            </p>
                        ) : null}
                        <FieldError message={write.isError ? copilotError(write.error, t('copilot.errors.generic')) : undefined} />
                    </form>
                ) : (
                    <div className="igr:space-y-3">
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                            <AiBadge />
                            <span className="igr:text-caption igr:text-muted-foreground">{t('templates.ai.sampleData')}</span>
                        </div>
                        {shown !== null ? (
                            <EmailMock business={business} subject={preview.data?.subject ?? lines?.subject ?? null} preheader={preview.data?.preheader ?? lines?.preheader ?? null} html={shown} htmlHeight={400} />
                        ) : (
                            <div className="igr:space-y-2 igr:rounded-xl igr:border igr:p-3" role="status" aria-label={t('templates.ai.previewLoading')}>
                                <Skeleton className="igr:h-5 igr:w-2/3" />
                                <Skeleton className="igr:h-4 igr:w-1/2" />
                                <Skeleton className="igr:h-[360px]" />
                            </div>
                        )}
                        {result.email.left_out ? (
                            <Callout tone="warning" title={t('templates.ai.leftOut')}>
                                {result.email.left_out}
                            </Callout>
                        ) : null}
                        {canFillSubject ? (
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <Checkbox checked={withSubject} onChange={(e) => setWithSubject(e.target.checked)} />
                                {t('templates.ai.useSubject')}
                            </label>
                        ) : null}
                        <p className="igr:text-caption igr:text-muted-foreground">{t('templates.ai.replaceNote')}</p>
                        <FieldError message={write.isError ? copilotError(write.error, t('copilot.errors.generic')) : undefined} />
                    </div>
                )}

                <DialogFooter>
                    {result === null ? (
                        <>
                            <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" form="ai-email-brief" loading={write.isPending} disabled={brief === null}>
                                <Sparkles />
                                {t('templates.ai.create')}
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button
                                type="button"
                                variant="ghost"
                                disabled={write.isPending}
                                onClick={() => {
                                    setResult(null);
                                    preview.reset();
                                }}
                            >
                                {t('templates.ai.back')}
                            </Button>
                            <Button type="button" variant="outline" loading={write.isPending} onClick={run}>
                                <RefreshCw />
                                {t('templates.ai.again')}
                            </Button>
                            <Button
                                type="button"
                                disabled={write.isPending}
                                onClick={() => {
                                    onUse(result.email, canFillSubject && withSubject);
                                    onOpenChange(false);
                                }}
                            >
                                {t('templates.ai.use')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
