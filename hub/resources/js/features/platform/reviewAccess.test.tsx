import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import {
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
} from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { api } from "@/lib/api";
import type { ClientMember } from "./api";
import { MemberRow } from "./ReviewAccess";

/*
 * Cuenta para el revisor de Meta o Google desde Plataforma → Clientes (0.44.1, guia-apps-oauth.md §1.6): unos días sin
 * la verificación en dos pasos, con la fecha a la vista y el botón para volver a pedirla.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const member = (over: Partial<ClientMember> = {}): ClientMember => ({
    id: "usr_1",
    name: "Revisor Meta",
    email: "revisor@ejemplo.com",
    role: "owner",
    review_until: null,
    can_review: true,
    ...over,
});

function renderRow(m: ClientMember) {
    const client = new QueryClient({
        defaultOptions: { queries: { retry: false } },
    });
    render(
        <QueryClientProvider client={client}>
            <ul>
                <MemberRow member={m} />
            </ul>
        </QueryClientProvider>,
    );
}

describe("Cuenta para revisor", () => {
    it("explica para qué es y la da por los días elegidos", async () => {
        const put = vi
            .spyOn(api, "put")
            .mockResolvedValue({
                user: { id: "usr_1", review_until: "2027-01-13T15:00:00Z" },
            });
        renderRow(member());

        fireEvent.click(
            screen.getByRole("button", { name: "Cuenta para revisor" }),
        );
        expect(
            screen.getByText(
                /no puede recibir el código de la verificación en dos pasos/,
            ),
        ).toBeTruthy();
        fireEvent.change(screen.getByLabelText("Durante"), {
            target: { value: "30" },
        });
        fireEvent.click(
            screen.getByRole("button", { name: "Dejar entrar sin 2FA" }),
        );

        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        const [url, body] = put.mock.calls[0] ?? [];
        expect(url).toMatch(/\/platform\/users\/usr_1\/review-access$/);
        expect(body).toEqual({ days: 30 });
    });

    it("con la cuenta vigente muestra hasta cuándo y vuelve a pedir la 2FA", async () => {
        const put = vi
            .spyOn(api, "put")
            .mockResolvedValue({ user: { id: "usr_1", review_until: null } });
        renderRow(member({ review_until: "2027-01-13T15:00:00Z" }));

        expect(screen.getByText(/Revisor sin 2FA hasta el/)).toBeTruthy();
        fireEvent.click(
            screen.getByRole("button", { name: "Volver a pedir la 2FA" }),
        );

        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[1]).toEqual({ days: null });
    });

    it("no se ofrece a quien administra la plataforma", () => {
        renderRow(member({ can_review: false }));

        expect(
            screen.queryByRole("button", { name: "Cuenta para revisor" }),
        ).toBeNull();
        expect(
            screen.queryByRole("button", { name: "Volver a pedir la 2FA" }),
        ).toBeNull();
    });
});
