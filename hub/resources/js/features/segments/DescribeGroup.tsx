import { Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { businessText, useBusiness } from '@/features/contacts/business';
import { useCopilotStatus } from '@/features/copilot/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { type DescribedGroup, useDescribeGroup } from './api';

/** Lo mismo que pide el hub (`POST copilot/segments`). */
export const DESCRIBE_MIN = 8;
export const DESCRIBE_MAX = 500;

/**
 * «Descríbelo con tus palabras» (0.33.0, revisión de módulos K15): en un grupo nuevo, la descripción del dueño se
 * vuelve condiciones que se revisan antes de guardar. Solo con la IA disponible y para quien la usa.
 */
export function DescribeGroup({ onDone }: { onDone: (group: DescribedGroup) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const business = useBusiness();
    const canAi = useCan('useAi');
    const status = useCopilotStatus(workspace.id, canAi);
    const describe = useDescribeGroup(workspace.id);
    const [text, setText] = useState('');
    const [error, setError] = useState<string | null>(null);

    if (!canAi || status.data?.available !== true) {
        return null;
    }
    const ready = text.trim().length >= DESCRIBE_MIN && !describe.isPending;
    const submit = () => {
        if (!ready) {
            return;
        }
        setError(null);
        describe.mutate(text.trim(), {
            onSuccess: onDone,
            onError: (e) => setError(isApiError(e) && e.message !== '' ? e.message : t('segments.fromWords.failed')),
        });
    };

    return (
        <form
            className="igr:mx-auto igr:max-w-xl igr:space-y-2 igr:text-left"
            onSubmit={(e) => {
                e.preventDefault();
                submit();
            }}
        >
            <Label htmlFor="segment-describe" className="igr:flex igr:items-center igr:gap-1.5">
                <Sparkles className="igr:size-3.5 igr:text-primary" aria-hidden="true" />
                {t('segments.fromWords.title')}
            </Label>
            <p className="igr:text-support igr:text-muted-foreground">{t('segments.fromWords.help')}</p>
            <Textarea
                id="segment-describe"
                className="igr:min-h-16"
                value={text}
                maxLength={DESCRIBE_MAX}
                placeholder={t(business.servicesOnly ? `segments.fromWords.placeholder${businessText(business)}` : 'segments.fromWords.placeholder')}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                    if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
                        e.preventDefault();
                        submit();
                    }
                }}
            />
            {error ? (
                <p className="igr:text-caption igr:text-destructive" role="alert">
                    {error}
                </p>
            ) : null}
            <div className="igr:flex igr:justify-end">
                <Button type="submit" size="sm" loading={describe.isPending} disabled={!ready}>
                    <Sparkles />
                    {t('segments.fromWords.submit')}
                </Button>
            </div>
        </form>
    );
}

/** Aviso sobre las condiciones que armó la IA, con lo que no se pudo armar. */
export function DescribedNotice({ leftOut }: { leftOut: string[] }) {
    const { t } = useTranslation();
    return (
        <Callout tone="info" icon={Sparkles} title={t('segments.fromWords.reviewTitle')} className="igr:mb-3">
            <p>{t('segments.fromWords.reviewHelp')}</p>
            {leftOut.length > 0 ? <p className="igr:mt-1">{t('segments.fromWords.leftOut', { items: leftOut.join('; ') })}</p> : null}
        </Callout>
    );
}
