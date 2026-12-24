import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { type ContactHit, ContactPicker } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useCopyQuote } from './api';
import type { QuoteDetail, QuoteFor, QuoteRow } from './types';

/** Otra igual: para la misma persona o para otra, también desde una plantilla. Queda como borrador y se abre para revisarla. */
export function CopyDialog({ quote, onClose, onMade }: { quote: Pick<QuoteRow, 'id' | 'name' | 'is_template' | 'contact' | 'conversation_id'>; onClose: () => void; onMade: (quote: QuoteDetail) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const own = quote.contact;
    const [person, setPerson] = useState<ContactHit | null>(() => (own === null ? null : { id: own.id, name: own.name ?? own.phone ?? t('salesQuotes.list.noName'), email: null, phone: own.phone }));
    const [asked, setAsked] = useState(false);
    const copy = useCopyQuote(workspace.id);
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        setAsked(true);
        if (person === null) return;
        // Para la misma persona sigue en su chat; para otra, va donde ella tenga.
        const same = person.id === own?.id;
        const target: QuoteFor = same && quote.conversation_id !== null ? { chat: quote.conversation_id } : { contact: person.id };
        copy.mutate({ from: quote.id, ...target }, { onSuccess: onMade });
    };
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{quote.is_template ? t('salesQuotes.copy.template', { name: quote.name }) : t('salesQuotes.copy.title')}</DialogTitle>
                    <DialogDescription>{t(quote.is_template ? 'salesQuotes.copy.templateHelp' : 'salesQuotes.copy.help')}</DialogDescription>
                </DialogHeader>
                <form className="igr:space-y-4" onSubmit={submit}>
                    <Field label={t('salesQuotes.copy.who')} error={asked && person === null ? t('salesQuotes.copy.whoNeeded') : undefined}>
                        {(field) => <ContactPicker id={field.id} value={person} onChange={setPerson} canAdd={workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads')} />}
                    </Field>
                    {copy.isError ? (
                        <p role="alert" className="igr:text-support igr:text-destructive">
                            {errorMessage(copy.error, t)}
                        </p>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={copy.isPending || copy.isSuccess}>
                            {t('salesQuotes.copy.go')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
