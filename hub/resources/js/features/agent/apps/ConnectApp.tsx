import { ExternalLink, LockKeyhole, Plug } from 'lucide-react';
import { type SyntheticEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { EmptyState } from '@/components/ui/empty-state';
import { FieldError } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { serverProblems } from '@/lib/forms';
import { toast } from '@/stores/toast';
import { type Access, AccessFields, EMPTY_ACCESS } from './AccessFields';
import { AppMark } from './AppMark';
import { APP_SERVICES, type AppNeeds, type AppService, type AppsLimits } from './apps';
import { type ConnectPayload, isConnected, useAppLogin, useConnectApp } from './appsApi';

/*
 * Conectar otra app (0.90.0, docs/diseno/conexiones-abiertas.md §4): se elige cuál, se dice de dónde sale el enlace con los nombres de sus botones y
 * se pega. Quien la conecta no tiene por qué saber si su app usa clave o cuenta: se prueba y, si falta algo, se le pide eso y nada más. Lo que se
 * escribe aquí no se guarda en el panel y no vuelve del hub.
 */

/** Dónde se crea la clave, en la que tiene su propia página para eso. */
const ZAPIER_PAGE = 'https://mcp.zapier.com';

interface Props {
    limits: AppsLimits | undefined;
    /** La que se estaba conectando y lo que pasó, si vuelve de entrar con su cuenta. */
    start: AppService | null;
    notice: string | null;
    onConnected: (id: string) => void;
    onClose: () => void;
}

export function ConnectApp({ limits, onClose, ...form }: Props) {
    const { t } = useTranslation();
    const [typed, setTyped] = useState(false);
    const full = limits !== undefined && limits.connected >= limits.apps;
    return (
        <Sheet open onOpenChange={(open) => (open ? undefined : onClose())}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-xl" dirty={typed}>
                <SheetHeader>
                    <SheetTitle>{t('agentApps.add.title')}</SheetTitle>
                    <SheetDescription>{t('agentApps.add.help')}</SheetDescription>
                </SheetHeader>
                {full ? (
                    <SheetBody>
                        <EmptyState size="compact" icon={Plug} title={t('agentApps.fullTitle', { max: limits.apps })} description={t('agentApps.full')} />
                    </SheetBody>
                ) : (
                    <ConnectForm {...form} onTyped={setTyped} onCancel={onClose} />
                )}
            </SheetContent>
        </Sheet>
    );
}

function ConnectForm({ start, notice, onConnected, onTyped, onCancel }: Omit<Props, 'limits' | 'onClose'> & { onTyped: (typed: boolean) => void; onCancel: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectApp(workspace.id);
    const login = useAppLogin(workspace.id);
    const [service, setService] = useState<AppService | null>(start);
    const [access, setAccess] = useState<Access>(EMPTY_ACCESS);
    /** Lo que pidió la app al probar el enlace. */
    const [needs, setNeeds] = useState<AppNeeds | null>(null);
    /** «Tengo una clave»: en una que se conecta con la cuenta, o antes de que la app la pida. */
    const [withKey, setWithKey] = useState(false);
    const [tried, setTried] = useState(false);
    const steps = useRef<HTMLDivElement>(null);
    const chose = useRef(false);
    useEffect(() => {
        // En el celular los pasos quedan debajo de lo que se ve.
        if (chose.current) (steps.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' });
    }, [service]);

    const ownLink = service === 'n8n' || service === 'other';
    const askedLogin = needs?.needs === 'login';
    const askedKey = needs?.needs === 'key';
    const account = !withKey && (service === 'make' || service === 'notion' || askedLogin);
    const show = {
        link: ownLink,
        key: !account && (service === 'zapier' || service === 'n8n' || withKey || askedKey),
        keyRequired: service === 'zapier' || askedKey || (withKey && (!ownLink || askedLogin)),
        header: ownLink,
    };
    const missing = { link: show.link && access.link.trim() === '', key: show.key && show.keyRequired && access.key.trim() === '' };
    const known = service !== null && service !== 'other' ? t(`agentApps.services.${service}.name`) : null;
    const name = needs?.name ?? known ?? '';
    // Lo que no es de un campo que se ve, se dice abajo. En Zapier la clave y el enlace van en el mismo.
    const seen = [...(show.link || service === 'zapier' ? (['link'] as const) : []), ...(show.key ? (['key'] as const) : []), ...(show.key && show.header ? (['header'] as const) : [])];
    const problems = serverProblems(connect.error ?? login.error, seen, t('errors.generic'));

    const forget = () => {
        connect.reset();
        login.reset();
        setTried(false);
    };
    const choose = (next: AppService) => {
        forget();
        chose.current = true;
        setService(next);
        setAccess(EMPTY_ACCESS);
        setNeeds(null);
        setWithKey(false);
        onTyped(false);
    };
    const type = (patch: Partial<Access>) => {
        const next = { ...access, ...patch };
        forget();
        setAccess(next);
        // Con otro enlace, lo que pidió el de antes ya no dice nada.
        if (patch.link !== undefined) setNeeds(null);
        onTyped(next.link.trim() !== '' || next.key.trim() !== '');
    };

    const submit = async (e: SyntheticEvent) => {
        e.preventDefault();
        if (service === null || login.busy) return;
        setTried(true);
        if (missing.link || missing.key) return;
        try {
            if (account) {
                await login.go({ service, ...(ownLink ? { link: access.link.trim() } : {}) });
                return;
            }
            const result = await connect.mutateAsync(payloadFor(service, access, show.key));
            if (isConnected(result)) {
                toast.success(t('agentApps.add.connected', { name: result.app.name }));
                onConnected(result.app.id);
            } else {
                setNeeds(result);
                setTried(false);
                if (result.needs === 'login') setWithKey(false);
            }
        } catch (error) {
            // Lo que pasó lo dice cada campo. Si no deja entrar con la cuenta desde aquí, queda la clave.
            if (isApiError(error) && (error.body as { reason?: string } | null)?.reason === 'no_login') setWithKey(true);
        }
    };

    return (
        <form className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col" onSubmit={(e) => void submit(e)} noValidate>
            <SheetBody className="igr:space-y-6">
                {notice !== null && service === start ? <Callout tone="warning">{notice}</Callout> : null}
                <fieldset>
                    <legend className="igr:mb-2 igr:text-body igr:font-semibold">{t('agentApps.add.which')}</legend>
                    <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                        {APP_SERVICES.map((s) => (
                            <ChoiceCard
                                key={s}
                                size="sm"
                                className={s === 'other' ? 'igr:sm:col-span-2' : undefined}
                                name="agent-app-service"
                                value={s}
                                checked={service === s}
                                onChange={() => choose(s)}
                                leading={<AppMark service={s} size="sm" />}
                                title={t(`agentApps.services.${s}.name`)}
                                description={t(`agentApps.services.${s}.what`)}
                            />
                        ))}
                    </div>
                </fieldset>
                {service !== null ? (
                    <div ref={steps} className="igr:space-y-5">
                        <Steps service={service} />
                        {service === 'zapier' ? (
                            <Button asChild variant="outline" size="sm">
                                <a href={ZAPIER_PAGE} target="_blank" rel="noreferrer">
                                    <ExternalLink aria-hidden />
                                    {t('agentApps.add.open', { name })}
                                    <span className="igr:sr-only">{t('agentApps.add.newTab')}</span>
                                </a>
                            </Button>
                        ) : null}
                        <AccessFields
                            service={service}
                            name={known}
                            access={access}
                            onChange={type}
                            show={show}
                            needs={needs}
                            errors={{
                                link: tried && missing.link ? t('agentApps.fields.missingLink') : problems.field.link,
                                key: tried && missing.key ? t('agentApps.fields.missingKey') : problems.field.key,
                                header: problems.field.header,
                            }}
                        />
                        {askedLogin && account ? (
                            <Callout tone="info" title={t('agentApps.fields.loginNeeded', { name })}>
                                {t('agentApps.add.leaving')}
                            </Callout>
                        ) : null}
                        <FieldError message={problems.general} />
                        <OtherWay
                            canLogin={service === 'notion' || askedLogin}
                            canKey={!account ? !show.key : service !== 'make'}
                            withKey={withKey}
                            onChange={(next) => {
                                forget();
                                setWithKey(next);
                            }}
                        />
                        {!account ? (
                            <p className="igr:flex igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                <LockKeyhole className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                {t('agentApps.add.private')}
                            </p>
                        ) : null}
                    </div>
                ) : null}
            </SheetBody>
            {service !== null ? (
                <SheetFooter>
                    <Button type="button" variant="ghost" onClick={onCancel}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" loading={connect.isPending || login.busy}>
                        {t(account ? (known !== null ? 'agentApps.add.withAccount' : 'agentApps.add.withMyAccount') : 'agentApps.add.submit', { name: known })}
                    </Button>
                </SheetFooter>
            ) : null}
        </form>
    );
}

/** Zapier: la clave o el enlace completo van en el mismo campo, y el hub sabe cuál es. */
function payloadFor(service: AppService, access: Access, withKey: boolean): ConnectPayload {
    const [link, key, header] = [access.link.trim(), access.key.trim(), access.header.trim()];
    if (service === 'zapier') return { service, link: key };
    return { service, ...(link !== '' ? { link } : {}), ...(withKey && key !== '' ? { key, ...(header !== '' ? { header } : {}) } : {}) };
}

/** De dónde sale, con los nombres de los botones de esa app. */
function Steps({ service }: { service: AppService }) {
    const { t } = useTranslation();
    const steps: unknown = t(`agentApps.services.${service}.steps`, { returnObjects: true });
    const note = service === 'make' ? t('agentApps.services.make.note') : null;
    return (
        <section>
            <h3 className="igr:text-body igr:font-semibold">{t('agentApps.add.how')}</h3>
            <ol className="igr:mt-2.5 igr:space-y-2.5">
                {(Array.isArray(steps) ? steps : []).map((step, i) => (
                    <li key={i} className="igr:flex igr:gap-2.5 igr:text-support">
                        <span aria-hidden className="igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-brand-soft-foreground">
                            {i + 1}
                        </span>
                        <span className="igr:min-w-0">{String(step)}</span>
                    </li>
                ))}
            </ol>
            {note !== null ? <p className="igr:mt-2.5 igr:text-support igr:text-muted-foreground">{note}</p> : null}
        </section>
    );
}

/** Cambiar entre la cuenta y la clave, en la que admite las dos; o decir que se tiene una clave antes de que la app la pida. */
function OtherWay({ canLogin, canKey, withKey, onChange }: { canLogin: boolean; canKey: boolean; withKey: boolean; onChange: (withKey: boolean) => void }) {
    const { t } = useTranslation();
    if (withKey ? !canLogin : !canKey) return null;
    return (
        <Button type="button" variant="link" size="sm" className="igr:h-auto igr:px-0" onClick={() => onChange(!withKey)}>
            {t(withKey ? 'agentApps.add.withMyAccount' : 'agentApps.fields.haveKey')}
        </Button>
    );
}
