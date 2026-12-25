import { FileText } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { useChannels } from '@/features/channels/api';
import { useMailboxes } from '@/features/mailboxes/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { contactProblem, defaultPurposes, POLICY_PURPOSES, policyChannels, policySections, policyText, policyTitle, type PolicyPurposes } from './privacyPolicy';

/**
 * «Armar la política con una guía» (0.34.0, revisión de módulos M13): el nombre del responsable, un contacto y para qué
 * usa los datos, y el texto base listo para copiar, con el aviso de revisarlo con un abogado. No guarda nada.
 */
export function PrivacyPolicyGuide({ emphasize = false }: { emphasize?: boolean }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button type="button" size="sm" variant={emphasize ? 'secondary' : 'ghost'} onClick={() => setOpen(true)}>
                <FileText />
                {t('consent.policyGuide.open')}
            </Button>
            {open ? <GuideDialog onClose={() => setOpen(false)} /> : null}
        </>
    );
}

function GuideDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [business, setBusiness] = useState(workspace.legal_name ?? workspace.name);
    const [contact, setContact] = useState('');
    const [purposes, setPurposes] = useState<PolicyPurposes>(() => defaultPurposes(workspace.modules));
    // 0.58.0: los proveedores de correo y SMS de sus cuentas (Brevo, Infobip…), para nombrarlos en el texto.
    const accounts = useChannels(workspace.id).data?.data;
    const boxes = useMailboxes(workspace.id).data;
    const channels = useMemo(() => policyChannels(accounts, boxes), [accounts, boxes]);
    const businessId = useId();
    const contactId = useId();
    const problem = contactProblem(contact);
    const ready = business.trim() !== '' && problem === null;
    const title = policyTitle(t, workspace.country);
    // Hoy en la zona del negocio: la fecha de vigencia del texto.
    const date = new Intl.DateTimeFormat('en-CA', { timeZone: workspace.timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
    const sections = useMemo(
        () =>
            ready
                ? policySections(t, {
                      business,
                      platform: workspace.branding?.name ?? 'Imagina Growth',
                      country: workspace.country,
                      contact,
                      purposes,
                      date,
                      locale: workspace.locale,
                      calls: workspace.calls?.enabled === true,
                      channels,
                      hosting: workspace.hosting,
                  })
                : [],
        [ready, t, business, workspace.branding?.name, workspace.country, workspace.locale, contact, purposes, date, workspace.calls?.enabled, channels, workspace.hosting],
    );
    const text = ready ? policyText(title, sections) : '';

    return (
        <Dialog open onOpenChange={(o) => (o ? undefined : onClose())}>
            <DialogContent dirty={false} className="igr:top-[4dvh] igr:max-h-[92dvh] igr:sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{t('consent.policyGuide.title')}</DialogTitle>
                    <DialogDescription>{t('consent.policyGuide.description')}</DialogDescription>
                </DialogHeader>
                <Callout tone="warning" title={t('consent.policyGuide.lawyerTitle')}>
                    {t('consent.policyGuide.lawyer')}
                </Callout>
                <div className="igr:mt-4 igr:grid igr:gap-5 igr:md:grid-cols-[minmax(0,18rem)_minmax(0,1fr)]">
                    <div className="igr:space-y-4">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={businessId}>{t('consent.policyGuide.business')}</Label>
                            <Input id={businessId} value={business} maxLength={160} onChange={(e) => setBusiness(e.target.value)} />
                            {business.trim() === '' ? <FieldError message={t('consent.policyGuide.businessMissing')} /> : null}
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={contactId}>{t('consent.policyGuide.contact')}</Label>
                            <Input
                                id={contactId}
                                value={contact}
                                maxLength={160}
                                aria-invalid={problem === 'invalid' ? true : undefined}
                                onChange={(e) => setContact(e.target.value)}
                            />
                            {problem === 'invalid' ? <FieldError message={t('consent.policyGuide.contactInvalid')} /> : null}
                            <p className="igr:text-caption igr:text-muted-foreground">{t('consent.policyGuide.contactHelp')}</p>
                        </div>
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:text-body igr:font-medium">{t('consent.policyGuide.purposesTitle')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('consent.policyGuide.purposesHelp')}</p>
                            {POLICY_PURPOSES.map((p) => (
                                <Switch
                                    key={p}
                                    size="sm"
                                    checked={purposes[p]}
                                    label={t(`consent.policyGuide.purpose.${p}`)}
                                    onCheckedChange={(on) => setPurposes((prev) => ({ ...prev, [p]: on }))}
                                />
                            ))}
                        </fieldset>
                    </div>
                    <section aria-labelledby={`${businessId}-preview`} className="igr:min-w-0">
                        <h3 id={`${businessId}-preview`} className="igr:mb-2 igr:text-body igr:font-medium">
                            {t('consent.policyGuide.preview')}
                        </h3>
                        {ready ? (
                            <article
                                className="igr:max-h-[52dvh] igr:space-y-3 igr:overflow-y-auto igr:rounded-xl igr:border igr:bg-muted/30 igr:p-4 igr:text-support"
                                data-testid="policy-preview"
                            >
                                <h4 className="igr:font-semibold">{title}</h4>
                                {sections.map((s) => (
                                    <div key={s.key} className="igr:space-y-1">
                                        <h5 className="igr:font-medium">{s.title}</h5>
                                        {s.paragraphs.map((para) => (
                                            <p key={para} className="igr:text-muted-foreground">
                                                {para}
                                            </p>
                                        ))}
                                        {s.items && s.items.length > 0 ? (
                                            <ul className="igr:list-disc igr:space-y-0.5 igr:pl-5 igr:text-muted-foreground">
                                                {s.items.map((i) => (
                                                    <li key={i}>{i}</li>
                                                ))}
                                            </ul>
                                        ) : null}
                                    </div>
                                ))}
                            </article>
                        ) : (
                            <p className="igr:rounded-xl igr:border igr:border-dashed igr:p-4 igr:text-support igr:text-muted-foreground">
                                {t('consent.policyGuide.fillFirst')}
                            </p>
                        )}
                    </section>
                </div>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                    {ready ? (
                        <CopyButton value={text} variant="default" onCopied={() => toast.success(t('consent.policyGuide.copied'))}>
                            {t('consent.policyGuide.copy')}
                        </CopyButton>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
