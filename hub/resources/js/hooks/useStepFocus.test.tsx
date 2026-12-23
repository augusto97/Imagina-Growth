import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import { useStepFocus } from './useStepFocus';

afterEach(cleanup);

const STEPS = ['quien', 'mensaje', 'cuando', 'listo'] as const;

function Wizard() {
    const [at, setAt] = useState(0);
    const step = STEPS[at] ?? 'listo';
    const box = useStepFocus(step);
    return (
        <div data-testid="page" style={{ overflowY: 'auto' }}>
            <h1>Nueva campaña</h1>
            <div ref={box}>
                {step === 'quien' ? <h2>A quién le escribes</h2> : null}
                {step === 'mensaje' ? (
                    <>
                        <h2>El mensaje</h2>
                        <input aria-label="Texto" autoFocus />
                    </>
                ) : null}
                {step === 'cuando' ? <h2>Cuándo sale</h2> : null}
                {step === 'listo' ? (
                    <>
                        <p data-step-title>Tu campaña quedó programada.</p>
                        <h2>Qué sigue</h2>
                    </>
                ) : null}
                <button type="button" onClick={() => setAt((n) => n + 1)}>
                    Continuar
                </button>
            </div>
        </div>
    );
}

describe('pasar de paso', () => {
    it('el foco va al título del paso nuevo, desde arriba, aunque «Continuar» siga ahí; el primero no lo mueve', async () => {
        const user = userEvent.setup();
        render(<Wizard />);
        expect(document.body).toHaveFocus();
        const page = screen.getByTestId('page');
        const next = screen.getByRole('button', { name: 'Continuar' });

        // Un paso que ya puso el foco en un campo lo conserva.
        await user.click(next);
        expect(screen.getByLabelText('Texto')).toHaveFocus();

        page.scrollTop = 480;
        await user.click(next);
        expect(screen.getByRole('heading', { name: 'Cuándo sale' })).toHaveFocus();
        expect(page.scrollTop).toBe(0);

        // Sin título propio, la frase que lo explica.
        await user.click(next);
        expect(screen.getByText('Tu campaña quedó programada.')).toHaveFocus();
    });
});

it('los asistentes por pasos del panel lo usan', () => {
    const files = import.meta.glob<string>(['/resources/js/features/**/*.tsx', '!**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });
    // Los que guardan el paso en un estado propio (`const [step, setStep] = useState`) y avanzan con «Continuar».
    const wizards = Object.keys(files).filter((file) => /const \[step, setStep\] = useState/.test(files[file] ?? ''));
    const without = wizards.filter((file) => !/useStepFocus[<(]/.test(files[file] ?? '')).map((file) => file.replace('/resources/js/features/', ''));
    expect(without.sort()).toEqual(NOT_WIZARDS);
});

/** En la vista previa de la página de reservas es lo que se muestra, y en el paquete vendido, el diálogo que está abierto (él lleva el foco). */
const NOT_WIZARDS = ['agenda/PageTab.tsx', 'packages/PurchasePanel.tsx'];
