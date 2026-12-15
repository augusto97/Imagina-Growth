import { BellRing, Check, Lock, Mail, MapPin, Minus, Phone, Plus, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Tooltip } from '@/components/ui/tooltip';
import { browserKey, contactPushOf, platformKey, sourceKey } from '@/features/onsite/push/push';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { regionName } from '@/lib/regions';
import { toast } from '@/stores/toast';
import { useContactAbilities } from '../abilities';
import { type ContactProfile, type ContactServices, useUpdateContact } from '../api';
import type { Business } from '../business';
import { errorMessage } from '../errors';
import { CONSENT_CHANNELS, addTag, rfmTone } from '../labels';
import { TEMPERATURE_TONE } from '../list/ContactRows';
import { RelationshipBadge } from '../RelationshipMenu';
import { currentLead } from './insights';

/**
 * Encabezado del perfil 360 (rediseño v2, Clientes): quién es, cómo escribirle, qué es para el negocio, por qué canales
 * se le puede escribir y sus etiquetas; las acciones a la derecha. Sin cifras (0.27.0, K7): su valor, la próxima compra o
 * cita, el riesgo y cómo llegó los dicen una sola vez los destacados (`HighlightsCard`), al lado o en «Resumen».
 */
export function ProfileHeader({
    profile,
    business,
    services,
    actions,
}: {
    profile: ContactProfile;
    business: Business;
    services: ContactServices | undefined;
    /** Ya no se usa: el encabezado no espera a los datos de servicios para pintar cifras (K7). */
    servicesLoading?: boolean;
    actions?: ReactNode;
}) {
    const { t } = useTranslation();
    const name = profile.name !== '' ? profile.name : t('contacts.noName');
    // El departamento por su nombre, no por su código (CO-DC → Bogotá D.C.), y sin repetir la ciudad.
    const region = regionName(t, profile.region_code);
    const place = [profile.city, region !== profile.city ? region : null].filter(Boolean).join(', ');
    const lead = currentLead(services);

    return (
        <Card className="igr:mb-5 igr:overflow-hidden">
            <div className="igr:flex igr:flex-col igr:gap-4 igr:p-4 igr:sm:p-5 igr:lg:flex-row igr:lg:items-start">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:items-start igr:gap-4">
                    <Avatar name={name} seed={profile.id} size="xl" className="igr:max-sm:size-12 igr:max-sm:text-base" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <h1 className="igr:text-[22px] igr:leading-7 igr:font-semibold igr:tracking-tight igr:break-words igr:sm:text-title">{name}</h1>
                        <p className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3.5 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                            {(
                                [
                                    [Mail, profile.email],
                                    [Phone, profile.phone],
                                    [MapPin, place],
                                ] as const
                            )
                                .filter(([, part]) => part)
                                .map(([Icon, part]) => (
                                    <span key={String(part)} className="igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:break-all igr:tabular-nums">
                                        <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                        {part}
                                    </span>
                                ))}
                            {!profile.pii_visible && (profile.email || profile.phone) ? (
                                <Tooltip content={t('contacts.profile.piiHidden')}>
                                    <span className="igr:inline-flex igr:items-center" tabIndex={0} aria-label={t('contacts.profile.piiHidden')}>
                                        <Lock className="igr:size-3.5" />
                                    </span>
                                </Tooltip>
                            ) : null}
                        </p>
                        <div className="igr:mt-2.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                            <RelationshipBadge value={profile.relationship} />
                            {profile.lifecycle_stage ? <Badge variant="secondary">{t(`stages.${profile.lifecycle_stage}`, { defaultValue: profile.lifecycle_stage })}</Badge> : null}
                            {business.store && profile.rfm ? (
                                <Tooltip content={t('contacts.profile.rfmScores', { r: profile.rfm.r ?? '—', f: profile.rfm.f ?? '—', m: profile.rfm.m ?? '—' })}>
                                    <span tabIndex={0}>
                                        <Badge variant={rfmTone(profile.rfm.segment)}>{t(`contacts.rfm.${profile.rfm.segment}`, { defaultValue: profile.rfm.segment })}</Badge>
                                    </span>
                                </Tooltip>
                            ) : null}
                            {lead && lead.stage_kind === 'open' ? (
                                <>
                                    <Badge variant="outline">{lead.stage_label}</Badge>
                                    <Badge variant={TEMPERATURE_TONE[lead.temperature]}>{t(`contacts.temperature.${lead.temperature}`)}</Badge>
                                </>
                            ) : null}
                        </div>
                    </div>
                </div>
                {actions ? <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:lg:max-w-[50%] igr:lg:justify-end">{actions}</div> : null}
            </div>

            <div className="igr:flex igr:flex-col igr:gap-3 igr:border-t igr:px-4 igr:py-3 igr:sm:px-5 igr:md:flex-row igr:md:items-center igr:md:gap-6">
                <ConsentRow profile={profile} store={business.store} />
                <TagsEditor profile={profile} />
            </div>
        </Card>
    );
}

function ConsentRow({ profile, store }: { profile: ContactProfile; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
            <span className="igr:mr-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('contacts.header.canReceive')}</span>
            {CONSENT_CHANNELS.map((channel) => {
                const consent = profile.consents[`${channel}.marketing`];
                const label = t(`contacts.consentChannels.${channel}`);
                const status = consent?.status === 'granted' ? 'granted' : consent?.status === 'revoked' ? 'revoked' : 'none';
                const Icon = status === 'granted' ? Check : status === 'revoked' ? X : Minus;
                return (
                    <Tooltip
                        key={channel}
                        content={
                            status === 'none'
                                ? t('contacts.consent.none', { channel: label })
                                : t(status === 'granted' ? 'contacts.consent.grantedOn' : 'contacts.consent.revokedOn', {
                                      channel: label,
                                      date: formatDate(consent?.at, workspace.locale, workspace.timezone),
                                  })
                        }
                    >
                        <span tabIndex={0}>
                            <Badge variant={status === 'granted' ? 'success' : 'outline'} className={status === 'revoked' ? 'igr:line-through' : undefined}>
                                <Icon className="igr:size-3" aria-hidden="true" />
                                {label}
                                <span className="igr:sr-only">{t(`contacts.consent.status.${status}`)}</span>
                            </Badge>
                        </span>
                    </Tooltip>
                );
            })}
            <PushBadge profile={profile} store={store} />
        </div>
    );
}

/**
 * «Avisos del navegador» (0.57.0): si aceptó avisos en la tienda y en qué navegadores, en palabras («Chrome en Android,
 * desde el 10 dic. 2026»). Solo en tiendas, o si ya tiene alguno.
 */
function PushBadge({ profile, store }: { profile: ContactProfile; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const push = contactPushOf(profile.push);
    if (!store && push.active === 0) return null;
    const label = t('webPush.contact.label');
    const active = push.active > 0;
    const lines = push.browsers.map((b) => {
        const browser = t('webPush.browserOn', { browser: t(`webPush.browsers.${browserKey(b.browser)}`), platform: t(`webPush.platforms.${platformKey(b.platform)}`) });
        const date = formatDate(b.since, workspace.locale, workspace.timezone);
        const source = sourceKey(b.source);
        return source ? t('webPush.contact.sinceSource', { browser, date, source: t(`webPush.sources.${source}`) }) : t('webPush.contact.since', { browser, date });
    });
    const Icon = active ? BellRing : Minus;

    return (
        <Tooltip
            content={
                active ? (
                    <span className="igr:block igr:space-y-0.5">
                        <span className="igr:block igr:font-medium">{t('webPush.contact.count', { count: push.active })}</span>
                        {lines.map((line, i) => (
                            <span key={i} className="igr:block">
                                {line}
                            </span>
                        ))}
                    </span>
                ) : (
                    t('webPush.contact.none')
                )
            }
        >
            <span tabIndex={0} data-contact-push>
                <Badge variant={active ? 'success' : 'outline'}>
                    <Icon className="igr:size-3" aria-hidden="true" />
                    {label}
                    <span className="igr:sr-only">{active ? `${t('webPush.contact.count', { count: push.active })}: ${lines.join('; ')}` : t('webPush.contact.none')}</span>
                </Badge>
            </span>
        </Tooltip>
    );
}

function TagsEditor({ profile }: { profile: ContactProfile }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useContactAbilities();
    const update = useUpdateContact(workspace.id, profile.id);
    const [adding, setAdding] = useState(false);
    const [value, setValue] = useState('');

    const save = (tags: string[]) => update.mutate({ tags }, { onError: (error) => toast.error(errorMessage(error, t)) });
    const commit = () => {
        const next = addTag(profile.tags, value);
        setValue('');
        setAdding(false);
        if (next.length !== profile.tags.length) {
            save(next);
        }
    };

    if (!can.edit && profile.tags.length === 0) {
        return null;
    }

    return (
        <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-1.5">
            <span className="igr:mr-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('contacts.profile.tags')}</span>
            {profile.tags.map((tag) => (
                <Badge key={tag} variant="outline" className="igr:gap-0.5 igr:pr-1 igr:text-foreground">
                    {tag}
                    {can.edit ? (
                        <button
                            type="button"
                            className="igr:ml-0.5 igr:rounded-full igr:p-0.5 igr:text-muted-foreground igr:outline-none igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                            aria-label={t('contacts.profile.removeTag', { tag })}
                            disabled={update.isPending}
                            onClick={() => save(profile.tags.filter((x) => x !== tag))}
                        >
                            <X className="igr:size-3" />
                        </button>
                    ) : null}
                </Badge>
            ))}
            {profile.tags.length === 0 && !adding ? <span className="igr:text-caption igr:text-muted-foreground">{t('contacts.profile.noTags')}</span> : null}
            {can.edit ? (
                adding ? (
                    <Input
                        autoFocus
                        className="igr:h-7 igr:w-40 igr:text-xs"
                        maxLength={40}
                        aria-label={t('contacts.profile.newTag')}
                        placeholder={t('contacts.profile.newTag')}
                        value={value}
                        onChange={(e) => setValue(e.target.value)}
                        onBlur={commit}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                commit();
                            } else if (e.key === 'Escape') {
                                setValue('');
                                setAdding(false);
                            }
                        }}
                    />
                ) : (
                    <Button variant="ghost" size="sm" className="igr:h-7 igr:px-1.5 igr:text-xs" onClick={() => setAdding(true)}>
                        <Plus />
                        {t('contacts.profile.addTag')}
                    </Button>
                )
            ) : null}
        </div>
    );
}
