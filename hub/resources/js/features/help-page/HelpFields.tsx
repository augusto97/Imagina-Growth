import { ExternalLink } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Checkbox, Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { useHelpPage } from './api';
import { type HelpChoice, OTHER } from './logic';
import type { HelpBrief, HelpFinding } from './types';

/** Lo que el hub encontró al guardar: algo que parece interno y nadie ha leído. Entonces no guardó nada. */
export function findingsOf(error: unknown): HelpFinding[] {
    const body = isApiError(error, 'validation') ? (error.body as { findings?: HelpFinding[] } | null) : null;
    return Array.isArray(body?.findings) ? body.findings : [];
}

/** Cada motivo una vez, con todo lo que lo trae. */
export function FindingsList({ findings }: { findings: readonly HelpFinding[] }) {
    const { t } = useTranslation();
    const reasons = [...new Set(findings.map((finding) => finding.why))];
    return (
        <ul className="igr:space-y-1">
            {reasons.map((why) => {
                const texts = [...new Set(findings.filter((finding) => finding.why === why && finding.text !== '').map((finding) => t('helpPage.read.quote', { text: finding.text })))];
                return (
                    <li key={why}>
                        <span className="igr:text-foreground">{why}</span>
                        {texts.length > 0 ? <span className="igr:block igr:break-words">{texts.slice(0, 5).join(', ')}</span> : null}
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * «Mostrar en la página de ayuda» al escribir una respuesta (0.91.0): un solo «Guardar» para lo que sabe el agente y para la página. Lo
 * que parece interno se dice aquí, con su motivo: se corrige arriba o se acepta tal como está. `refused`: por eso no se guardó, y el foco va ahí.
 */
export function HelpFields({
    value,
    onChange,
    help,
    findings,
    refused = false,
}: {
    value: HelpChoice;
    onChange: (value: HelpChoice) => void;
    help?: HelpBrief | null;
    findings: readonly HelpFinding[];
    refused?: boolean;
}) {
    const { t } = useTranslation();
    const why = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!refused || findings.length === 0) return;
        why.current?.focus({ preventScroll: true });
        (why.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'nearest' });
    }, [refused, findings]);
    const { workspace } = useWorkspace();
    const page = useHelpPage(workspace.id).data;
    const live = page?.settings.on === true;
    const about = help?.state === 'held' ? 'held' : !live ? 'waiting' : help?.state === 'on' ? 'shown' : 'live';
    return (
        <div className="igr:space-y-3 igr:border-t igr:pt-4">
            <div>
                <Switch checked={value.show} onCheckedChange={(show) => onChange({ ...value, show })} label={t('helpPage.field.switch')} description={t(`helpPage.field.${about}`)} />
                {live && value.show && help?.url ? (
                    <a href={help.url} target="_blank" rel="noopener noreferrer" className="igr:mt-1 igr:ml-14 igr:inline-flex igr:min-h-6 igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:pointer-coarse:min-h-10">
                        {t('helpPage.field.see')}
                        <ExternalLink className="igr:size-3.5" aria-hidden />
                    </a>
                ) : null}
            </div>
            {value.show ? (
                <>
                    <Field label={t('helpPage.field.topic')}>
                        {(field) => (
                            <Select {...field} disabled={page === undefined} value={value.topic} onChange={(e) => onChange({ ...value, topic: e.target.value })}>
                                {help == null || help.state === 'off' ? <option value="">{t('helpPage.field.auto')}</option> : null}
                                {(page?.settings.topics ?? []).map((topic) => (
                                    <option key={topic.key} value={topic.key}>
                                        {topic.name}
                                    </option>
                                ))}
                                <option value={OTHER}>{t('helpPage.shown.other')}</option>
                            </Select>
                        )}
                    </Field>
                    {findings.length > 0 ? (
                        <div ref={why} tabIndex={-1} role="group" aria-label={t('helpPage.field.why')} className="igr:scroll-my-20 igr:rounded-card igr:outline-none">
                            <Callout tone="warning" title={t('helpPage.field.why')}>
                                <FindingsList findings={findings} />
                                <label className="igr:mt-2.5 igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:text-foreground">
                                    <Checkbox className="igr:mt-0.5" checked={value.read} onChange={(e) => onChange({ ...value, read: e.target.checked })} aria-label={t('helpPage.field.read')} />
                                    <span>
                                        {t('helpPage.field.read')}
                                        <span className="igr:block igr:text-muted-foreground">{t('helpPage.field.readHelp')}</span>
                                    </span>
                                </label>
                            </Callout>
                        </div>
                    ) : null}
                </>
            ) : null}
        </div>
    );
}
