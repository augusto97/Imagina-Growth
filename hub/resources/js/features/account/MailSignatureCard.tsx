import { useQuery, useQueryClient } from '@tanstack/react-query';
import { PenLine } from 'lucide-react';
import { type SyntheticEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router';
import type { Me } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { ErrorState } from '@/components/ui/misc';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { fetchMailSignature, type MailSignature, saveMailSignature } from './api';
import { Field, Section, useSubmit } from './parts';

const KEY = ['me', 'mail-signature'] as const;

/**
 * La firma de los correos que se responden en los chats (0.96.0, docs/diseno/correo-que-entra.md §4). Sale sola con el nombre de la persona y el
 * del negocio donde responde: aquí se cambia o se quita. `/cuenta#firma` llega directo.
 */
export function MailSignatureCard({ me }: { me: Me }) {
    const { t } = useTranslation();
    const signature = useQuery({ queryKey: KEY, queryFn: ({ signal }) => fetchMailSignature(signal) });
    const card = useRef<HTMLDivElement>(null);
    const asked = useLocation().hash === '#firma';
    const ready = signature.data !== undefined;
    useEffect(() => {
        if (asked && ready) card.current?.scrollIntoView({ block: 'start' });
    }, [asked, ready]);
    return (
        <div ref={card} id="firma" className="igr:scroll-mt-20">
            <Section icon={PenLine} title={t('account.signature.title')} description={t('account.signature.help')}>
                {blockedByError(signature) ? <ErrorState error={signature.error} onRetry={() => void signature.refetch()} /> : signature.data ? <SignatureForm me={me} saved={signature.data} /> : <Skeleton className="igr:h-40" />}
            </Section>
        </div>
    );
}

function SignatureForm({ me, saved }: { me: Me; saved: MailSignature }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const [now, setNow] = useState(saved);
    const { errors, busy, run } = useSubmit(['name', 'role', 'phone']);
    const change = (over: Partial<MailSignature>) => setNow((s) => ({ ...s, ...over }));
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        void run(async () => {
            const next = await saveMailSignature(now);
            qc.setQueryData(KEY, next);
            setNow(next);
            toast.success(t('account.signature.saved'));
        });
    };
    const same = now.off === saved.off && now.name.trim() === saved.name && now.role.trim() === saved.role && now.phone.trim() === saved.phone;
    // Como sale: el nombre, el cargo con el negocio donde responde y el teléfono (`MailSignatures::person`).
    const business = me.workspaces.length === 1 ? (me.workspaces[0]?.name ?? '') : t('account.signature.business');
    const lines = [now.name.trim() || me.user.name, [now.role.trim(), business].filter((x) => x !== '').join(' · '), now.phone.trim()].filter((x) => x !== '');
    return (
        <form className="igr:space-y-3" onSubmit={submit} noValidate>
            <div className="igr:flex igr:items-center igr:gap-2">
                <Switch id="account-signature-on" checked={!now.off} onCheckedChange={(on) => change({ off: !on })} />
                <label htmlFor="account-signature-on" className="igr:text-support igr:font-medium">
                    {t('account.signature.on')}
                </label>
            </div>
            {now.off ? null : (
                <>
                    <Field id="account-signature-name" label={t('account.signature.name')} maxLength={80} placeholder={me.user.name} value={now.name} onChange={(e) => change({ name: e.target.value })} error={errors.name} />
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <Field id="account-signature-role" label={t('account.signature.role')} maxLength={80} placeholder={t('account.signature.rolePlaceholder')} value={now.role} onChange={(e) => change({ role: e.target.value })} error={errors.role} />
                        <Field id="account-signature-phone" type="tel" label={t('account.signature.phone')} maxLength={40} value={now.phone} onChange={(e) => change({ phone: e.target.value })} error={errors.phone} />
                    </div>
                    <div className="igr:rounded-xl igr:bg-muted/60 igr:p-3">
                        <p className="igr:text-caption igr:text-muted-foreground">{t('account.signature.preview')}</p>
                        <p className="igr:mt-1 igr:text-support igr:break-words igr:whitespace-pre-wrap">{lines.join('\n')}</p>
                    </div>
                </>
            )}
            <Button type="submit" loading={busy} disabled={same}>
                {t('account.signature.submit')}
            </Button>
        </form>
    );
}
