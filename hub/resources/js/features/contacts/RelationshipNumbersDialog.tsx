import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { type BulkRelationshipResult, type Relationship, RELATIONSHIPS, parsePhones, useBulkRelationship, useRelationshipTypes } from './relationship';

/**
 * Marcar en lote: los contactos elegidos en una lista (`contactIds`) o, sin ellos, una lista de números pegada (la
 * familia, el equipo, los proveedores). Nunca crea contactos: los números que no están se cuentan aparte.
 */
export function RelationshipNumbersDialog({
    open,
    onOpenChange,
    contactIds,
    initial = 'personal',
    onDone,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    contactIds?: string[];
    initial?: Relationship;
    onDone?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const bulk = useBulkRelationship(workspace.id);
    const [relationship, setRelationship] = useState<Relationship>(initial);
    // Los tipos propios del negocio (0.11.0) también se pueden marcar en lote.
    const customTypes = (useRelationshipTypes(workspace.id).data?.data ?? []).filter((x) => !x.builtin);
    const [text, setText] = useState('');
    const [result, setResult] = useState<BulkRelationshipResult | null>(null);
    const byIds = contactIds !== undefined && contactIds.length > 0;
    const phones = parsePhones(text);
    const ready = byIds || phones.length > 0;

    const submit = () =>
        bulk.mutate(byIds ? { relationship, contact_ids: contactIds } : { relationship, phones }, {
            onSuccess: (r) => {
                toast.success(
                    t('contacts.relationship.bulk.done', { count: r.updated }),
                    r.dismissed_leads > 0 ? t('contacts.relationship.dismissedLeads', { count: r.dismissed_leads }) : undefined,
                );
                onDone?.();
                if (byIds || (r.phones_not_found === 0 && r.phones_invalid === 0)) {
                    onOpenChange(false);
                } else {
                    setResult(r);
                }
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{byIds ? t('contacts.relationship.bulk.titleSelected', { count: contactIds.length }) : t('contacts.relationship.bulk.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.relationship.bulk.description')}</DialogDescription>
                </DialogHeader>
                <form
                    id="relationship-bulk"
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (ready) submit();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="relationship-bulk-value">{t('contacts.relationship.bulk.as')}</Label>
                        <Select id="relationship-bulk-value" value={relationship} onChange={(e) => setRelationship(e.target.value)}>
                            {RELATIONSHIPS.map((r) => (
                                <option key={r} value={r}>
                                    {t(`contacts.relationship.mark.${r}`)}
                                </option>
                            ))}
                            {customTypes.map((type) => (
                                <option key={type.key} value={type.key}>
                                    {t('contacts.relationship.markCustom', { name: type.name })}
                                </option>
                            ))}
                        </Select>
                    </div>
                    {byIds ? null : (
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="relationship-bulk-phones">{t('contacts.relationship.bulk.phones')}</Label>
                            <Textarea
                                id="relationship-bulk-phones"
                                rows={6}
                                value={text}
                                onChange={(e) => {
                                    setText(e.target.value);
                                    setResult(null);
                                }}
                                placeholder={t('contacts.relationship.bulk.phonesPlaceholder')}
                                aria-describedby="relationship-bulk-phones-help"
                            />
                            <p id="relationship-bulk-phones-help" className="igr:text-caption igr:text-muted-foreground">
                                {phones.length > 0 ? t('contacts.relationship.bulk.phonesCount', { count: phones.length }) : t('contacts.relationship.bulk.phonesHelp')}
                            </p>
                        </div>
                    )}
                    {result ? (
                        <Callout tone="info" title={t('contacts.relationship.bulk.done', { count: result.updated })}>
                            {[
                                result.phones_not_found > 0 ? t('contacts.relationship.bulk.notFound', { count: result.phones_not_found }) : null,
                                result.phones_invalid > 0 ? t('contacts.relationship.bulk.invalid', { count: result.phones_invalid }) : null,
                            ]
                                .filter(Boolean)
                                .join(' ')}
                        </Callout>
                    ) : null}
                </form>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                        {result ? t('common.close') : t('common.cancel')}
                    </Button>
                    <Button type="submit" form="relationship-bulk" disabled={!ready} loading={bulk.isPending}>
                        {t('contacts.relationship.bulk.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
