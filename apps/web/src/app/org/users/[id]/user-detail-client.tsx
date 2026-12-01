"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { EmptyState } from "@/components/ui/empty-state";
import { toastSuccess, toastError } from "@/lib/toast";
import { AvatarUploader } from "@/components/ui/avatar-uploader";
import { Button } from "@/components/ui/button";
import { DataTable, type DataTableColumn } from "@/components/ui/data-table";
import { LinkButton } from "@/components/ui/link-button";
import { PageHeader } from "@/components/ui/page-header";
import { PageSkeleton } from "@/components/ui/page-skeleton";
import { Panel } from "@/components/ui/panel";
import { api, ensureCsrf, fetchSessionUser } from "@/lib/api";
import { paginationQuery } from "@/lib/pagination";
import { hasPermission, type SessionUser } from "@/lib/session";
import { resolveTenant } from "@/lib/tenant";
import type {
  ChecklistInstance,
  ChecklistPack,
  ChecklistTemplate,
} from "@/app/org/checklists/checklist-types";
import { OrgUserFormWizard } from "../user-form-wizard";
import { languageLabel, type OrgUser } from "../user-types";
import { ConnectChecklistDialog } from "./connect-checklist-dialog";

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

export function OrgUserDetailClient({ orgUserId }: { orgUserId: number }) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const statusOptions = [
    { label: tCommon("notStarted"), value: "not_started" },
    { label: tCommon("inProgress"), value: "in_progress" },
    { label: tCommon("completed"), value: "completed" },
    { label: tCommon("cancelled"), value: "cancelled" },
  ];
  const [session, setSession] = useState<SessionUser | null>(null);
  const [orgUser, setOrgUser] = useState<OrgUser | null>(null);
  const [instances, setInstances] = useState<ChecklistInstance[]>([]);
  const [templates, setTemplates] = useState<ChecklistTemplate[]>([]);
  const [packs, setPacks] = useState<ChecklistPack[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [editOpen, setEditOpen] = useState(false);
  const [connectOpen, setConnectOpen] = useState(false);

  const canManageChecklists = hasPermission(session, "org.checklists.manage");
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

    if (hasPermission(me, "org.checklists.manage")) {
      const [instRes, tplRes, packRes] = await Promise.all([
        api<{ data: ChecklistInstance[] }>(
          `/api/v1/org/checklists/instances?${paginationQuery(1, 100, {
            org_user_id: String(orgUserId),
          })}`,
          { tenant: tenantSlug },
        ),
        api<{ data: ChecklistTemplate[] }>(
          `/api/v1/org/checklists/templates?${paginationQuery(1, 100, { editable_only: 1 })}`,
          { tenant: tenantSlug },
        ),
        api<{ data: ChecklistPack[] }>(
          `/api/v1/org/checklists/packs?${paginationQuery(1, 100)}`,
          { tenant: tenantSlug },
        ),
      ]);
      setInstances(instRes.data ?? []);
      const editable = (tplRes.data ?? []).filter((row) => !row.is_system);
      setTemplates(editable);
      const publishedPacks = (packRes.data ?? []).filter((row) => row.status !== "archived");
      setPacks(publishedPacks);
    } else {
      setInstances([]);
      setTemplates([]);
      setPacks([]);
    }
  }, [orgUserId]);

  useEffect(() => {
    void refresh()
      .catch((err: unknown) => {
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

  const columns: Array<DataTableColumn<ChecklistInstance>> = [
    {
      id: "title",
      header: tCommon("template"),
      accessorKey: "title",
      sticky: true,
      cell: (row) => row.title,
    },
    {
      id: "status",
      header: tCommon("status"),
      filter: "select",
      filterOptions: statusOptions,
      accessorKey: "status",
      cell: (row) => row.status,
    },
    {
      id: "progress",
      header: tCommon("progress"),
      filter: "none",
      enableSorting: false,
      cell: (row) => `${row.progress_pct}%`,
    },
    {
      id: "actions",
      header: tCommon("actions"),
      filter: "none",
      enableSorting: false,
      enableGlobalFilter: false,
      cell: (row) => (
        <LinkButton
          href={`/org/checklists/instances/${row.id}`}
          variant="outline"
          size="compact"
        >
          {tCommon("fillReview")}
        </LinkButton>
      ),
    },
  ];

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
        <dl className="grid gap-2 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("email")}</dt>
            <dd>{orgUser.email}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("titleLabel")}</dt>
            <dd>{fv(orgUser.job_title)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("department")}</dt>
            <dd>{fv(orgUser.department)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("manager")}</dt>
            <dd>{fv(managerLabel)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("hireDate")}</dt>
            <dd>{fv(orgUser.hire_date ? String(orgUser.hire_date).slice(0, 10) : null)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("orgUserNumber")}</dt>
            <dd>{fv(orgUser.org_user_number)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("phone")}</dt>
            <dd>{fv(orgUser.phone)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("location")}</dt>
            <dd>{fv(orgUser.location)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{t("employmentType")}</dt>
            <dd>{fv(orgUser.employment_type)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{t("preferredLanguage")}</dt>
            <dd>{languageLabel(orgUser.preferred_language)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("status")}</dt>
            <dd>{fv(orgUser.status)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("externalId")}</dt>
            <dd>{fv(orgUser.external_id)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{tCommon("risk")}</dt>
            <dd>
              {orgUser.risk_score ?? 0}
              {orgUser.risk_tier ? ` · ${orgUser.risk_tier}` : ""}
              {orgUser.risk_source ? ` (${orgUser.risk_source})` : ""}
            </dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{t("lastTrainingCompleted")}</dt>
            <dd>{fv(orgUser.last_training_completed_at)}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{t("notificationOptOut")}</dt>
            <dd>{fv(Boolean(orgUser.notification_opt_out))}</dd>
          </div>
          <div>
            <dt className="text-[var(--muted-foreground)]">{t("joinedViaUserLink")}</dt>
            <dd>
              {fv(orgUser.joined_via)}
              {orgUser.user_id != null ? ` · ${t("userHash", { id: orgUser.user_id })}` : ""}
            </dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-[var(--muted-foreground)]">{tCommon("groups")}</dt>
            <dd>
              {orgUser.groups?.length
                ? orgUser.groups.map((group) => group.name).join(", ")
                : tCommon("emDash")}
            </dd>
          </div>
        </dl>
      </Panel>

      {canManageChecklists ? (
        <>
          <section className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-xl font-medium text-[var(--foreground)]">{t("connectedChecklists")}</h2>
              <Button type="button" variant="secondary" onClick={() => setConnectOpen(true)}>
                {t("connectChecklist")}
              </Button>
            </div>
            <DataTable
              mode="client"
              caption={t("connectedChecklists")}
              columns={columns}
              rows={instances}
              getRowId={(row) => row.id}
              emptyTitle={t("noChecklistsYet")}
              emptyDescription={t("noChecklistsHint")}
            />
          </section>

          {connectOpen ? (
            <ConnectChecklistDialog
              orgUserId={orgUserId}
              templates={templates}
              packs={packs}
              onClose={() => setConnectOpen(false)}
              onConnected={refresh}
            />
          ) : null}
        </>
      ) : (
        <EmptyState title={t("checklistPermissionNeeded")} />
      )}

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
