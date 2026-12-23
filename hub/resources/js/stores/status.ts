import { create } from 'zustand';

/** Lo que hay que saber de la app, no de una pantalla (0.84.0). Lo muestra `app/AppNotice.tsx`. */
interface AppStatus {
    /** Sin internet, o el servidor no responde: se sigue intentando solo (`lib/connection.ts`). */
    offline: boolean;
    /** Falta un archivo de la versión con la que se abrió esta pestaña y hay algo sin guardar (`lib/deployRecovery.ts`). */
    outdated: boolean;
}

export const useStatus = create<AppStatus>()(() => ({ offline: false, outdated: false }));
