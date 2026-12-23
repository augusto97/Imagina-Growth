import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { Select } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ClientMember, REVIEW_DAYS, useReviewAccess } from './api';
import { SheetForm } from './SheetForm';

/**
 * «Cuenta para revisor» (0.44.1): esa persona entra unos días sin la verificación en dos pasos, para que el revisor de Meta o Google
 * pruebe la app. Nunca se ofrece a quien administra la plataforma.
 */
export function ReviewAccessForm({ member, onClose }: { member: ClientMember; onClose: () => void }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const review = useReviewAccess();
    const [days, setDays] = useState<number>(REVIEW_DAYS[1]);
    const name = member.name || member.email;
    const save = () =>
        review.mutate(
            { user: member.id, days },
            {
                onSuccess: (r) => {
                    toast.success(t('platform.clients.review.granted', { name, date: formatDate(r.user.review_until, locale) }));
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );
    return (
        <SheetForm title={t('platform.clients.review.title')} hint={t('platform.clients.review.help', { name })} action={t('platform.clients.review.grant')} busy={review.isPending} onSubmit={save} onCancel={onClose}>
            <Field label={t('platform.clients.review.days')}>
                {(field) => (
                    <Select {...field} value={String(days)} onChange={(e) => setDays(Number(e.target.value))}>
                        {REVIEW_DAYS.map((d) => (
                            <option key={d} value={d}>
                                {t('platform.clients.review.daysOption', { count: d })}
                            </option>
                        ))}
                    </Select>
                )}
            </Field>
        </SheetForm>
    );
}
