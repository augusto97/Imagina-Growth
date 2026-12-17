import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactNode } from "react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { NewClientDialog as AgencyNewClientDialog } from "@/features/agency/NewClientDialog";
import { api } from "@/lib/api";
import { DEFAULT_PROFILE, keepProfile, profilesFor } from "./accessProfiles";
import { NewClientDialog } from "./ClientsAdmin";
import { MemberProfileControl, RevokeInvitationButton } from "./MemberProfile";

/*
 * 0.67.1: crear un cliente ya no deja a la persona como dueña sin elegirlo. Se elige el perfil (Administrador por
 * defecto), se ve qué puede hacer cada uno y desde la ficha se cambia o se quita.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrap(node: ReactNode) {
    const client = new QueryClient({
        defaultOptions: { queries: { retry: false } },
    });
    return <QueryClientProvider client={client}>{node}</QueryClientProvider>;
}

describe("perfiles de acceso", () => {
    it("por defecto es Administrador y una agencia solo ofrece dueño o administrador", () => {
        expect(DEFAULT_PROFILE).toBe("admin");
        expect(profilesFor("direct")).toEqual([
            "owner",
            "admin",
            "marketing",
            "agent",
            "viewer",
        ]);
        expect(profilesFor("agency")).toEqual(["owner", "admin"]);
        expect(keepProfile("agent", "agency")).toBe("admin");
        expect(keepProfile("owner", "agency")).toBe("owner");
        expect(keepProfile("viewer", "direct")).toBe("viewer");
        expect(keepProfile("superadmin", "direct")).toBe("admin");
    });
});

describe("Nuevo cliente en Plataforma", () => {
    it("deja elegir el perfil, explica qué puede hacer y lo manda al crear", async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, "post").mockResolvedValue({
            account: { id: "acc_1" },
            invite_url: "https://x/invitacion/abc",
        });
        render(
            wrap(
                <NewClientDialog
                    plans={[]}
                    onClose={() => undefined}
                    onCreated={() => undefined}
                />,
            ),
        );

        const profile = screen.getByLabelText("Perfil de acceso");
        expect((profile as HTMLSelectElement).value).toBe("admin");
        expect(screen.getByText(/menos el plan, las facturas/)).toBeTruthy();
        expect(
            screen.getByText(
                "Ningún perfil entra a la Plataforma ni ve a otros clientes.",
            ),
        ).toBeTruthy();

        await user.selectOptions(profile, "agent");
        expect(screen.getByText(/atiende la bandeja/)).toBeTruthy();

        // Una agencia solo entra como dueña o administradora.
        await user.selectOptions(screen.getByLabelText("Tipo"), "agency");
        expect((profile as HTMLSelectElement).value).toBe("admin");
        expect(
            Array.from((profile as HTMLSelectElement).options).map(
                (o) => o.value,
            ),
        ).toEqual(["owner", "admin"]);
        expect(screen.getByText(/queda como equipo/)).toBeTruthy();
        await user.selectOptions(screen.getByLabelText("Tipo"), "direct");
        await user.selectOptions(profile, "viewer");

        await user.type(
            screen.getByLabelText("Nombre de la empresa"),
            "Panadería La Espiga",
        );
        await user.type(
            screen.getByLabelText("Correo de la persona"),
            "maria@laespiga.co",
        );
        await user.click(screen.getByRole("button", { name: "Crear cliente" }));

        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            owner_email: "maria@laespiga.co",
            role: "viewer",
            type: "direct",
        });
    });
});

describe("ficha del cliente", () => {
    it("cambia el perfil de quien quedó como dueño y la saca del negocio con confirmación", async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, "put").mockResolvedValue({ account: {} });
        const del = vi.spyOn(api, "delete").mockResolvedValue({ account: {} });
        render(
            wrap(
                <MemberProfileControl
                    account="acc_1"
                    workspace="ws_1"
                    member={{ id: "usr_1", name: "María", role: "owner" }}
                />,
            ),
        );

        await user.selectOptions(
            screen.getByLabelText("Perfil de María"),
            "admin",
        );
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[0]).toMatch(
            /\/platform\/accounts\/acc_1\/members\/usr_1$/,
        );
        expect(put.mock.calls[0]?.[1]).toEqual({
            workspace_id: "ws_1",
            role: "admin",
        });

        await user.click(
            screen.getByRole("button", {
                name: "Sacar a María de este negocio",
            }),
        );
        expect(del).not.toHaveBeenCalled();
        await user.click(
            screen.getByRole("button", { name: "Sacar del negocio" }),
        );
        await waitFor(() => expect(del).toHaveBeenCalledTimes(1));
        expect(del.mock.calls[0]?.[0]).toMatch(
            /\/platform\/accounts\/acc_1\/members\/usr_1\?workspace_id=ws_1$/,
        );
    });

    it("anula una invitación pendiente", async () => {
        const user = userEvent.setup();
        const del = vi.spyOn(api, "delete").mockResolvedValue({ account: {} });
        render(
            wrap(
                <RevokeInvitationButton
                    account="acc_1"
                    invitation="inv_1"
                    email="pedro@laespiga.co"
                />,
            ),
        );
        await user.click(screen.getByRole("button", { name: "Anular" }));
        await waitFor(() => expect(del).toHaveBeenCalledTimes(1));
        expect(del.mock.calls[0]?.[0]).toMatch(
            /\/platform\/accounts\/acc_1\/invitations\/inv_1$/,
        );
    });
});

describe("cliente nuevo desde la agencia", () => {
    it("con correo pide el perfil (Administrador por defecto) y lo manda", async () => {
        const user = userEvent.setup();
        vi.spyOn(api, "get").mockResolvedValue({ kits: [] });
        const post = vi.spyOn(api, "post").mockResolvedValue({
            workspace_id: "ws_new",
            name: "Café Uno",
            invite_url: null,
            kit: null,
        });
        render(
            wrap(
                <AgencyNewClientDialog
                    ws="ws_agency"
                    accounts={[
                        { id: "acc_1", name: "Agencia", can_manage: true },
                    ]}
                    onClose={() => undefined}
                />,
            ),
        );
        await user.type(screen.getByLabelText("Nombre del negocio"), "Café Uno");
        expect(screen.queryByLabelText("Perfil de acceso")).toBeNull();
        await user.type(
            screen.getByLabelText(/Correo/),
            "uno@cafe.co",
        );
        const profile = screen.getByLabelText("Perfil de acceso");
        expect((profile as HTMLSelectElement).value).toBe("admin");
        await user.selectOptions(profile, "marketing");
        await user.click(screen.getByRole("button", { name: "Crear cliente" }));

        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            invite_email: "uno@cafe.co",
            invite_role: "marketing",
        });
    });
});
