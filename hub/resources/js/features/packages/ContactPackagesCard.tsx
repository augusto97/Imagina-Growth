import { ChevronRight, ClipboardPen, Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { SideSection } from '@/components/ui/side-section';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useContactPackages } from './api';
import { LazyPurchasePanel, LazySellDialogs } from './LazyPackages';
import { expiryText, leftText, purchaseBadge } from './logic';
import type { PackagePurchase } from './types';

/**
 * Los paquetes de una persona (0.83.0): los que tiene, cuánto le queda y «Vender un paquete» o «Registrar una compra». Va en su perfil, en
 * el lead y al lado del chat. Si el negocio no tiene paquetes y la persona tampoco, no aparece (ni mientras se averigua). `framed` la pone
 * en una tarjeta, como las demás del perfil.
 */
export function ContactPackagesCard({ contact, framed = false }: { contact: { id: string; name: string | null }; framed?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSee = useCan('useLeads');
    const canSell = useCan('useInbox') && canSee;
    const bookings = (workspace.modules ?? null) === null || (workspace.modules ?? []).includes('bookings');
    const packages = useContactPackages(workspace.id, contact.id, canSee && bookings);
    const [selling, setSelling] = useState<'sell' | 'register' | null>(null);
    const [mode, setMode] = useState<'sell' | 'register'>('sell');
    const [openId, setOpenId] = useState<string | null>(null);
    const [all, setAll] = useState(false);
    const data = packages.data;
    if (data === undefined || (data.data.length === 0 && !data.has_packages)) return null;

    // A la vista, los que sirven hoy o esperan el pago; los demás, detrás de un botón. Si no hay de esos, el último.
    const live = data.data.filter((p) => p.status === 'active' || p.status === 'pending');
    const shown = live.length > 0 ? live : data.data.slice(0, 1);
    const rest = data.data.filter((p) => !shown.includes(p));
    const start = (next: 'sell' | 'register') => {
        setMode(next);
        setSelling(next);
    };

    const body = (
        <SideSection title={t('packages.card.title')} data-testid="packages-card">
            {data.data.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('packages.card.empty')}</p> : null}
            {data.data.length > 0 ? (
                <ul className="igr:-mx-2">
                    {[...shown, ...(all ? rest : [])].map((p) => (
                        <li key={p.id}>
                            <PurchaseLine purchase={p} onOpen={() => setOpenId(p.id)} />
                        </li>
                    ))}
                </ul>
            ) : null}
            {rest.length > 0 ? (
                <Button variant="link" size="sm" className="igr:h-8 igr:text-caption igr:pointer-coarse:h-10" aria-expanded={all} onClick={() => setAll(!all)}>
                    {all ? t('packages.card.less') : t('packages.card.more', { count: rest.length })}
                </Button>
            ) : null}
            {canSell && data.has_packages ? (
                <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                    <Button size="sm" variant="outline" className="igr:pointer-coarse:h-10" onClick={() => start('sell')}>
                        <Send aria-hidden />
                        {t('packages.sell')}
                    </Button>
                    <Button size="sm" variant="ghost" className="igr:pointer-coarse:h-10" onClick={() => start('register')}>
                        <ClipboardPen aria-hidden />
                        {t('packages.register')}
                    </Button>
                </div>
            ) : null}
            <LazySellDialogs mode={mode} open={selling !== null} onOpenChange={(o) => !o && setSelling(null)} contact={{ id: contact.id, name: contact.name ?? '', email: null, phone: null }} packageId={null} />
            <LazyPurchasePanel id={openId} onClose={() => setOpenId(null)} />
        </SideSection>
    );
    return framed ? <Card className="igr:p-4 igr:sm:p-5">{body}</Card> : body;
}

/** Una compra: se abre para agendar, ver las sesiones o sumar una. El fondo aparece al pasar el mouse, sin caja. */
function PurchaseLine({ purchase: p, onOpen }: { purchase: PackagePurchase; onOpen: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const badge = purchaseBadge(p);
    return (
        <button
            type="button"
            onClick={onOpen}
            className="igr:flex igr:min-h-11 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
        >
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:font-medium">{p.name}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">{[leftText(p, t), expiryText(p, workspace, t)].filter((x) => x !== null).join(' · ')}</span>
            </span>
            <Badge variant={badge.tone} className="igr:shrink-0">
                {t(`packages.status.${badge.key}`)}
            </Badge>
            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
        </button>
    );
}
