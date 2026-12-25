import { ExternalLink, UserRound, Wrench } from 'lucide-react';
import { type ReactNode, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { SiteDetail } from '@/api/types';
import { ChoiceCard } from '@/components/ui/choice-card';
import { CopyButton } from '@/components/ui/copy-field';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { said, useChangeWeb } from './api';
import { CheckLine } from './CheckLine';
import { GuideText } from './GuideText';
import { guideFor } from './logic';
import { ShareSteps } from './ShareSteps';
import type { WebLine, WebVia } from './types';

function Step({ n, children }: { n: number; children: ReactNode }) {
    return (
        <li className="igr:flex igr:gap-3">
            <span className="igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-brand-soft-foreground igr:tabular-nums">
                {n}
            </span>
            <div className="igr:min-w-0 igr:flex-1 igr:pt-1 igr:text-support igr:text-foreground">{children}</div>
        </li>
    );
}

function Lines({ items }: { items: string[] }) {
    return items.map((item) => (
        <p key={item}>
            <GuideText text={item} />
        </p>
    ));
}

/**
 * Los pasos de una plataforma con el código, o el enlace para quien maneja la web, y «Ya lo pegué» (0.95.0). Es la misma pieza al conectarla, en la
 * bienvenida y en la página de la web. Quien la muestra sabe cuándo quedó: `site.web.line` cambia con la comprobación o con la primera visita.
 */
export function InstallGuide({ site, web, look = false, checks = true }: { site: SiteDetail; web: WebLine; look?: boolean; /** Sin «Ya lo pegué»: ya está al lado. */ checks?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useChangeWeb(workspace.id, site.id);
    const name = useId();
    const [who, setWho] = useState<'me' | 'other'>(web.link !== null ? 'other' : 'me');
    const [copied, setCopied] = useState(false);
    // Lo que se supo con la otra forma de ponerlo ya no dice nada.
    const [changed, setChanged] = useState(false);
    const guide = guideFor(web, site.platform);
    const waiting = web.line.state !== 'ok';
    const steps = guide?.steps ?? [];
    const check = (primary: boolean, other = false) => <CheckLine key={web.via} site={site} last={changed ? null : web.line.check} waiting={waiting} primary={primary} look={look} other={other} />;
    return (
        <div className="igr:space-y-5">
            <fieldset>
                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('anyWeb.who.legend')}</legend>
                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                    <ChoiceCard name={name} value="me" size="sm" icon={Wrench} checked={who === 'me'} onChange={() => setWho('me')} title={t('anyWeb.who.me')} description={t('anyWeb.who.meHelp')} />
                    <ChoiceCard
                        name={name}
                        value="other"
                        size="sm"
                        icon={UserRound}
                        tone="violet"
                        checked={who === 'other'}
                        onChange={() => setWho('other')}
                        title={t('anyWeb.who.other')}
                        description={t('anyWeb.who.otherHelp')}
                    />
                </div>
            </fieldset>
            {who === 'other' ? (
                <>
                    <ShareSteps site={site} web={web} />
                    {checks && web.link !== null ? <div className="igr:border-t igr:pt-4">{check(false, true)}</div> : null}
                </>
            ) : (
                <>
                    {guide?.tag_manager ? null : (
                        <SegmentedControl<WebVia>
                            label={t('anyWeb.install.via')}
                            value={change.isPending ? (change.variables.via ?? web.via) : web.via}
                            onChange={(via) => {
                                setChanged(true);
                                change.mutate({ via }, { onError: (e) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic'))) });
                            }}
                            options={[
                                { value: 'code', label: site.platform === 'other' ? t('anyWeb.install.viaCodeOther') : t('anyWeb.install.viaCode', { platform: t(`anyWeb.names.${site.platform}`) }) },
                                { value: 'tag_manager', label: t('anyWeb.install.viaTag') },
                            ]}
                        />
                    )}
                    {guide && guide.before.length > 0 ? (
                        <div className="igr:space-y-1 igr:rounded-lg igr:bg-muted/60 igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                            <p className="igr:font-medium igr:text-foreground">{t('anyWeb.install.before')}</p>
                            <Lines items={guide.before} />
                        </div>
                    ) : null}
                    <ol className="igr:space-y-4" aria-label={t('anyWeb.install.steps')}>
                        <Step n={1}>
                            <p>{t('anyWeb.install.copyStep')}</p>
                            <div className="igr:mt-2 igr:rounded-lg igr:border igr:bg-muted/40 igr:p-3">
                                <code className="igr:block igr:font-mono igr:text-caption igr:break-all" data-testid="web-code">
                                    {web.code}
                                </code>
                                <CopyButton value={web.code} variant={copied ? 'outline' : 'default'} size="sm" className="igr:mt-3" onCopied={() => setCopied(true)}>
                                    {t('anyWeb.install.copy')}
                                </CopyButton>
                            </div>
                        </Step>
                        {steps.map((step, i) => (
                            <Step key={step} n={i + 2}>
                                <GuideText text={step} />
                            </Step>
                        ))}
                        {checks ? (
                            <Step n={steps.length + 2}>
                                <p className="igr:mb-2">{t('anyWeb.install.checkStep')}</p>
                                {/* Un solo botón principal: primero copiar; después, comprobar. */}
                                {check(copied)}
                            </Step>
                        ) : null}
                    </ol>
                    {guide && (guide.after.length > 0 || guide.help !== null) ? (
                        <div className="igr:space-y-1 igr:border-t igr:pt-4 igr:text-support igr:text-muted-foreground">
                            <Lines items={guide.after} />
                            {guide.help !== null ? (
                                <a href={guide.help} target="_blank" rel="noopener noreferrer" className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline">
                                    {t('anyWeb.install.help', { name: guide.name })}
                                    <ExternalLink className="igr:size-3.5" aria-hidden />
                                </a>
                            ) : null}
                        </div>
                    ) : null}
                </>
            )}
        </div>
    );
}
