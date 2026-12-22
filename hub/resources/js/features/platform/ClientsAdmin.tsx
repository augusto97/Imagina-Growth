import { Building2, Copy, LifeBuoy, MailPlus, Plus } from "lucide-react";
import { useState, type SyntheticEvent } from "react";
import { useTranslation } from "react-i18next";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { copyText } from "@/components/ui/copy-field";
import { Input, Select } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ErrorState } from "@/components/ui/misc";
import { Skeleton } from "@/components/ui/skeleton";
import { useWorkspace } from "@/hooks/useWorkspace";
import { isApiError } from "@/lib/api";
import { formatDate } from "@/lib/format";
import { toast } from "@/stores/toast";
import {
    COUNTRY_DEFAULTS,
    countryDefaults,
    type ClientDetail,
    type ClientMember,
    type ClientPerson,
    type NewClientInput,
    type PlatformPlan,
    type WorkspaceInput,
    useAddClientWorkspace,
    useClientDetail,
    useCreateClient,
    useInviteToClient,
    useUpdateClient,
} from "./api";
import { AccessProfileField } from "./AccessProfileField";
import {
    type AccessProfile,
    DEFAULT_PROFILE,
    keepProfile,
    profilesFor,
} from "./accessProfiles";
import { MemberProfileControl, RevokeInvitationButton } from "./MemberProfile";
import { ResetTwoFactorButton, ResetTwoFactorForm } from "./ResetTwoFactorForm";
import { MemberRow } from "./ReviewAccess";
import { BillingStateNote, ChangeBillingState } from "./BillingState";
import { InvoiceList } from "./InvoiceList";
import { EnterSupportForm } from "./SupportEntries";
import { ImpersonateButton, ImpersonateForm } from "./ImpersonateForm";
import { canImpersonate } from "./impersonation";

const COUNTRIES = Object.keys(COUNTRY_DEFAULTS);
const CURRENCIES = ["COP", "MXN", "USD", "PEN", "CLP", "ARS", "EUR", "VES"];

function useApiErrors() {
    const { t } = useTranslation();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const onError = (e: unknown) => {
        if (isApiError(e) && Object.keys(e.fieldErrors).length > 0)
            setErrors(e.fieldErrors);
        else
            toast.error(
                t("errors.title"),
                isApiError(e) ? e.message : undefined,
            );
    };
    return { errors, setErrors, onError };
}

function FieldError({ message }: { message?: string }) {
    return message ? (
        <p className="igr:text-xs igr:text-destructive">{message}</p>
    ) : null;
}

/** Campos del espacio de trabajo: al cambiar el país se sugieren su moneda y su zona horaria. */
function WorkspaceFields({
    value,
    onChange,
    errors,
    prefix,
}: {
    value: WorkspaceInput;
    onChange: (v: WorkspaceInput) => void;
    errors: Record<string, string>;
    prefix: string;
}) {
    const { t } = useTranslation();
    const id = (k: string) => `${prefix}-${k}`;
    return (
        <>
            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                <Label htmlFor={id("ws-name")}>
                    {t("platform.clients.workspaceName")}
                </Label>
                <Input
                    id={id("ws-name")}
                    required
                    value={value.name}
                    onChange={(e) =>
                        onChange({ ...value, name: e.target.value })
                    }
                />
                <p className="igr:text-xs igr:text-muted-foreground">
                    {t("platform.clients.workspaceHelp")}
                </p>
                <FieldError message={errors[`${prefix}name`]} />
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={id("country")}>
                    {t("platform.clients.country")}
                </Label>
                <Select
                    id={id("country")}
                    value={value.country}
                    onChange={(e) =>
                        onChange({
                            ...value,
                            country: e.target.value,
                            ...countryDefaults(e.target.value),
                        })
                    }
                >
                    {COUNTRIES.map((c) => (
                        <option key={c} value={c}>
                            {t(`platform.clients.countries.${c}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={id("currency")}>
                    {t("platform.clients.currency")}
                </Label>
                <Select
                    id={id("currency")}
                    value={value.currency}
                    onChange={(e) =>
                        onChange({ ...value, currency: e.target.value })
                    }
                >
                    {CURRENCIES.map((c) => (
                        <option key={c} value={c}>
                            {c}
                        </option>
                    ))}
                </Select>
            </div>
        </>
    );
}

/** Alta de un cliente: empresa, primer espacio, plan e invitación al dueño. */
export function NewClientDialog({
    plans,
    onClose,
    onCreated,
}: {
    plans: PlatformPlan[];
    onClose: () => void;
    onCreated: (id: string, inviteUrl: string) => void;
}) {
    const { t } = useTranslation();
    const create = useCreateClient();
    const { errors, onError } = useApiErrors();
    const [form, setForm] = useState<NewClientInput>({
        name: "",
        type: "direct",
        country: "CO",
        plan_id: null,
        owner_email: "",
        role: DEFAULT_PROFILE,
        workspace: {
            name: "",
            country: "CO",
            currency: "COP",
            timezone: "America/Bogota",
        },
    });
    const [wsTouched, setWsTouched] = useState(false);

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        create.mutate(
            { ...form, country: form.workspace.country },
            {
                onSuccess: (r) => {
                    toast.success(
                        t("platform.clients.created", {
                            email: form.owner_email,
                        }),
                    );
                    onCreated(r.account.id, r.invite_url);
                },
                onError,
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-xl">
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>
                            {t("platform.clients.newTitle")}
                        </DialogTitle>
                        <DialogDescription>
                            {t("platform.clients.newHelp")}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="igr:grid igr:max-h-[65vh] igr:gap-4 igr:overflow-y-auto igr:py-4 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5 igr:sm:col-span-2">
                            <Label htmlFor="client-name">
                                {t("platform.clients.company")}
                            </Label>
                            <Input
                                id="client-name"
                                required
                                value={form.name}
                                placeholder={t(
                                    "platform.clients.companyPlaceholder",
                                )}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        name: e.target.value,
                                        workspace: wsTouched
                                            ? f.workspace
                                            : {
                                                  ...f.workspace,
                                                  name: e.target.value,
                                              },
                                    }))
                                }
                            />
                            <FieldError message={errors.name} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="client-type">
                                {t("platform.clients.type")}
                            </Label>
                            <Select
                                id="client-type"
                                value={form.type}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        type: e.target
                                            .value as NewClientInput["type"],
                                        role: keepProfile(
                                            f.role,
                                            e.target
                                                .value as NewClientInput["type"],
                                        ),
                                    }))
                                }
                            >
                                <option value="direct">
                                    {t("platform.clients.types.direct")}
                                </option>
                                <option value="agency">
                                    {t("platform.clients.types.agency")}
                                </option>
                            </Select>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="client-plan">
                                {t("platform.clients.plan")}
                            </Label>
                            <Select
                                id="client-plan"
                                value={form.plan_id ?? ""}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        plan_id: e.target.value || null,
                                    }))
                                }
                            >
                                <option value="">
                                    {t("platform.clients.trial")}
                                </option>
                                {plans
                                    .filter((p) => !p.archived)
                                    .map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name}
                                        </option>
                                    ))}
                            </Select>
                        </div>
                        <div className="igr:space-y-1.5 igr:sm:col-span-2">
                            <Label htmlFor="client-owner">
                                {t("platform.clients.ownerEmail")}
                            </Label>
                            <Input
                                id="client-owner"
                                type="email"
                                required
                                value={form.owner_email}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        owner_email: e.target.value,
                                    }))
                                }
                            />
                            <p className="igr:text-xs igr:text-muted-foreground">
                                {t("platform.clients.personHelp")}
                            </p>
                            <FieldError message={errors.owner_email} />
                        </div>
                        <div className="igr:sm:col-span-2">
                            <AccessProfileField
                                id="client-role"
                                value={form.role as AccessProfile}
                                options={profilesFor(form.type)}
                                agency={form.type === "agency"}
                                error={errors.role}
                                onChange={(role) =>
                                    setForm((f) => ({ ...f, role }))
                                }
                            />
                        </div>
                        <WorkspaceFields
                            prefix="workspace."
                            value={form.workspace}
                            errors={errors}
                            onChange={(workspace) => {
                                setWsTouched(true);
                                setForm((f) => ({ ...f, workspace }));
                            }}
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button type="submit" loading={create.isPending}>
                            {t("platform.clients.create")}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Ficha del cliente: datos, espacios, personas e invitaciones; agregar espacios e invitar. */
export function ClientDetailDialog({
    id,
    inviteUrl,
    onClose,
}: {
    id: string;
    inviteUrl?: string | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const detail = useClientDetail(id);
    const [mode, setMode] = useState<
        | "view"
        | "edit"
        | "workspace"
        | "invite"
        | "support"
        | "impersonate"
        | "reset"
    >("view");
    // 0.44.0: el negocio al que se va a entrar como soporte.
    const [supportWs, setSupportWs] = useState<{
        id: string;
        name: string;
    } | null>(null);
    // 0.68.0: la persona como quien se va a entrar y el negocio desde el que se entra.
    const [target, setTarget] = useState<{
        member: ClientMember;
        workspace: { id: string; name: string };
    } | null>(null);
    // 0.81.0: a quién se le restablece la verificación en dos pasos.
    const [resetting, setResetting] = useState<ClientPerson | null>(null);
    const [link, setLink] = useState<string | null>(inviteUrl ?? null);
    const done = (url?: string | null) => {
        if (url) setLink(url);
        setMode("view");
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                {detail.isError ? (
                    <ErrorState
                        error={detail.error}
                        onRetry={() => void detail.refetch()}
                    />
                ) : detail.isPending ? (
                    <Skeleton className="igr:h-64" />
                ) : (
                    <>
                        <DialogHeader>
                            <DialogTitle className="igr:flex igr:items-center igr:gap-2">
                                <Building2 className="igr:size-4" />
                                {detail.data.name}
                                <Badge variant="outline">
                                    {t(
                                        `platform.clients.types.${detail.data.type}`,
                                    )}
                                </Badge>
                            </DialogTitle>
                            <DialogDescription>
                                {t("platform.clients.since", {
                                    date: formatDate(detail.data.created_at),
                                })}
                                {detail.data.billing_email
                                    ? ` · ${detail.data.billing_email}`
                                    : ""}
                            </DialogDescription>
                        </DialogHeader>
                        {mode === "edit" ? (
                            <EditClientForm
                                client={detail.data}
                                onDone={() => setMode("view")}
                            />
                        ) : mode === "workspace" ? (
                            <AddWorkspaceForm
                                client={detail.data}
                                onDone={done}
                            />
                        ) : mode === "invite" ? (
                            <InviteForm client={detail.data} onDone={done} />
                        ) : mode === "support" && supportWs !== null ? (
                            <EnterSupportForm
                                workspace={supportWs}
                                onCancel={() => setMode("view")}
                            />
                        ) : mode === "impersonate" && target !== null ? (
                            <ImpersonateForm
                                member={target.member}
                                workspace={target.workspace}
                                onCancel={() => setMode("view")}
                            />
                        ) : mode === "reset" && resetting !== null ? (
                            <ResetTwoFactorForm
                                person={resetting}
                                onClose={() => setMode("view")}
                            />
                        ) : (
                            <>
                                {link && <InviteLink url={link} />}
                                <ClientSummary
                                    client={detail.data}
                                    onSupport={(ws) => {
                                        setSupportWs(ws);
                                        setMode("support");
                                    }}
                                    onImpersonate={(member, workspace) => {
                                        setTarget({ member, workspace });
                                        setMode("impersonate");
                                    }}
                                    onReset={(person) => {
                                        setResetting(person);
                                        setMode("reset");
                                    }}
                                />
                            </>
                        )}
                        {mode === "view" && (
                            <DialogFooter className="igr:flex-wrap igr:gap-2">
                                <Button
                                    variant="outline"
                                    onClick={() => setMode("edit")}
                                >
                                    {t("platform.clients.edit")}
                                </Button>
                                <Button
                                    variant="outline"
                                    onClick={() => setMode("workspace")}
                                >
                                    <Plus />
                                    {t("platform.clients.addWorkspace")}
                                </Button>
                                <Button onClick={() => setMode("invite")}>
                                    <MailPlus />
                                    {t("platform.clients.invite")}
                                </Button>
                            </DialogFooter>
                        )}
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

function ClientSummary({
    client,
    onSupport,
    onImpersonate,
    onReset,
}: {
    client: ClientDetail;
    onSupport: (ws: { id: string; name: string }) => void;
    onImpersonate: (
        member: ClientMember,
        workspace: { id: string; name: string },
    ) => void;
    onReset: (person: ClientPerson) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <div className="igr:max-h-[55vh] igr:space-y-4 igr:overflow-y-auto igr:py-2">
            <section>
                <h4 className="igr:mb-1.5 igr:text-sm igr:font-medium">
                    {t("platform.accounts.status")}
                </h4>
                <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                    <BillingStateNote
                        account={client}
                        locale={workspace.locale}
                    />
                    <ChangeBillingState account={client} />
                </div>
            </section>
            <section>
                <h4 className="igr:mb-1.5 igr:text-sm igr:font-medium">
                    {t("platform.tabs.invoices")}
                </h4>
                <InvoiceList account={client.id} />
            </section>
            {client.account_users.length > 0 && (
                <section>
                    <h4 className="igr:mb-1 igr:text-sm igr:font-medium">
                        {t("platform.clients.accountPeople")}
                    </h4>
                    <ul className="igr:text-sm">
                        {client.account_users.map((u) => (
                            <li key={u.email}>
                                {u.name} ·{" "}
                                <span className="igr:text-muted-foreground">
                                    {u.email}
                                </span>{" "}
                                · {t(`platform.clients.accountRoles.${u.role}`)}
                                {u.can_reset_two_factor && (
                                    <ResetTwoFactorButton
                                        person={u}
                                        onClick={() => onReset(u)}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {client.workspaces.map((ws) => (
                <section
                    key={ws.id}
                    className="igr:rounded-md igr:border igr:p-3"
                >
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <div className="igr:min-w-0">
                            <h4 className="igr:font-medium">{ws.name}</h4>
                            <span className="igr:text-xs igr:text-muted-foreground">
                                {t(`platform.clients.countries.${ws.country}`)}{" "}
                                · {ws.currency} ·{" "}
                                {t("platform.clients.sites", {
                                    count: ws.sites,
                                })}
                            </span>
                        </div>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                onSupport({ id: ws.id, name: ws.name })
                            }
                        >
                            <LifeBuoy aria-hidden />
                            {t("platform.support.enter")}
                        </Button>
                    </div>
                    <ul className="igr:mt-2 igr:space-y-0.5 igr:text-sm">
                        {ws.members.length === 0 &&
                            ws.invitations.length === 0 && (
                                <li className="igr:text-muted-foreground">
                                    {t("platform.clients.nobody")}
                                </li>
                            )}
                        {ws.members.map((m) => (
                            <MemberRow
                                key={m.email}
                                member={m}
                                actions={
                                    <>
                                        <MemberProfileControl
                                            account={client.id}
                                            workspace={ws.id}
                                            member={m}
                                        />
                                        {canImpersonate(m) && (
                                            <ImpersonateButton
                                                member={m}
                                                onClick={() =>
                                                    onImpersonate(m, {
                                                        id: ws.id,
                                                        name: ws.name,
                                                    })
                                                }
                                            />
                                        )}
                                        {m.can_reset_two_factor && (
                                            <ResetTwoFactorButton
                                                person={m}
                                                onClick={() => onReset(m)}
                                            />
                                        )}
                                    </>
                                }
                            />
                        ))}
                        {ws.invitations.map((i) => (
                            <li
                                key={i.email}
                                className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-muted-foreground"
                            >
                                <span>
                                    {i.email} ·{" "}
                                    {t(`platform.clients.roles.${i.role}`)}
                                </span>
                                <Badge variant="warning">
                                    {t("platform.clients.pending")}
                                </Badge>
                                <RevokeInvitationButton
                                    account={client.id}
                                    invitation={i.id}
                                    email={i.email}
                                />
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
        </div>
    );
}

function EditClientForm({
    client,
    onDone,
}: {
    client: ClientDetail;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const update = useUpdateClient();
    const { errors, onError } = useApiErrors();
    const [form, setForm] = useState({
        name: client.name,
        legal_name: client.legal_name ?? "",
        billing_email: client.billing_email ?? "",
        type: client.type,
    });
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        update.mutate(
            {
                id: client.id,
                data: {
                    ...form,
                    legal_name: form.legal_name || null,
                    billing_email: form.billing_email || null,
                },
            },
            {
                onSuccess: () => {
                    toast.success(t("platform.saved"));
                    onDone();
                },
                onError,
            },
        );
    };
    return (
        <form
            onSubmit={submit}
            className="igr:grid igr:gap-4 igr:py-2 igr:sm:grid-cols-2"
        >
            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                <Label htmlFor="edit-name">
                    {t("platform.clients.company")}
                </Label>
                <Input
                    id="edit-name"
                    required
                    value={form.name}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                />
                <FieldError message={errors.name} />
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor="edit-legal">
                    {t("platform.clients.legalName")}
                </Label>
                <Input
                    id="edit-legal"
                    value={form.legal_name}
                    onChange={(e) =>
                        setForm({ ...form, legal_name: e.target.value })
                    }
                />
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor="edit-billing">
                    {t("platform.clients.billingEmail")}
                </Label>
                <Input
                    id="edit-billing"
                    type="email"
                    value={form.billing_email}
                    onChange={(e) =>
                        setForm({ ...form, billing_email: e.target.value })
                    }
                />
                <FieldError message={errors.billing_email} />
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor="edit-type">{t("platform.clients.type")}</Label>
                <Select
                    id="edit-type"
                    value={form.type}
                    onChange={(e) =>
                        setForm({
                            ...form,
                            type: e.target.value as ClientDetail["type"],
                        })
                    }
                >
                    <option value="direct">
                        {t("platform.clients.types.direct")}
                    </option>
                    <option value="agency">
                        {t("platform.clients.types.agency")}
                    </option>
                </Select>
            </div>
            <div className="igr:flex igr:justify-end igr:gap-2 igr:sm:col-span-2">
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => onDone()}
                >
                    {t("common.cancel")}
                </Button>
                <Button type="submit" loading={update.isPending}>
                    {t("platform.clients.save")}
                </Button>
            </div>
        </form>
    );
}

function AddWorkspaceForm({
    client,
    onDone,
}: {
    client: ClientDetail;
    onDone: (inviteUrl?: string | null) => void;
}) {
    const { t } = useTranslation();
    const add = useAddClientWorkspace();
    const { errors, onError } = useApiErrors();
    const [ws, setWs] = useState<WorkspaceInput>({
        name: "",
        country: client.country,
        ...countryDefaults(client.country),
    });
    const [owner, setOwner] = useState("");
    const [role, setRole] = useState<AccessProfile>(DEFAULT_PROFILE);
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        add.mutate(
            {
                id: client.id,
                data: { ...ws, ...(owner ? { owner_email: owner, role } : {}) },
            },
            {
                onSuccess: (r) => {
                    toast.success(t("platform.clients.workspaceAdded"));
                    onDone(r.invite_url);
                },
                onError,
            },
        );
    };
    return (
        <form
            onSubmit={submit}
            className="igr:grid igr:gap-4 igr:py-2 igr:sm:grid-cols-2"
        >
            <WorkspaceFields
                prefix=""
                value={ws}
                onChange={setWs}
                errors={errors}
            />
            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                <Label htmlFor="ws-owner">
                    {t("platform.clients.ownerEmailOptional")}
                </Label>
                <Input
                    id="ws-owner"
                    type="email"
                    value={owner}
                    onChange={(e) => setOwner(e.target.value)}
                />
                <FieldError message={errors.owner_email} />
            </div>
            {owner ? (
                <div className="igr:sm:col-span-2">
                    <AccessProfileField
                        id="ws-role"
                        value={role}
                        error={errors.role}
                        onChange={setRole}
                    />
                </div>
            ) : null}
            <div className="igr:flex igr:justify-end igr:gap-2 igr:sm:col-span-2">
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => onDone()}
                >
                    {t("common.cancel")}
                </Button>
                <Button type="submit" loading={add.isPending}>
                    {t("platform.clients.addWorkspace")}
                </Button>
            </div>
        </form>
    );
}

function InviteForm({
    client,
    onDone,
}: {
    client: ClientDetail;
    onDone: (inviteUrl?: string | null) => void;
}) {
    const { t } = useTranslation();
    const invite = useInviteToClient();
    const { errors, onError } = useApiErrors();
    const [form, setForm] = useState({
        workspace_id: client.workspaces[0]?.id ?? "",
        email: "",
        role: DEFAULT_PROFILE,
        account_owner: false,
    });
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        invite.mutate(
            { id: client.id, ...form },
            {
                onSuccess: (r) => {
                    toast.success(
                        t("platform.clients.invited", { email: form.email }),
                    );
                    onDone(r.invite_url);
                },
                onError,
            },
        );
    };
    return (
        <form
            onSubmit={submit}
            className="igr:grid igr:gap-4 igr:py-2 igr:sm:grid-cols-2"
        >
            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                <Label htmlFor="inv-email">{t("platform.clients.email")}</Label>
                <Input
                    id="inv-email"
                    type="email"
                    required
                    value={form.email}
                    onChange={(e) =>
                        setForm({ ...form, email: e.target.value })
                    }
                />
                <FieldError message={errors.email} />
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor="inv-ws">
                    {t("platform.clients.workspace")}
                </Label>
                <Select
                    id="inv-ws"
                    value={form.workspace_id}
                    onChange={(e) =>
                        setForm({ ...form, workspace_id: e.target.value })
                    }
                >
                    {client.workspaces.map((ws) => (
                        <option key={ws.id} value={ws.id}>
                            {ws.name}
                        </option>
                    ))}
                </Select>
            </div>
            <div className="igr:sm:col-span-2">
                <AccessProfileField
                    id="inv-role"
                    value={form.role}
                    error={errors.role}
                    onChange={(role) => setForm({ ...form, role })}
                />
            </div>
            {client.type === "agency" && (
                <label className="igr:flex igr:items-center igr:gap-2 igr:text-sm igr:sm:col-span-2">
                    <input
                        type="checkbox"
                        checked={form.account_owner}
                        onChange={(e) =>
                            setForm({
                                ...form,
                                account_owner: e.target.checked,
                            })
                        }
                    />
                    {t("platform.clients.accountOwner")}
                </label>
            )}
            <div className="igr:flex igr:justify-end igr:gap-2 igr:sm:col-span-2">
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => onDone()}
                >
                    {t("common.cancel")}
                </Button>
                <Button type="submit" loading={invite.isPending}>
                    {t("platform.clients.sendInvite")}
                </Button>
            </div>
        </form>
    );
}

/** Enlace de la invitación recién creada: se puede copiar y enviar por WhatsApp si el correo no llega. */
export function InviteLink({ url }: { url: string }) {
    const { t } = useTranslation();
    const copy = () =>
        void copyText(url).then(
            (ok) => ok && toast.success(t("common.copied")),
        );
    return (
        <div className="igr:space-y-2 igr:rounded-md igr:border igr:border-primary/30 igr:bg-primary/5 igr:p-3">
            <p className="igr:text-sm igr:font-medium">
                {t("platform.clients.inviteLinkTitle")}
            </p>
            <p className="igr:text-xs igr:text-muted-foreground">
                {t("platform.clients.inviteLinkHelp")}
            </p>
            <div className="igr:flex igr:gap-2">
                <Input
                    readOnly
                    value={url}
                    aria-label={t("platform.clients.inviteLinkTitle")}
                    onFocus={(e) => e.currentTarget.select()}
                    className="igr:font-mono igr:text-xs"
                />
                <Button type="button" variant="outline" onClick={copy}>
                    <Copy />
                    {t("common.copy")}
                </Button>
            </div>
        </div>
    );
}
