import { type ReactNode, useState } from "react";
import { useTranslation } from "react-i18next";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { isApiError } from "@/lib/api";
import { formatDate } from "@/lib/format";
import { toast } from "@/stores/toast";
import { REVIEW_DAYS, type ClientMember, useReviewAccess } from "./api";

/**
 * Una persona del espacio con «Cuenta para revisor» (0.44.1): la deja entrar sin la verificación en dos pasos unos
 * días, para que el revisor de Meta o Google pruebe la app. Nunca se ofrece a quien administra la plataforma.
 */
export function MemberRow({
    member,
    actions,
}: {
    member: ClientMember;
    /** 0.67.1: cambiar el perfil o sacar a la persona; sin esto, se muestra el perfil como texto. */
    actions?: ReactNode;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [days, setDays] = useState<number>(REVIEW_DAYS[1]);
    const review = useReviewAccess();
    const save = (value: number | null) =>
        review.mutate(
            { user: member.id, days: value },
            {
                onSuccess: (r) => {
                    setOpen(false);
                    toast.success(
                        value === null
                            ? t("platform.clients.review.removed", {
                                  name: member.name,
                              })
                            : t("platform.clients.review.granted", {
                                  name: member.name,
                                  date: formatDate(r.user.review_until),
                              }),
                    );
                },
                onError: (e) =>
                    toast.error(
                        t("errors.title"),
                        isApiError(e) ? e.message : undefined,
                    ),
            },
        );
    return (
        <li>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                <span>
                    {member.name} ·{" "}
                    <span className="igr:text-muted-foreground">
                        {member.email}
                    </span>{" "}
                    {actions ? null : (
                        <> · {t(`platform.clients.roles.${member.role}`)}</>
                    )}
                </span>
                {actions}
                {member.review_until && (
                    <Badge variant="warning">
                        {t("platform.clients.review.badge", {
                            date: formatDate(member.review_until),
                        })}
                    </Badge>
                )}
                {member.can_review &&
                    (member.review_until ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            loading={review.isPending}
                            onClick={() => save(null)}
                        >
                            {t("platform.clients.review.remove")}
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            variant="ghost"
                            aria-expanded={open}
                            onClick={() => setOpen((v) => !v)}
                        >
                            {t("platform.clients.review.open")}
                        </Button>
                    ))}
            </div>
            {open && !member.review_until && (
                <div className="igr:mt-2 igr:space-y-2 igr:rounded-md igr:bg-muted igr:p-3">
                    <p className="igr:font-medium">
                        {t("platform.clients.review.title")}
                    </p>
                    <p className="igr:text-xs igr:text-muted-foreground">
                        {t("platform.clients.review.help", {
                            name: member.name,
                        })}
                    </p>
                    <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-2">
                        <div className="igr:space-y-1">
                            <Label htmlFor={`review-days-${member.id}`}>
                                {t("platform.clients.review.days")}
                            </Label>
                            <Select
                                id={`review-days-${member.id}`}
                                value={String(days)}
                                onChange={(e) =>
                                    setDays(Number(e.target.value))
                                }
                            >
                                {REVIEW_DAYS.map((d) => (
                                    <option key={d} value={d}>
                                        {t(
                                            "platform.clients.review.daysOption",
                                            { count: d },
                                        )}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <Button
                            size="sm"
                            loading={review.isPending}
                            onClick={() => save(days)}
                        >
                            {t("platform.clients.review.grant")}
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setOpen(false)}
                        >
                            {t("common.cancel")}
                        </Button>
                    </div>
                </div>
            )}
        </li>
    );
}
