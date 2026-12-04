"use client";

import {
  BellOff,
  Briefcase,
  Calendar,
  CircleDot,
  Fingerprint,
  GraduationCap,
  Hash,
  IdCard,
  Languages,
  Layers,
  Link2,
  Mail,
  MapPin,
  Phone,
  ShieldAlert,
  UserRound,
  UsersRound,
  type LucideIcon,
} from "lucide-react";
import { useTranslations } from "next-intl";
import { useCallback, useEffect, useState, type ReactNode } from "react";
import type {
  ChecklistInstance,
  ChecklistPack,
  ChecklistTemplate,
} from "@/app/org/checklists/checklist-types";
import type { EnrollmentRow } from "@/app/org/training/training-shared";
import { AvatarUploader } from "@/components/ui/avatar-uploader";
import { Button } from "@/components/ui/button";
import { LinkButton } from "@/components/ui/link-button";
import { PageHeader } from "@/components/ui/page-header";
import { PageSkeleton } from "@/components/ui/page-skeleton";
import { Panel } from "@/components/ui/panel";
import { ApiError, api, ensureCsrf, fetchSessionUser } from "@/lib/api";
import { paginationQuery } from "@/lib/pagination";
import { hasAnyPermission, hasPermission, type SessionUser } from "@/lib/session";
import { resolveTenant } from "@/lib/tenant";
import { toastError, toastSuccess } from "@/lib/toast";
import { cn } from "@/lib/utils";
import { OrgUserFormWizard } from "../user-form-wizard";
import { languageLabel, type OrgUser } from "../user-types";
import { UserRelatedSections, type UserCampaign, type UserTicket } from "./user-related-sections";

const TRAINING_PERMISSIONS = ["org.training.view", "org.training.manage"] as const;
const CAMPAIGN_PERMISSIONS = ["org.campaigns.view", "org.campaigns.manage"] as const;
const CHECKLIST_PERMISSIONS = [
  "org.checklists.view",
  "org.checklists.fill",
  "org.checklists.manage",
] as const;

function formatValue(
  value: string | number | boolean | null | undefined,
  yes: string,
  no: string,
  emDash: string,
): string {
  if (value === null || value === undefined || value === "") return emDash;
  if (typeof value === "boolean") return value ? yes : no;
  return String(value);
}

function DetailField({
  icon: Icon,
  label,
  children,
  className,
}: {
  icon: LucideIcon;
  label: string;
  children: ReactNode;
  className?: string;
}) {
  return (
    <div className={cn("flex gap-2.5", className)}>
      <Icon className="mt-0.5 size-4 shrink-0 text-[var(--muted-foreground)]" aria-hidden />
      <div className="min-w-0">
        <dt className="text-[var(--muted-foreground)]">{label}</dt>
        <dd className="break-words">{children}</dd>
      </div>
    </div>
  );
}

export function OrgUserDetailClient({ orgUserId }: { orgUserId: number }) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const [session, setSession] = useState<SessionUser | null>(null);
  const [orgUser, setOrgUser] = useState<OrgUser | null>(null);
  const [enrollments, setEnrollments] = useState<EnrollmentRow[]>([]);
  const [campaigns, setCampaigns] = useState<UserCampaign[]>([]);
  const [tickets, setTickets] = useState<UserTicket[]>([]);
  const [instances, setInstances] = useState<ChecklistInstance[]>([]);
  const [templates, setTemplates] = useState<ChecklistTemplate[]>([]);
  const [packs, setPacks] = useState<ChecklistPack[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [editOpen, setEditOpen] = useState(false);

  const fv = (value: string | number | boolean | null | undefined) =>
    formatValue(value, tCommon("yes"), tCommon("no"), tCommon("emDash"));

  const refresh = useCallback(async () => {
    await ensureCsrf();
    const me = await fetchSessionUser();
    setSession(me);
    if (!me) return;

    const tenantSlug = resolveTenant();
    const orgUserRes = await api<{ data: OrgUser }>(`/api/v1/org/users/${orgUserId}`, {
      tenant: tenantSlug,
    });
    setOrgUser(orgUserRes.data);

    const tasks: Array<Promise<void>> = [];

    if (hasAnyPermission(me, TRAINING_PERMISSIONS)) {
      tasks.push(
        api<{ data: EnrollmentRow[] }>(
          `/api/v1/org/training/enrollments?${paginationQuery(1, 100, {
            org_user_id: String(orgUserId),
          })}`,
          { tenant: tenantSlug },
        ).then((res) => setEnrollments(res.data ?? [])),
      );
    } else {
      setEnrollments([]);
    }

    if (hasAnyPermission(me, CAMPAIGN_PERMISSIONS)) {
      tasks.push(
        api<{ data: UserCampaign[] }>(
          `/api/v1/org/campaigns?${paginationQuery(1, 100, {
            org_user_id: String(orgUserId),
          })}`,
          { tenant: tenantSlug },
        ).then((res) => setCampaigns(res.data ?? [])),
      );
    } else {
      setCampaigns([]);
    }

    if (hasAnyPermission(me, CHECKLIST_PERMISSIONS)) {
      tasks.push(
        api<{ data: ChecklistInstance[] }>(
          `/api/v1/org/checklists/instances?${paginationQuery(1, 100, {
            org_user_id: String(orgUserId),
          })}`,
          { tenant: tenantSlug },
        ).then((res) => setInstances(res.data ?? [])),
      );
    } else {
      setInstances([]);
    }

    if (hasPermission(me, "org.checklists.manage")) {
      tasks.push(
        Promise.all([
          api<{ data: ChecklistTemplate[] }>(
            `/api/v1/org/checklists/templates?${paginationQuery(1, 100, { editable_only: 1 })}`,
            { tenant: tenantSlug },
          ),
          api<{ data: ChecklistPack[] }>(
            `/api/v1/org/checklists/packs?${paginationQuery(1, 100)}`,
            { tenant: tenantSlug },
          ),
        ]).then(([tplRes, packRes]) => {
          setTemplates((tplRes.data ?? []).filter((row) => !row.is_system));
          setPacks((packRes.data ?? []).filter((row) => row.status !== "archived"));
        }),
      );
    } else {
      setTemplates([]);
      setPacks([]);
    }

    if (hasPermission(me, "org.ticketing.tickets")) {
      tasks.push(
        api<{ data: UserTicket[] }>(
          `/api/v1/org/ticketing/tickets?${paginationQuery(1, 100, {
            requester_org_user_id: String(orgUserId),
          })}`,
          { tenant: tenantSlug },
        ).then((res) => setTickets(res.data ?? [])),
      );
    } else {
      setTickets([]);
    }

    await Promise.all(tasks);
  }, [orgUserId]);

  useEffect(() => {
    void refresh()
      .catch((err: unknown) => {
        if (err instanceof ApiError && err.status === 404) {
          return;
        }
        toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      })
      .finally(() => setLoading(false));
  }, [refresh]);

  async function recalculateRisk() {
    setSaving(true);
    try {
      await ensureCsrf();
      const res = await api<{ data: OrgUser }>(`/api/v1/org/users/${orgUserId}/recalculate-risk`, {
        method: "POST",
        tenant: resolveTenant(),
      });
      setOrgUser(res.data);
      toastSuccess(
        t("riskRecalculated", {
          score: res.data.risk_score ?? 0,
          tier: res.data.risk_tier ?? "unknown",
        }),
      );
    } catch (err) {
      toastError(err instanceof Error ? err.message : t("riskRecalcFailed"));
    } finally {
      setSaving(false);
    }
  }

  if (loading) {
    return <PageSkeleton className="max-w-5xl" />;
  }

  if (!orgUser) {
    return (
      <div className="mx-auto w-full max-w-5xl flex-1 space-y-4 px-4 py-8 sm:px-6">
        <PageHeader title={tCommon("user")} description={t("orgUserNotFound")} />

        <LinkButton href="/org/users" variant="secondary">
          {t("backToOrgUsers")}
        </LinkButton>
      </div>
    );
  }

  const displayName = [orgUser.first_name, orgUser.last_name].filter(Boolean).join(" ").trim();
  const managerLabel = orgUser.manager
    ? [orgUser.manager.first_name, orgUser.manager.last_name].filter(Boolean).join(" ").trim() ||
      orgUser.manager.email
    : null;

  return (
    <div className="mx-auto w-full max-w-5xl flex-1 space-y-6 px-4 py-8 sm:px-6">
      <PageHeader
        title={displayName || orgUser.email}
        description={`${orgUser.email}${orgUser.department ? ` · ${orgUser.department}` : ""}${
          orgUser.status ? ` · ${orgUser.status}` : ""
        }`}
        actions={
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" onClick={() => setEditOpen(true)}>
              {tCommon("edit")}
            </Button>
            <Button
              type="button"
              variant="outline"
              disabled={saving}
              onClick={() => void recalculateRisk()}
            >
              {t("recalculateRisk")}
            </Button>
            <LinkButton href="/org/users" variant="secondary">
              {t("orgUsersCaption")}
            </LinkButton>
          </div>
        }
      />

      <Panel className="space-y-2 p-4">
        <h2 className="text-sm font-semibold">{tCommon("details")}</h2>
        <div className="mb-3">
          <AvatarUploader
            name={[orgUser.first_name, orgUser.last_name].filter(Boolean).join(" ")}
            email={orgUser.email}
            avatarUrl={orgUser.avatar_url}
            endpoint={`/api/v1/org/users/${orgUser.id}/avatar`}
            withTenant
            size="md"
            onChanged={(url) => setOrgUser((prev) => (prev ? { ...prev, avatar_url: url } : prev))}
          />
        </div>
        <dl className="grid gap-3 text-sm sm:grid-cols-2">
          <DetailField icon={Mail} label={tCommon("email")}>
            {orgUser.email}
          </DetailField>
          <DetailField icon={Briefcase} label={tCommon("titleLabel")}>
            {fv(orgUser.job_title)}
          </DetailField>
          <DetailField icon={Layers} label={tCommon("department")}>
            {fv(orgUser.department)}
          </DetailField>
          <DetailField icon={UserRound} label={tCommon("manager")}>
            {fv(managerLabel)}
          </DetailField>
          <DetailField icon={Calendar} label={tCommon("hireDate")}>
            {fv(orgUser.hire_date ? String(orgUser.hire_date).slice(0, 10) : null)}
          </DetailField>
          <DetailField icon={Hash} label={tCommon("orgUserNumber")}>
            {fv(orgUser.org_user_number)}
          </DetailField>
          <DetailField icon={Phone} label={tCommon("phone")}>
            {fv(orgUser.phone)}
          </DetailField>
          <DetailField icon={MapPin} label={tCommon("location")}>
            {fv(orgUser.location)}
          </DetailField>
          <DetailField icon={IdCard} label={t("employmentType")}>
            {fv(orgUser.employment_type)}
          </DetailField>
          <DetailField icon={Languages} label={t("preferredLanguage")}>
            {languageLabel(orgUser.preferred_language)}
          </DetailField>
          <DetailField icon={CircleDot} label={tCommon("status")}>
            {fv(orgUser.status)}
          </DetailField>
          <DetailField icon={Fingerprint} label={tCommon("externalId")}>
            {fv(orgUser.external_id)}
          </DetailField>
          <DetailField icon={ShieldAlert} label={tCommon("risk")}>
            {orgUser.risk_score ?? 0}
            {orgUser.risk_tier ? ` · ${orgUser.risk_tier}` : ""}
            {orgUser.risk_source ? ` (${orgUser.risk_source})` : ""}
          </DetailField>
          <DetailField icon={GraduationCap} label={t("lastTrainingCompleted")}>
            {fv(orgUser.last_training_completed_at)}
          </DetailField>
          <DetailField icon={BellOff} label={t("notificationOptOut")}>
            {fv(Boolean(orgUser.notification_opt_out))}
          </DetailField>
          <DetailField icon={Link2} label={t("joinedViaUserLink")}>
            {fv(orgUser.joined_via)}
            {orgUser.user_id != null ? ` · ${t("userHash", { id: orgUser.user_id })}` : ""}
          </DetailField>
          <DetailField icon={UsersRound} label={tCommon("groups")} className="sm:col-span-2">
            {orgUser.groups?.length
              ? orgUser.groups.map((group) => group.name).join(", ")
              : tCommon("emDash")}
          </DetailField>
        </dl>
      </Panel>

      <UserRelatedSections
        orgUserId={orgUserId}
        session={session}
        enrollments={enrollments}
        campaigns={campaigns}
        tickets={tickets}
        instances={instances}
        templates={templates}
        packs={packs}
        onConnected={refresh}
      />

      {editOpen ? (
        <OrgUserFormWizard
          orgUser={orgUser}
          onClose={() => setEditOpen(false)}
          onSaved={(saved) => setOrgUser(saved)}
        />
      ) : null}
    </div>
  );
}
