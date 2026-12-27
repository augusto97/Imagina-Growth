/*
 * El marco no ejecuta nada: sin `allow-scripts`, `allow-forms` ni `allow-same-origin`, lo de adentro no tiene la sesión ni ve el panel.
 * Los dos permisos que lleva son solo para que un enlace que la persona toca se abra en otra pestaña.
 */
const SANDBOX = 'allow-popups allow-popups-to-escape-sandbox';

/**
 * La página de un correo, encerrada (0.96.0). Siempre sobre blanco, también en oscuro: así lo pensó quien lo mandó. `color-scheme` evita que
 * el navegador le ponga fondo negro.
 */
export function MailFrame({ title, html }: { title: string; html: string }) {
    return <iframe title={title} sandbox={SANDBOX} referrerPolicy="no-referrer" srcDoc={html} className="igr:h-[52dvh] igr:w-full igr:rounded-xl igr:border igr:bg-white igr:[color-scheme:light]" />;
}
