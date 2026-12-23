import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';

/* Diagnóstico de la instalación (igr:doctor). Ruta en hub/routes/platform.php. */

export type DoctorStatus = 'ok' | 'info' | 'warning' | 'error';

export interface DoctorCheck {
    key: string;
    group: string;
    status: DoctorStatus;
    title: string;
    detail: string;
    items: string[];
    /** Dónde se arregla en Plataforma, como consulta de la pantalla (`pestana=ajustes&seccion=mail`). */
    link: string | null;
}

/** Los parámetros de Plataforma que abren dónde se arregla un punto (solo `pestana` y `seccion`), o null. */
export function doctorLinkParams(link: string | null | undefined, current: URLSearchParams): URLSearchParams | null {
    if (!link) return null;
    const target = new URLSearchParams(link);
    const tab = target.get('pestana');
    if (!tab) return null;
    const next = new URLSearchParams(current);
    next.set('pestana', tab);
    const section = target.get('seccion');
    if (section) next.set('seccion', section);
    else next.delete('seccion');
    return next;
}

/** Algo que está fallando ahora (0.84.0, `PlatformIssues`): del servidor o de un cliente (`workspace`, con su cuenta). */
export interface PlatformIssue {
    key: string;
    kind: 'server' | 'task' | 'channel' | 'connection' | 'ai';
    title: string;
    detail: string;
    workspace: { id: string; name: string; account: string } | null;
    since: string | null;
    link: string | null;
}

export interface DoctorReport {
    status: DoctorStatus;
    issues?: PlatformIssue[];
    groups: { key: string; name: string; checks: DoctorCheck[] }[];
    counts: Partial<Record<DoctorStatus, number>>;
    checked_at: string;
}

export function usePlatformDoctor(enabled = true) {
    return useQuery({ queryKey: ['platform', 'doctor'], queryFn: () => api.get<DoctorReport>('/api/platform/doctor'), enabled });
}

/** Un comando dentro de un aviso: `sudo …`, `growth-php …` o `df …`, hasta el punto, la coma o las comillas que lo cierran. */
const COMMAND = /«?((?:\bsudo|\bgrowth-php|\bdf) (?:(?![.,;](?:\s|$)|»)[^\n])+)»?[.,;]?/gu;

/**
 * Separa los comandos de un aviso del servidor («En el servidor corre: sudo systemctl restart mariadb. Si no vuelve…»): cada renglón
 * es el texto que va antes de su comando, y el último puede no tener. El texto llega entero porque también va por correo.
 */
export function serverText(text: string): { lines: string[]; commands: string[] } {
    const lines: string[] = [];
    const commands: string[] = [];
    let from = 0;
    for (const match of text.matchAll(COMMAND)) {
        const before = text.slice(from, match.index).trim();
        lines.push(before === '' || before.endsWith(':') ? before : `${before}:`);
        commands.push((match[1] ?? '').trim());
        from = match.index + match[0].length;
    }
    const rest = text.slice(from).trim();
    if (rest !== '' || lines.length === 0) lines.push(rest);
    return { lines, commands };
}

/** Primero lo que hay que arreglar: error, luego lo que falta, las notas y al final lo que está bien. */
export function sortChecks(checks: DoctorCheck[]): DoctorCheck[] {
    const order: Record<DoctorStatus, number> = { error: 0, warning: 1, info: 2, ok: 3 };
    return [...checks].sort((a, b) => order[a.status] - order[b.status]);
}

export function statusTone(status: DoctorStatus): 'success' | 'warning' | 'destructive' | 'muted' {
    return status === 'ok' ? 'success' : status === 'warning' ? 'warning' : status === 'error' ? 'destructive' : 'muted';
}
