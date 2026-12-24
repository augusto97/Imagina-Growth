import '@testing-library/jest-dom/vitest';
import { configure } from '@testing-library/react';
import { loadAllTexts } from '@/lib/i18n';

// Lo que se espera a que aparezca: un segundo no alcanza cuando la máquina está ocupada y la pantalla se carga aparte.
configure({ asyncUtilTimeout: 5000 });

// En la app cada pantalla trae sus textos (lib/i18n.ts, withTexts); en las pruebas se cargan todos de una vez.
await loadAllTexts();

// Un envío de la bandeja espera 5 segundos para poder deshacerlo (0.88.0). Aquí sale de una vez, como con «No esperar»: las pruebas de
// cada función no hablan de la espera. Las suyas (`held.ui.test.tsx`) la ponen con `useChatPrefs.setState({ undoSeconds: 5 })`. Las que
// corren sin navegador (`@vitest-environment node`) no tienen dónde guardarla.
if (typeof window !== 'undefined') window.localStorage.setItem('igr-inbox-prefs', JSON.stringify({ state: { undoSeconds: 0 }, version: 2 }));
