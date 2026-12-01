"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { toastSuccess, toastError, toastInfo } from "@/lib/toast";
import { useTranslations } from "next-intl";
import { Avatar } from "@/components/ui/avatar";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { DataTable, type DataTableColumn } from "@/components/ui/data-table";
import { LinkButton } from "@/components/ui/link-button";
import { PageHeader } from "@/components/ui/page-header";
import { PageSkeleton } from "@/components/ui/page-skeleton";
import { Select } from "@/components/ui/select";
import { liveStatusLabel, useLiveStatusLabels, useLiveTopic } from "@/hooks/use-live-topic";
import { useDataTableQuery } from "@/hooks/use-data-table-query";
import { useOrgTimezone } from "@/hooks/use-org-timezone";
import { formatDateTimeCompact } from "@/lib/format-datetime";
import { api, apiOptional, ensureCsrf, fetchSessionUser } from "@/lib/api";
import { serializeDataTableQuery } from "@/lib/data-table-query";
import { roleChoicesFor } from "@/lib/org-role-choices";
import { formatRoleLabel } from "@/lib/role-label";
import { orgLiveChannel } from "@/lib/live-topics";
import {
  DEFAULT_PAGE_SIZE,
  emptyMeta,
  paginateLocal,
  parsePaginatedResponse,
  paginationQuery,
  type PageSize,
  type PaginationMeta,
} from "@/lib/pagination";
import { hasAnyPermission, hasPermission, type SessionUser } from "@/lib/session";
import { matchesCells } from "@/lib/table-filter";
import { resolveTenant } from "@/lib/tenant";
import { ImportWizardDialog } from "./import/import-wizard-dialog";
import { SetOrgUserPasswordDialog } from "./set-org-user-password-dialog";
import {
  useOrgUserStatusOptions,
  useEmploymentTypeOptions,
  useRiskTierOptions,
} from "./user-form-steps";
import { OrgUserFormWizard } from "./user-form-wizard";
import { languageLabel, type OrgUser } from "./user-types";

type OrgUsersPayload = {
  data: OrgUser[];
};

type OrgRole = {
  id: number;
  name: string;
};

function formatDateCell(value: string | null | undefined): string {
  if (!value) return "";
  return String(value).slice(0, 10);
}

function managerLabel(orgUser: OrgUser): string {
  if (!orgUser.manager) return "";
  const name = [orgUser.manager.first_name, orgUser.manager.last_name].filter(Boolean).join(" ").trim();
  return name || orgUser.manager.email || "";
}

function groupsLabel(orgUser: OrgUser): string {
  return orgUser.groups?.map((group) => group.name).filter(Boolean).join(", ") ?? "";
}

function orgUserCells(orgUser: OrgUser, timeZone: string): Record<string, string> {
  return {
    email: orgUser.email,
    first_name: orgUser.first_name ?? "",
    last_name: orgUser.last_name ?? "",
    org_user_number: orgUser.org_user_number ?? "",
    job_title: orgUser.job_title ?? "",
    department: orgUser.department ?? "",
    manager: managerLabel(orgUser),
    phone: orgUser.phone ?? "",
    location: orgUser.location ?? "",
    employment_type: orgUser.employment_type ?? "",
    hire_date: formatDateCell(orgUser.hire_date),
    preferred_language: languageLabel(orgUser.preferred_language),
    external_id: orgUser.external_id ?? "",
    status: orgUser.status ?? "",
    risk_score: String(orgUser.risk_score ?? 0),
    risk_tier: orgUser.risk_tier ?? "",
    risk_source: orgUser.risk_source ?? "",
    risk_updated_at: formatDateTimeCompact(orgUser.risk_updated_at, timeZone),
    last_training_completed_at: formatDateTimeCompact(orgUser.last_training_completed_at, timeZone),
    notification_opt_out: orgUser.notification_opt_out ? "yes" : "no",
    joined_via: orgUser.joined_via ?? "",
    user_id: orgUser.user_id != null ? String(orgUser.user_id) : "",
    role: (orgUser.account_roles ?? []).join(" "),
    groups: groupsLabel(orgUser),
  };
}

export function OrgUsersClient() {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const tRoles = useTranslations("org.roles.roleLabels");
  const labelFor = (name: string) => formatRoleLabel(name, tRoles);
  const orgTimeZone = useOrgTimezone();
  const statusOptions = useOrgUserStatusOptions();
  const employmentTypeOptions = useEmploymentTypeOptions();
  const riskTierOptions = useRiskTierOptions();
  const tenant = resolveTenant();
  const channel = tenant ? orgLiveChannel(tenant, "users") : null;
  const [orgUsers, setOrgUsers] = useState<OrgUser[]>([]);
  const [liveOrgUsers, setLiveOrgUsers] = useState<OrgUser[] | null>(null);
  const [orgUsersMeta, setOrgUsersMeta] = useState<PaginationMeta>(emptyMeta());
  const [orgUsersPage, setOrgUsersPage] = useState(1);
  const [orgUsersPerPage, setOrgUsersPerPage] = useState<PageSize>(DEFAULT_PAGE_SIZE);
  const [pendingArchive, setPendingArchive] = useState<OrgUser | null>(null);
  const [pendingDeleteOrgUser, setPendingDeleteOrgUser] = useState<OrgUser | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [importWizardOpen, setImportWizardOpen] = useState(false);
  const [editing, setEditing] = useState<OrgUser | null>(null);
  const [passwordOrgUser, setPasswordOrgUser] = useState<OrgUser | null>(null);
  const [session, setSession] = useState<SessionUser | null>(null);
  const [sessionReady, setSessionReady] = useState(false);
  const [roles, setRoles] = useState<OrgRole[]>([]);
  const [loading, setLoading] = useState(true);
  const tableQuery = useDataTableQuery();
  const filters = useMemo(
    () => serializeDataTableQuery(tableQuery.debounced),
    [tableQuery.debounced],
  );
  const filtersKey = useMemo(() => JSON.stringify(filters), [filters]);
  const filtersKeyRef = useRef(filtersKey);

  const applyLiveSlice = useCallback(
    (
      items: OrgUser[],
      nextPage: number,
      nextPerPage: number,
      q: string,
      columnFilters: Record<string, string>,
    ) => {
      const filtered = items.filter((orgUser) =>
        matchesCells(q, columnFilters, orgUserCells(orgUser, orgTimeZone)),
      );
      const sliced = paginateLocal(filtered, nextPage, nextPerPage);
      setOrgUsers(sliced.data);
      setOrgUsersMeta(sliced.meta);
      setOrgUsersPage(sliced.meta.current_page);
    },
    [orgTimeZone],
  );

  const onPayload = useCallback((payload: OrgUsersPayload) => {
    setLiveOrgUsers(Array.isArray(payload.data) ? payload.data : []);
  }, []);

  const refreshFromApi = useCallback(
    async (nextPage: number, nextPerPage: number, nextFilters: Record<string, string>) => {
      await ensureCsrf();
      const me = await fetchSessionUser();
      if (!me) {
        return;
      }
      const t = resolveTenant();
      const res = await api(`/api/v1/org/users?${paginationQuery(nextPage, nextPerPage, nextFilters)}`, {
        tenant: t,
      });
      const orgUsersParsed = parsePaginatedResponse<OrgUser>(res, nextPerPage);
      setOrgUsers(orgUsersParsed.data);
      setOrgUsersMeta(orgUsersParsed.meta);
      setOrgUsersPage(orgUsersParsed.meta.current_page);
    },
    [],
  );

  const { status, error: liveError } = useLiveTopic<OrgUsersPayload>({
    channel,
    onPayload,
  });

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const me = await fetchSessionUser().catch(() => null);
      if (cancelled) return;
      setSession(me);
      setSessionReady(true);
      if (me && hasPermission(me, "org.users.manage")) {
        const res = await apiOptional<{ data: OrgRole[] }>("/api/v1/org/users/assignable-roles", {
          tenant: resolveTenant(),
        }).catch(() => null);
        if (cancelled || !res) return;
        const parsed = parsePaginatedResponse<OrgRole>(res, 100);
        setRoles(parsed.data.length ? parsed.data : (res.data ?? []));
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (filtersKeyRef.current !== filtersKey) {
      filtersKeyRef.current = filtersKey;
      if (orgUsersPage !== 1) {
        setOrgUsersPage(1);
        return;
      }
    }
    if (liveOrgUsers !== null) {
      applyLiveSlice(
        liveOrgUsers,
        orgUsersPage,
        orgUsersPerPage,
        tableQuery.debounced.q,
        tableQuery.debounced.columnFilters,
      );
      setLoading(false);
      return;
    }
    void refreshFromApi(orgUsersPage, orgUsersPerPage, filters)
      .catch((err: unknown) => {
        toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      })
      .finally(() => setLoading(false));
  }, [
    liveOrgUsers,
    orgUsersPage,
    orgUsersPerPage,
    filters,
    filtersKey,
    applyLiveSlice,
    refreshFromApi,
    tableQuery.debounced,
  ]);

  const liveLabels = useLiveStatusLabels();
  const statusLabel = liveStatusLabel(status, liveLabels);

  const canManageOrgUsers = hasPermission(session, "org.users.manage");
  const canViewOrgUsers = hasAnyPermission(session, ["org.users.view", "org.users.manage"]);
  const canManageUsers = hasPermission(session, "org.users.manage");
  const canGrantOrgAdmin = session?.roles.includes("org_admin") ?? false;
  /** Roles the viewer may assign. Only org admins may grant org_admin; the API enforces the same rule. */
  const roleCatalog = useMemo(
    () => (canGrantOrgAdmin ? roles : roles.filter((role) => role.name !== "org_admin")),
    [roles, canGrantOrgAdmin],
  );

  async function afterMutation(nextPage = orgUsersPage) {
    if (liveOrgUsers === null) {
      await refreshFromApi(nextPage, orgUsersPerPage, filters);
    }
  }

  function openCreateModal() {
    setEditing(null);
    setModalOpen(true);
  }

  function openEditModal(orgUser: OrgUser) {
    setEditing(orgUser);
    setModalOpen(true);
  }

  function closeModal() {
    setModalOpen(false);
    setEditing(null);
  }

  function updateOrgUserAvatar(orgUserId: number, url: string | null) {
    setOrgUsers((rows) =>
      rows.map((row) => (row.id === orgUserId ? { ...row, avatar_url: url } : row)),
    );
    setLiveOrgUsers((rows) =>
      rows
        ? rows.map((row) => (row.id === orgUserId ? { ...row, avatar_url: url } : row))
        : rows,
    );
  }

  async function archiveOrgUser(orgUser: OrgUser) {
    
    try {
      await ensureCsrf();
      await api(`/api/v1/org/users/${orgUser.id}`, {
        method: "PATCH",
        tenant: resolveTenant(),
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ status: "inactive" }),
      });
      toastSuccess(t("orgUserArchived"));
      await afterMutation();
    } catch (err) {
      toastError(err instanceof Error ? err.message : t("archiveFailed"));
      throw err;
    }
  }

  async function reactivateOrgUser(orgUser: OrgUser) {
    
    try {
      await ensureCsrf();
      await api(`/api/v1/org/users/${orgUser.id}`, {
        method: "PATCH",
        tenant: resolveTenant(),
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ status: "active" }),
      });
      toastInfo(t("orgUserReactivated"));
      await afterMutation();
    } catch (err) {
      toastError(err instanceof Error ? err.message : t("reactivateFailed"));
    }
  }

  async function deleteOrgUser(orgUser: OrgUser) {
    
    try {
      await ensureCsrf();
      await api(`/api/v1/org/users/${orgUser.id}`, {
        method: "DELETE",
        tenant: resolveTenant(),
      });
      toastSuccess(t("orgUserDeleted"));
      await afterMutation();
    } catch (err) {
      toastError(err instanceof Error ? err.message : tCommon("deleteFailed"));
      throw err;
    }
  }

  async function syncOrgUserRole(orgUser: OrgUser, nextRole: string) {
    if (orgUser.user_id == null) return;
    try {
      await ensureCsrf();
      await api(`/api/v1/org/users/${orgUser.user_id}/roles`, {
        method: "PUT",
        tenant: resolveTenant(),
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ roles: [nextRole] }),
      });
      toastSuccess(t("rolesUpdated"));
      await afterMutation();
    } catch (err) {
      toastError(err instanceof Error ? err.message : tCommon("updateFailed"));
    }
  }

  const columns: Array<DataTableColumn<OrgUser>> = [
    {
      id: "avatar",
      header: tCommon("photo"),
      filter: "none",
      enableSorting: false,
      sticky: true,
      cell: (orgUser) => (
        <Avatar
          src={orgUser.avatar_url}
          name={[orgUser.first_name, orgUser.last_name].filter(Boolean).join(" ")}
          email={orgUser.email}
          size="sm"
        />
      ),
    },
    {
      id: "email",
      header: tCommon("email"),
      accessorKey: "email",
      cell: (orgUser) => orgUser.email,
    },
    {
      id: "role",
      header: tCommon("role"),
      filter: "select",
      filterOptions: roleCatalog.map((role) => ({ label: labelFor(role.name), value: role.name })),
      filterValue: (orgUser) => (orgUser.account_roles ?? []).join(" "),
      enableSorting: false,
      cell: (orgUser) => {
        if (orgUser.user_id == null) {
          return <span className="text-[var(--muted-foreground)]">{tCommon("emDash")}</span>;
        }
        const choice = roleChoicesFor(orgUser.account_roles ?? [], roleCatalog, t("noRole"), labelFor);
        return (
          <Select
            aria-label={t("roleFor", { email: orgUser.email })}
            value={choice.value}
            disabled={!canManageUsers}
            onChange={(e) => {
              const next = e.target.value;
              if (next === "" || next === choice.value) return;
              void syncOrgUserRole(orgUser, next);
            }}
            onClick={(e) => e.stopPropagation()}
          >
            {choice.options.map((option) => (
              <option key={option.value || "none"} value={option.value}>
                {option.label}
              </option>
            ))}
          </Select>
        );
      },
    },
    {
      id: "first_name",
      header: tCommon("firstName"),
      accessorKey: "first_name",
      cell: (orgUser) => orgUser.first_name || "—",
    },
    {
      id: "last_name",
      header: tCommon("lastName"),
      accessorKey: "last_name",
      cell: (orgUser) => orgUser.last_name || "—",
    },
    {
      id: "org_user_number",
      header: tCommon("orgUserNumber"),
      accessorKey: "org_user_number",
      cell: (orgUser) => orgUser.org_user_number || "—",
    },
    {
      id: "job_title",
      header: tCommon("titleLabel"),
      accessorKey: "job_title",
      cell: (orgUser) => orgUser.job_title || "—",
    },
    {
      id: "department",
      header: tCommon("department"),
      accessorKey: "department",
      cell: (orgUser) => orgUser.department || "—",
    },
    {
      id: "manager",
      header: tCommon("manager"),
      filterValue: (orgUser) => managerLabel(orgUser),
      cell: (orgUser) => managerLabel(orgUser) || "—",
    },
    {
      id: "phone",
      header: tCommon("phone"),
      accessorKey: "phone",
      cell: (orgUser) => orgUser.phone || "—",
    },
    {
      id: "location",
      header: tCommon("location"),
      accessorKey: "location",
      cell: (orgUser) => orgUser.location || "—",
    },
    {
      id: "employment_type",
      header: tCommon("type"),
      filter: "select",
      filterOptions: employmentTypeOptions,
      accessorKey: "employment_type",
      cell: (orgUser) => orgUser.employment_type || "—",
    },
    {
      id: "hire_date",
      header: tCommon("hireDate"),
      filterValue: (orgUser) => formatDateCell(orgUser.hire_date),
      cell: (orgUser) => formatDateCell(orgUser.hire_date) || "—",
    },
    {
      id: "preferred_language",
      header: tCommon("language"),
      accessorKey: "preferred_language",
      cell: (orgUser) => languageLabel(orgUser.preferred_language),
    },
    {
      id: "external_id",
      header: tCommon("externalId"),
      accessorKey: "external_id",
      cell: (orgUser) => orgUser.external_id || "—",
    },
    {
      id: "status",
      header: tCommon("status"),
      filter: "select",
      filterOptions: statusOptions,
      accessorKey: "status",
      cell: (orgUser) => orgUser.status || tCommon("emDash"),
    },
    {
      id: "risk_score",
      header: tCommon("risk"),
      filterValue: (orgUser) => orgUser.risk_score ?? 0,
      cell: (orgUser) => orgUser.risk_score ?? 0,
    },
    {
      id: "risk_tier",
      header: tCommon("riskTier"),
      filter: "select",
      filterOptions: riskTierOptions,
      accessorKey: "risk_tier",
      cell: (orgUser) => orgUser.risk_tier || tCommon("emDash"),
    },
    {
      id: "risk_source",
      header: tCommon("riskSource"),
      accessorKey: "risk_source",
      cell: (orgUser) => orgUser.risk_source || tCommon("emDash"),
    },
    {
      id: "risk_updated_at",
      header: tCommon("riskUpdated"),
      filterValue: (orgUser) => formatDateTimeCompact(orgUser.risk_updated_at, orgTimeZone),
      cell: (orgUser) =>
        formatDateTimeCompact(orgUser.risk_updated_at, orgTimeZone) || tCommon("emDash"),
    },
    {
      id: "last_training_completed_at",
      header: tCommon("lastTraining"),
      filterValue: (orgUser) => formatDateTimeCompact(orgUser.last_training_completed_at, orgTimeZone),
      cell: (orgUser) =>
        formatDateTimeCompact(orgUser.last_training_completed_at, orgTimeZone) || tCommon("emDash"),
    },
    {
      id: "notification_opt_out",
      header: tCommon("optOut"),
      filter: "select",
      filterOptions: [
        { label: tCommon("yes"), value: "yes" },
        { label: tCommon("no"), value: "no" },
      ],
      filterValue: (orgUser) => (orgUser.notification_opt_out ? "yes" : "no"),
      cell: (orgUser) => (orgUser.notification_opt_out ? tCommon("yes") : tCommon("no")),
    },
    {
      id: "joined_via",
      header: tCommon("joinedVia"),
      accessorKey: "joined_via",
      cell: (orgUser) => orgUser.joined_via || tCommon("emDash"),
    },
    {
      id: "user_id",
      header: tCommon("userId"),
      filterValue: (orgUser) => (orgUser.user_id != null ? String(orgUser.user_id) : ""),
      cell: (orgUser) => (orgUser.user_id != null ? orgUser.user_id : tCommon("emDash")),
    },
    {
      id: "groups",
      header: tCommon("groups"),
      filterValue: (orgUser) => groupsLabel(orgUser),
      cell: (orgUser) => groupsLabel(orgUser) || tCommon("emDash"),
    },
    {
      id: "actions",
      header: tCommon("actions"),
      filter: "none",
      enableSorting: false,
      enableGlobalFilter: false,
      cell: (orgUser) => (
        <div className="flex flex-wrap items-center gap-2">
          {canViewOrgUsers ? (
            <LinkButton href={`/org/users/${orgUser.id}`} size="compact" variant="outline">
              {tCommon("openAction")}
            </LinkButton>
          ) : null}
          {canManageOrgUsers ? (
            <>
              <Button
                type="button"
                variant="outline"
                size="compact"
                onClick={() => openEditModal(orgUser)}
              >
                {tCommon("edit")}
              </Button>
              <Button
                type="button"
                variant="outline"
                size="compact"
                onClick={() => setPasswordOrgUser(orgUser)}
              >
                {t("setPassword")}
              </Button>
              {orgUser.status === "inactive" ? (
                <Button
                  type="button"
                  variant="outline"
                  size="compact"
                  onClick={() => void reactivateOrgUser(orgUser)}
                >
                  {tCommon("reactivate")}
                </Button>
              ) : (
                <Button
                  type="button"
                  variant="outline"
                  size="compact"
                  onClick={() => setPendingArchive(orgUser)}
                >
                  {tCommon("archive")}
                </Button>
              )}
              <Button
                type="button"
                variant="outline"
                size="compact"
                onClick={() => setPendingDeleteOrgUser(orgUser)}
              >
                {tCommon("delete")}
              </Button>
            </>
          ) : null}
        </div>
      ),
    },
  ];

  if (loading || !sessionReady) {
    return <PageSkeleton className="max-w-5xl" />;
  }

  return (
    <div className="mx-auto w-full min-w-0 max-w-5xl flex-1 overflow-x-clip px-4 py-8 sm:px-6">
      <PageHeader
        title={t("title")}
        description={statusLabel ?? t("description")}
        actions={
          canManageOrgUsers ? (
            <div className="flex flex-wrap items-center gap-2">
              <Button type="button" variant="secondary" onClick={() => setImportWizardOpen(true)}>
                {t("importOrgUsers")}
              </Button>
              <Button type="button" variant="secondary" onClick={openCreateModal}>
                {t("addOrgUser")}
              </Button>
            </div>
          ) : undefined
        }
      />
      
      
      <section className="mt-10">
        <h2 className="text-xl font-medium text-[var(--foreground)]">{t("title")}</h2>
        <DataTable
          className="mt-4"
          mode="server"
          caption={t("title")}
          columns={columns}
          rows={orgUsers}
          filterState={tableQuery.state}
          onFilterStateChange={tableQuery.setState}
          getRowId={(row) => row.id}
          emptyTitle={t("noOrgUsersYet")}
          emptyDescription={t("noOrgUsersHint")}
          pagination={{
            page: orgUsersPage,
            perPage: orgUsersPerPage,
            total: orgUsersMeta.total,
            onPageChange: setOrgUsersPage,
            onPerPageChange: (size) => {
              setOrgUsersPerPage(size);
              setOrgUsersPage(1);
            },
          }}
        />
      </section>

      <SetOrgUserPasswordDialog
        key={passwordOrgUser?.id ?? "closed"}
        orgUser={passwordOrgUser}
        onClose={() => setPasswordOrgUser(null)}
      />

      {modalOpen ? (
        <OrgUserFormWizard
          orgUser={editing}
          roleOptions={canManageUsers && roleCatalog.length > 0 ? roleCatalog : undefined}
          onClose={closeModal}
          onSaved={async () => {
            setOrgUsersPage(1);
            await afterMutation(1);
          }}
          onAvatarChanged={updateOrgUserAvatar}
        />
      ) : null}

      <ImportWizardDialog
        open={importWizardOpen}
        onOpenChange={setImportWizardOpen}
        onImported={async (summary) => {
          toastInfo(summary);
          setOrgUsersPage(1);
          await afterMutation(1);
        }}
      />

      <ConfirmDialog
        open={pendingArchive !== null}
        onOpenChange={(open) => {
          if (!open) setPendingArchive(null);
        }}
        title={t("archiveOrgUser")}
        description={t("archiveConfirm", { email: pendingArchive?.email ?? "" })}
        confirmLabel={tCommon("archive")}
        onConfirm={async () => {
          if (!pendingArchive) return;
          await archiveOrgUser(pendingArchive);
        }}
      />

      <ConfirmDialog
        open={pendingDeleteOrgUser !== null}
        onOpenChange={(open) => {
          if (!open) setPendingDeleteOrgUser(null);
        }}
        title={t("deleteOrgUser")}
        description={t("deleteConfirm", { email: pendingDeleteOrgUser?.email ?? "" })}
        confirmLabel={tCommon("delete")}
        variant="destructive"
        onConfirm={async () => {
          if (!pendingDeleteOrgUser) return;
          await deleteOrgUser(pendingDeleteOrgUser);
        }}
      />
    </div>
  );
}
