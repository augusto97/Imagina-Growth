import { LoaderCircle, Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useCarry, useShelve } from './api';
import { rolloutPath } from './path';
import type { CarryKind } from './types';

/*
 * «¿La llevas también a los otros 12?» dentro del editor de cada pieza (0.94.0, docs/diseno/para-la-agencia.md §2). Solo lo ve quien es de
 * la agencia, y solo aquí se habla de otros clientes: el equipo del negocio no se entera de que existen.
 */

interface Piece {
    kind: CarryKind;
    id: string;
}

/** La deja en las plantillas de la agencia (como una mejora si ya estaba) y abre a quién llevársela. */
function useCarryPiece(piece: Piece) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const shelve = useShelve(workspace.id);
    // Con la promesa y no con lo que se le pasa a `mutate()`: desde el menú sigue aunque se cierre a la mitad.
    const go = async () => {
        try {
            await navigate(rolloutPath(workspace.id, await shelve.mutateAsync(piece)));
        } catch (e) {
            toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
        }
    };
    return { busy: shelve.isPending, go: () => void go() };
}

/** Una seña corta de cómo quedó guardada: cambia si cambia algo, y con ella se recuerda que ya dijo que no. */
function markOf(saved: unknown): string {
    const text = JSON.stringify(saved ?? null);
    let hash = 5381;
    for (let i = 0; i < text.length; i++) {
        hash = ((hash << 5) + hash) ^ text.charCodeAt(i);
    }
    return `${text.length.toString(36)}-${(hash >>> 0).toString(36)}`;
}

const key = (ws: string, { kind, id }: Piece) => `igr.agency.carry.${ws}.${kind}.${id}`;
/** No volver a preguntar por esta pieza: la que no está en ninguna plantilla se puede llevar siempre desde «Más acciones». */
const NEVER = '*';

function remembered(k: string): string | null {
    try {
        return localStorage.getItem(k);
    } catch {
        return null; // sin almacenamiento, el aviso vuelve al abrir la pieza otra vez
    }
}

/**
 * Sale cuando la pieza tiene algo que su plantilla todavía no, o cuando se acaba de guardar una que no está en ninguna. `saved`: lo que
 * quedó guardado. `busy`: hay cambios sin guardar, y lo que se lleva es lo guardado.
 */
export function CarryNotice({ kind, id, saved, busy = false, strip = false, className }: Piece & { saved: unknown; busy?: boolean; strip?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agency = useCan('viewAgency');
    const mark = markOf(saved);
    const [first] = useState(mark);
    const { data } = useCarry(workspace.id, { workspace: workspace.id, kind, id }, mark, agency);
    const carry = useCarryPiece({ kind, id });
    const [no, setNo] = useState(() => remembered(key(workspace.id, { kind, id })));
    const known = data?.templates[0];
    if (!agency || !data || data.others === 0 || busy || no === mark || (known ? !known.news : mark === first || no === NEVER)) {
        return null;
    }
    const dismiss = () => {
        const said = known ? mark : NEVER;
        setNo(said);
        try {
            localStorage.setItem(key(workspace.id, { kind, id }), said);
        } catch {
            // Sin almacenamiento solo se cierra por ahora.
        }
    };
    return (
        <Callout
            tone="info"
            icon={Send}
            title={t('agencyCarry.title', { count: data.others })}
            className={cn(strip && 'igr:shrink-0 igr:rounded-none igr:border-x-0 igr:border-t-0', className)}
            onDismiss={dismiss}
            action={
                <Button size="sm" variant="outline" loading={carry.busy} onClick={carry.go}>
                    {t('agencyCarry.go')}
                </Button>
            }
        >
            {known ? t('agencyCarry.news', { name: known.name }) : t('agencyCarry.fresh')}
        </Callout>
    );
}

/** «Llevar a mis clientes» en «Más acciones» de una pieza. El menú sigue abierto mientras la guarda: así se ve que está en eso. */
export function CarryItem({ kind, id, disabled = false }: Piece & { disabled?: boolean }) {
    const { t } = useTranslation();
    const agency = useCan('viewAgency');
    const carry = useCarryPiece({ kind, id });
    if (!agency) {
        return null;
    }
    return (
        <DropdownMenuItem
            disabled={disabled || carry.busy}
            onSelect={(e) => {
                e.preventDefault();
                carry.go();
            }}
        >
            {carry.busy ? <LoaderCircle data-spinner className="igr:animate-spin" aria-hidden /> : <Send aria-hidden />}
            {t('agencyCarry.go')}
        </DropdownMenuItem>
    );
}
