import type { TFunction } from 'i18next';
import { FlaskConical } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { useTestFlow } from '../api';
import { reasonText } from '../testReasons';
import type { GraphNode } from '../types';

/** Lo que quien prueba tiene que ver primero: qué le llegó y qué no salió. Lo que solo siguió de largo no lleva color. */
const TONE: Record<string, 'success' | 'destructive' | 'secondary'> = { sent: 'success', failed: 'destructive', denied: 'destructive' };

/** Una condición por lo que dice el cliente (0.93.0): la frase en la que se apoyó o por qué siguió por «No». */
const SAYS = ['no', 'nothing', 'no_ai', 'late'];
function saysText(t: TFunction, { quote, says }: Record<string, unknown>): string | null {
    if (typeof quote === 'string') return t('says.run.said', { quote });
    return typeof says === 'string' && SAYS.includes(says) ? t(`says.run.${says}`) : null;
}

/** Modo prueba (modulos.md M09): recorre el borrador sin esperas, los mensajes van a quien prueba y cada paso dice qué pasó (0.84.0, M17). */
export function TestDialog({ flowId, open, onOpenChange, nodes }: { flowId: string; open: boolean; onOpenChange: (open: boolean) => void; nodes: GraphNode[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTestFlow(workspace.id, flowId);
    const [contact, setContact] = useState<ContactHit | null>(null);
    const [phone, setPhone] = useState('');
    const fields = isApiError(test.error, 'validation') ? test.error.fieldErrors : {};
    const rest = Object.entries(fields).find(([name]) => name !== 'phone' && name !== 'contact_id')?.[1];
    const error = !test.isError ? undefined : Object.keys(fields).length > 0 ? rest : isApiError(test.error) ? test.error.message : t('flows.builder.saveFailed');
    const typeOf = (id: string) => nodes.find((n) => n.id === id)?.type ?? id;

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => {
                onOpenChange(o);
                if (!o) {
                    test.reset();
                }
            }}
        >
            <DialogContent className="igr:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('flows.test.title')}</DialogTitle>
                    <DialogDescription>{t('flows.test.description')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        test.mutate({ contact_id: contact?.id ?? null, phone: phone.trim() === '' ? null : phone.trim() });
                    }}
                >
                    <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                        <Field label={t('flows.test.phone')} hint={t('flows.test.phoneHelp')} error={fields.phone}>
                            {(field) => <Input {...field} type="tel" inputMode="tel" autoComplete="tel" value={phone} onChange={(e) => setPhone(e.target.value)} />}
                        </Field>
                        <Field label={t('flows.test.contact')} optional hint={t('flows.test.contactHelp')} error={fields.contact_id}>
                            {(field) => <ContactPicker id={field.id} value={contact} onChange={setContact} canAdd={false} />}
                        </Field>
                    </div>
                    <FieldError message={error} />
                    {test.data ? (
                        <section aria-live="polite" className="igr:space-y-2">
                            <h3 className="igr:text-section">{t('flows.test.result')}</h3>
                            <ol className="igr:max-h-72 igr:divide-y igr:overflow-y-auto">
                                {test.data.steps.map((s, i) => (
                                    <li key={`${s.node_id}-${String(i)}`} className="igr:flex igr:items-start igr:justify-between igr:gap-3 igr:py-2">
                                        <div className="igr:min-w-0">
                                            <p className="igr:text-body">
                                                <span className="igr:mr-1.5 igr:tabular-nums igr:text-muted-foreground">{i + 1}.</span>
                                                {t(`flows.nodes.${typeOf(s.node_id)}`, { defaultValue: t('flows.test.step') })}
                                            </p>
                                            {typeof s.details.reason === 'string' ? (
                                                <p className="igr:text-support igr:text-muted-foreground">
                                                    {typeof s.details.error === 'string' && s.details.error !== '' ? s.details.error : `${reasonText(t, s.details.reason)}.`}
                                                </p>
                                            ) : null}
                                            {saysText(t, s.details) !== null ? <p className="igr:text-support igr:text-pretty igr:break-words igr:text-muted-foreground">{saysText(t, s.details)}</p> : null}
                                        </div>
                                        <Badge variant={TONE[s.outcome] ?? 'secondary'} className="igr:shrink-0">
                                            {t(`flows.test.outcomes.${s.outcome}`, { defaultValue: t('flows.test.outcomes.continue') })}
                                        </Badge>
                                    </li>
                                ))}
                            </ol>
                        </section>
                    ) : null}
                    <DialogFooter>
                        <Button type="submit" loading={test.isPending}>
                            <FlaskConical />
                            {t(test.data ? 'flows.test.again' : 'flows.test.run')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
