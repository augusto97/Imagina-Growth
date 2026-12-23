import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { serverText } from './doctor-api';
import { ServerText } from './ServerText';

/* Los comandos de los avisos del servidor, para copiarlos sin el punto final (0.84.0). */

afterEach(cleanup);

describe('serverText', () => {
    it('separa el comando y le quita el punto que cierra la frase', () => {
        expect(serverText('No salen mensajes. En el servidor corre: sudo systemctl restart growth-horizon.')).toEqual({
            lines: ['No salen mensajes. En el servidor corre:'],
            commands: ['sudo systemctl restart growth-horizon'],
        });
        expect(serverText('Llegan tarde. En el servidor corre: sudo systemctl restart "growth-ingest@*".').commands).toEqual(['sudo systemctl restart "growth-ingest@*"']);
    });

    it('dos comandos en el mismo aviso, cada uno con su frase', () => {
        expect(serverText('El panel no abre. En el servidor corre: sudo systemctl restart mariadb. Si no vuelve, revisa que quede espacio en el disco con: df -h.')).toEqual({
            lines: ['El panel no abre. En el servidor corre:', 'Si no vuelve, revisa que quede espacio en el disco con:'],
            commands: ['sudo systemctl restart mariadb', 'df -h'],
        });
    });

    it('uno entre comillas en medio de la frase', () => {
        expect(serverText('Crea a la primera persona en el servidor con «growth-php artisan igr:admin:create correo». Las demás se agregan en Ajustes.')).toEqual({
            lines: ['Crea a la primera persona en el servidor con:', 'Las demás se agregan en Ajustes.'],
            commands: ['growth-php artisan igr:admin:create correo'],
        });
    });

    it('un aviso sin comandos queda igual, también si nombra un servicio', () => {
        const text = 'La búsqueda usa el servicio growth-ml de este servidor. Sube el PDF otra vez.';
        expect(serverText(text)).toEqual({ lines: [text], commands: [] });
    });
});

describe('ServerText', () => {
    it('el comando va aparte con su botón de copiar', () => {
        render(<ServerText text="No salen campañas. En el servidor corre: sudo systemctl restart growth-scheduler." />);
        expect(screen.getByText('No salen campañas. En el servidor corre:')).toBeInTheDocument();
        expect(screen.getByText('sudo systemctl restart growth-scheduler').tagName).toBe('CODE');
        expect(screen.getByRole('button', { name: 'Copiar' })).toBeInTheDocument();
    });
});
