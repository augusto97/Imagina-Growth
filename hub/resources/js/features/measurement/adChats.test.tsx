import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import {
    cleanup,
    fireEvent,
    render,
    renderHook,
    screen,
    waitFor,
} from "@testing-library/react";
import type { ReactNode } from "react";
import { MemoryRouter } from "react-router";
import { afterEach, describe, expect, it, vi } from "vitest";
import type { Workspace } from "@/api/types";
import { TooltipProvider } from "@/components/ui/tooltip";
import { WorkspaceContext } from "@/hooks/useWorkspace";
import texts from "@/locales/es-CO/measurement.json";
import {
    adChatsEmpty,
    hasAdChats,
    periodDates,
    returnTimes,
    returnTone,
    visibleAds,
} from "./adChats";
import { AdChatsTab } from "./AdChatsTab";
import { api } from "@/lib/api";
import {
    type AdChatsCampaign,
    type AdChatsResponse,
    measurementKeys,
    useAdChats,
    useSpend,
} from "./api";

/* «Chats y ventas» de Anuncios y conversiones (R4 de la revisión de diciembre, 0.29.0). */

const workspace = {
    id: "ws_1",
    name: "Moda Andina",
    slug: "andina",
    account_id: "acc_1",
    country: "CO",
    timezone: "America/Bogota",
    currency: "COP",
    locale: "es-CO",
    settings: {},
    status: "active",
    role: "owner",
    abilities: ["viewWorkspace", "viewDashboards", "manageWorkspace"],
    requires_two_factor: false,
} as unknown as Workspace;
const me = {
    user: {
        id: "usr_1",
        name: "Dueña",
        email: "d@x.co",
        locale: "es-CO",
        two_factor_enabled: true,
        two_factor_pending: false,
        is_platform_admin: false,
    },
    workspaces: [workspace],
    require_two_factor: false,
};

const sales = (revenue: string, orders: number) => ({ revenue, orders });

const report: AdChatsResponse = {
    currency: "COP",
    from: "2026-11-16",
    to: "2026-12-16",
    window_days: 5,
    has_spend: true,
    missing_rate: false,
    notes: [],
    fx: null,
    totals: {
        spend: "270000.00",
        chats: 4,
        sales: sales("440000.00", 3),
        return: 1.63,
    },
    campaigns: [
        {
            id: "C1",
            name: "Navidad",
            spend: "230000.00",
            chats: 3,
            sales: sales("390000.00", 2),
            return: 1.7,
            ads: [
                {
                    id: "AD1",
                    name: "Video regalo",
                    spend: "150000.00",
                    chats: 2,
                    sales: sales("300000.00", 1),
                    return: 2,
                },
                {
                    id: "AD2",
                    name: null,
                    spend: "80000.00",
                    chats: 1,
                    sales: sales("90000.00", 1),
                    return: 1.13,
                },
            ],
        },
        {
            id: "C2",
            name: null,
            spend: "40000.00",
            chats: 0,
            sales: sales("0.00", 0),
            return: 0,
            ads: [
                {
                    id: null,
                    name: null,
                    spend: "40000.00",
                    chats: 0,
                    sales: sales("0.00", 0),
                    return: 0,
                },
            ],
        },
    ],
    unidentified: { chats: 1, sales: sales("50000.00", 1) },
};

function show(data: AdChatsResponse, node: ReactNode = <AdChatsTab />) {
    const client = new QueryClient({
        defaultOptions: { queries: { retry: false, staleTime: Infinity } },
    });
    client.setQueryData(measurementKeys.adChats("ws_1", 30), data);
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        {node}
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(cleanup);

describe("Chats y ventas: lógica", () => {
    it("arma el periodo desde hoy hacia atrás en la fecha del negocio", () => {
        expect(periodDates(30, "America/Bogota", new Date("2026-12-16T03:30:00Z"))).toEqual({
            from: "2026-11-16",
            to: "2026-12-15",
        });
        expect(periodDates(1, "America/Bogota", new Date("2026-01-01T13:00:00Z"))).toEqual({
            from: "2026-01-01",
            to: "2026-01-01",
        });
    });

    it("dice el retorno como cifra corta y sin gasto no inventa uno", () => {
        expect(returnTimes(1.63)).toBe("1,6");
        expect(returnTimes(2)).toBe("2");
        expect(returnTimes(12.4)).toBe("12");
        expect(returnTimes(null)).toBeNull();
        expect(returnTone(2)).toBe("good");
        expect(returnTone(1)).toBe("even");
        expect(returnTone(0.4)).toBe("low");
        expect(returnTone(null)).toBeNull();
    });

    it("sabe cuándo no hay nada que mostrar", () => {
        expect(adChatsEmpty(report)).toBe(false);
        expect(
            adChatsEmpty({
                totals: {
                    spend: "0.00",
                    chats: 0,
                    sales: sales("0.00", 0),
                    return: null,
                },
                unidentified: { chats: 0, sales: sales("0.00", 0) },
                campaigns: [],
            }),
        ).toBe(true);
        expect(hasAdChats(report)).toBe(true);
        expect(hasAdChats(undefined)).toBe(false);
    });

    it("no repite la fila de un anuncio que es la campaña entera", () => {
        const [first, second] = report.campaigns as [
            AdChatsCampaign,
            AdChatsCampaign,
        ];
        expect(visibleAds(second)).toEqual([]);
        expect(visibleAds(first)).toHaveLength(2);
    });
});

describe("Chats y ventas: pantalla", () => {
    it("muestra el gasto, los chats, las ventas y el retorno por campaña y anuncio, sin jerga", () => {
        show(report);
        expect(
            screen.getByText("Ventas de esos chats", { selector: "th" }),
        ).toBeTruthy();
        expect(screen.getByText("Navidad")).toBeTruthy();
        expect(screen.getByText("Video regalo")).toBeTruthy();
        expect(screen.getByText("Anuncio sin nombre")).toBeTruthy();
        expect(screen.getByText("Campaña sin nombre")).toBeTruthy();
        expect(
            screen.getByText("Chats de anuncios sin identificar"),
        ).toBeTruthy();
        expect(screen.getByText("2 veces")).toBeTruthy();
        expect(screen.getAllByText("1,6 veces").length).toBeGreaterThan(0);
        expect(document.body.textContent).not.toMatch(
            /ROAS|ctwa|click ID|deduplic/i,
        );
    });

    it("con muchas campañas muestra 25 y «Ver más», y dice cuántas quedaron por fuera (0.84.0)", () => {
        const many = Array.from({ length: 30 }, (_, i) => ({
            id: `M${i}`,
            name: `Campaña ${i + 1}`,
            spend: "1000.00",
            chats: 0,
            sales: sales("0.00", 0),
            return: 0,
            ads: [],
        }));
        show({ ...report, campaigns: many, campaigns_total: 34 });
        expect(screen.getByText("Campaña 25")).toBeTruthy();
        expect(screen.queryByText("Campaña 26")).toBeNull();
        fireEvent.click(screen.getByRole("button", { name: /Ver más \(quedan 5 campañas\)/ }));
        expect(screen.getByText("Campaña 30")).toBeTruthy();
        expect(screen.getByText("Estas son las 30 campañas con más ventas, de 34.")).toBeTruthy();
    });

    it("con gasto en dólares cita la tasa de cambio y su fuente (revisión 2026-12)", () => {
        const { unmount } = show(report);
        expect(document.body.textContent).not.toMatch(/tasa de cambio/);
        unmount();

        show({
            ...report,
            fx: {
                currency: "COP",
                fx: { rate: 4000, date: "2026-12-01", source: "open.er-api.com", manual: false, stale: false },
                attribution_url: "https://www.exchangerate-api.com",
            },
        });
        expect(document.body.textContent).toMatch(/Convertido con la tasa de cambio del .+: 1 USD = 4\.000 COP\. Cada monto usa la tasa de su día\./);
        const link = screen.getByRole("link", { name: "Tasas de Exchange Rate API" });
        expect(link.getAttribute("href")).toBe("https://www.exchangerate-api.com");
    });

    it("con el periodo a medias o sin tasa dice qué falta, sin retorno ni un gasto en cero (0.75.0)", () => {
        const { unmount } = show({
            ...report,
            notes: [{ platform: "meta", since: "2026-12-12", until: null, filling: true }],
            totals: { ...report.totals, return: null },
            campaigns: [],
        });
        expect(document.body.textContent).toMatch(/Meta: gasto desde el 12 de diciembre/);
        expect(screen.queryAllByText(/^[\d,]+ veces$/)).toHaveLength(0);
        unmount();

        show({ ...report, missing_rate: true, totals: { ...report.totals, spend: null, return: null }, campaigns: [] });
        expect(document.body.textContent).toMatch(/Falta la tasa de cambio de algunos días para pasar el gasto a COP/);
        expect(document.body.textContent).not.toMatch(/\$\s?0\b/);
    });

    it("sin gasto pide conectar Meta y no inventa el retorno", () => {
        show(
            {
                ...report,
                has_spend: false,
                totals: { ...report.totals, spend: "0.00", return: null },
                campaigns: [],
            },
            <AdChatsTab withoutPlatforms />,
        );
        expect(
            screen.getByText("Conecta Meta para ver el retorno"),
        ).toBeTruthy();
        expect(screen.getAllByText("Conectar Meta").length).toBeGreaterThan(0);
    });

    it("sin chats ni gasto muestra el estado vacío útil", () => {
        show({
            ...report,
            has_spend: false,
            totals: {
                spend: "0.00",
                chats: 0,
                sales: sales("0.00", 0),
                return: null,
            },
            campaigns: [],
            unidentified: { chats: 0, sales: sales("0.00", 0) },
        });
        expect(
            screen.getByText(texts.measurement.adChats.empty.title),
        ).toBeTruthy();
    });

    it("la pantalla de anuncios ya no usa jerga", () => {
        const all = JSON.stringify(texts);
        expect(all).not.toMatch(/deduplica|Datos coincidentes|click ID|ROAS/);
    });
});

describe("Gasto en anuncios y Chats y ventas", () => {
    afterEach(() => vi.restoreAllMocks());

    it("piden los mismos días para «30 días»: el gasto de las dos pestañas es el mismo (0.44.1)", async () => {
        const get = vi.spyOn(api, "get").mockResolvedValue({});
        const client = new QueryClient({
            defaultOptions: { queries: { retry: false } },
        });
        const wrapper = ({ children }: { children: ReactNode }) => (
            <QueryClientProvider client={client}>
                {children}
            </QueryClientProvider>
        );
        renderHook(() => useSpend("ws_1", 30, "America/Bogota"), { wrapper });
        renderHook(() => useAdChats("ws_1", 30, "America/Bogota"), { wrapper });
        await waitFor(() => expect(get).toHaveBeenCalledTimes(2));

        const range = (url: string) =>
            new URL(url, "https://x.test").search
                .replace(/^\?/, "")
                .split("&")
                .filter((p) => /^(from|to)=/.test(p))
                .sort();
        const urlWith = (part: string) =>
            get.mock.calls.map(([u]) => u).find((u) => u.includes(part)) ?? "";
        const [spendUrl, chatsUrl] = [urlWith("/spend"), urlWith("/ad-chats")];
        expect(range(spendUrl)).toEqual(range(chatsUrl));
        const { from, to } = periodDates(30, "America/Bogota");
        expect(range(spendUrl)).toEqual([`from=${from}`, `to=${to}`]);
    });
});
