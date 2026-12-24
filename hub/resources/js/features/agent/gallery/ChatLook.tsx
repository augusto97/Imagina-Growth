import type { ReactNode } from 'react';

/** Un pedazo de chat de ejemplo (0.90.0): lo que escribe el cliente y lo que contesta el agente, con las burbujas del estudio. */
export function ChatLook({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div role="group" aria-label={label} className="igr:space-y-2 igr:rounded-xl igr:bg-muted/50 igr:p-3">
            {children}
        </div>
    );
}

export function CustomerSays({ children }: { children: ReactNode }) {
    return (
        <div className="igr:flex">
            <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:text-support igr:break-words igr:shadow-xs">{children}</p>
        </div>
    );
}

export function AgentSays({ children }: { children: ReactNode }) {
    return (
        <div className="igr:flex igr:justify-end">
            <div className="igr:max-w-[85%] igr:min-w-0 igr:rounded-2xl igr:rounded-br-md igr:border igr:border-ai-line igr:bg-ai-soft igr:px-3 igr:py-2 igr:text-support igr:break-words igr:whitespace-pre-line igr:shadow-xs">{children}</div>
        </div>
    );
}
