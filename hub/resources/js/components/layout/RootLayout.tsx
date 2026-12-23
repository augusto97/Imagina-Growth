import { Outlet } from 'react-router';
import { Arrival } from './Arrival';
import { UnsavedHost } from './UnsavedHost';

/** La raíz del enrutador: la pantalla y lo que la acompaña en toda la app, con sesión o sin ella. */
export function RootLayout() {
    return (
        <>
            <Outlet />
            <Arrival />
            <UnsavedHost />
        </>
    );
}
