"use client";

import { FormEvent, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { toastSuccess, toastError } from "@/lib/toast";
import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { DataTable, type DataTableColumn } from "@/components/ui/data-table";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PageHeader } from "@/components/ui/page-header";
import { PageSkeleton } from "@/components/ui/page-skeleton";
import { useDataTableQuery } from "@/hooks/use-data-table-query";
import { liveStatusLabel, useLiveStatusLabels, useLiveTopic } from "@/hooks/use-live-topic";
import { api, ensureCsrf, fetchSessionUser } from "@/lib/api";
import { serializeDataTableQuery } from "@/lib/data-table-query";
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
import { hasPermission, type SessionUser } from "@/lib/session";
import { matchesCells } from "@/lib/table-filter";
import { resolveTenant } from "@/lib/tenant";

type OrgUser = {
  id: number;
  email: string;
  first_name?: string | null;
  last_name?: string | null;
};

type Group = {
  id: number;
  name: string;
  org_users_count?: number;
  org_user_ids?: number[];
};

type GroupsPayload = {
  data: Group[];
};

function toggleId(ids: number[], id: number): number[] {
  return ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id];
}

function orgUserLabel(orgUser: OrgUser): string {
  const name = [orgUser.first_name, orgUser.last_name].filter(Boolean).join(" ").trim();
  return name ? `${name} · ${orgUser.email}` : orgUser.email;
}

function groupCells(group: Group): Record<string, string> {
  return {
    name: group.name,
    org_users_count: String(group.org_users_count ?? group.org_user_ids?.length ?? 0),
  };
}

export function GroupsClient() {
  const t = useTranslations("org.groups");
  const tCommon = useTranslations("common");
  const tenant = resolveTenant();
  const channel = tenant ? orgLiveChannel(tenant, "groups") : null;
  const [groups, setGroups] = useState<Group[]>([]);
  const [liveGroups, setLiveGroups] = useState<Group[] | null>(null);
  const [groupsMeta, setGroupsMeta] = useState<PaginationMeta>(emptyMeta());
  const [groupsPage, setGroupsPage] = useState(1);
  const [groupsPerPage, setGroupsPerPage] = useState<PageSize>(DEFAULT_PAGE_SIZE);
  const [orgUsers, setOrgUsers] = useState<OrgUser[]>([]);
  const [pendingDeleteGroup, setPendingDeleteGroup] = useState<Group | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingGroup, setEditingGroup] = useState<Group | null>(null);
  const [groupName, setGroupName] = useState("");
  const [selectedOrgUserIds, setSelectedOrgUserIds] = useState<number[]>([]);
  const [memberQuery, setMemberQuery] = useState("");
  const [saving, setSaving] = useState(false);
  const [loading, setLoading] = useState(true);
  const [session, setSession] = useState<SessionUser | null>(null);
  const canManageGroups = hasPermission(session, "org.groups.manage");
  const tableQuery = useDataTableQuery();
  const filters = useMemo(
    () => serializeDataTableQuery(tableQuery.debounced),
    [tableQuery.debounced],
  );
  const filtersKey = useMemo(() => JSON.stringify(filters), [filters]);
  const filtersKeyRef = useRef(filtersKey);

  const filteredOrgUsers = useMemo(() => {
    const q = memberQuery.trim().toLowerCase();
    if (!q) return orgUsers;
    return orgUsers.filter((t) => {
      const hay = `${t.first_name ?? ""} ${t.last_name ?? ""} ${t.email}`.toLowerCase();
      return hay.includes(q);
    });
  }, [orgUsers, memberQuery]);

  const applyLiveSlice = useCallback(
    (
      items: Group[],
      nextPage: number,
      nextPerPage: number,
      q: string,
      columnFilters: Record<string, string>,
    ) => {
      const filtered = items.filter((group) => matchesCells(q, columnFilters, groupCells(group)));
      const sliced = paginateLocal(filtered, nextPage, nextPerPage);
      setGroups(sliced.data);
      setGroupsMeta(sliced.meta);
      setGroupsPage(sliced.meta.current_page);
    },
    [],
  );

  const onPayload = useCallback((payload: GroupsPayload) => {
    setLiveGroups(Array.isArray(payload.data) ? payload.data : []);
  }, []);

  const refreshGroupsFromApi = useCallback(
    async (nextPage: number, nextPerPage: number, nextFilters: Record<string, string>) => {
      await ensureCsrf();
      const me = await fetchSessionUser();
      if (!me) {
        return;
      }
      const tenantSlug = resolveTenant();
      const g = await api(`/api/v1/org/groups?${paginationQuery(nextPage, nextPerPage, nextFilters)}`, {
        tenant: tenantSlug,
      });
      const groupsParsed = parsePaginatedResponse<Group>(g, nextPerPage);
      setGroups(groupsParsed.data);
      setGroupsMeta(groupsParsed.meta);
      setGroupsPage(groupsParsed.meta.current_page);
    },
    [],
  );

  const loadOrgUsersForPicker = useCallback(async () => {
    const tenantSlug = resolveTenant();
    const res = await api(`/api/v1/org/users?${paginationQuery(1, 500)}`, {
      tenant: tenantSlug,
    });
    const parsed = parsePaginatedResponse<OrgUser>(res, 500);
    setOrgUsers(parsed.data);
  }, []);

  const { status, error: liveError } = useLiveTopic<GroupsPayload>({
    channel,
    onPayload,
  });

  useEffect(() => {
    void (async () => {
      try {
        await ensureCsrf();
        const me = await fetchSessionUser();
        setSession(me);
        if (!me) return;
        await loadOrgUsersForPicker();
      } catch (err: unknown) {
        toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      }
    })();
  }, [loadOrgUsersForPicker]);

  useEffect(() => {
    if (filtersKeyRef.current !== filtersKey) {
      filtersKeyRef.current = filtersKey;
      if (groupsPage !== 1) {
        setGroupsPage(1);
        return;
      }
    }
    if (liveGroups !== null) {
      applyLiveSlice(
        liveGroups,
        groupsPage,
        groupsPerPage,
        tableQuery.debounced.q,
        tableQuery.debounced.columnFilters,
      );
      setLoading(false);
      return;
    }
    void refreshGroupsFromApi(groupsPage, groupsPerPage, filters)
      .catch((err: unknown) => {
        toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      })
      .finally(() => setLoading(false));
  }, [
    liveGroups,
    groupsPage,
    groupsPerPage,
    filters,
    filtersKey,
    applyLiveSlice,
    refreshGroupsFromApi,
    tableQuery.debounced,
  ]);

  const liveLabels = useLiveStatusLabels();
  const statusLabel = liveStatusLabel(status, liveLabels);

  async function afterMutation(nextPage = groupsPage) {
    if (liveGroups === null) {
      await refreshGroupsFromApi(nextPage, groupsPerPage, filters);
    }
  }

  function openCreateModal() {
    setEditingGroup(null);
    setGroupName("");
    setSelectedOrgUserIds([]);
    setMemberQuery("");
    setModalOpen(true);
  }

  function openEditModal(group: Group) {
    setEditingGroup(group);
    setGroupName(group.name);
    setSelectedOrgUserIds(group.org_user_ids ?? []);
    setMemberQuery("");
    setModalOpen(true);
  }

  function closeModal() {
    if (saving) return;
    setModalOpen(false);
    setEditingGroup(null);
    setGroupName("");
    setSelectedOrgUserIds([]);
    setMemberQuery("");
  }

  async function saveGroup(event: FormEvent) {
    event.preventDefault();
    
    setSaving(true);
    try {
      await ensureCsrf();
      const tenantSlug = resolveTenant();
      const payload = {
        name: groupName.trim(),
        org_user_ids: selectedOrgUserIds,
      };
      if (editingGroup) {
        await api(`/api/v1/org/groups/${editingGroup.id}`, {
          method: "PATCH",
          tenant: tenantSlug,
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        });
        toastSuccess(t("groupUpdated"));
      } else {
        await api("/api/v1/org/groups", {
          method: "POST",
          tenant: tenantSlug,
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        });
        toastSuccess(t("groupCreated"));
        setGroupsPage(1);
      }
      setModalOpen(false);
      setEditingGroup(null);
      setGroupName("");
      setSelectedOrgUserIds([]);
      setMemberQuery("");
      await afterMutation(editingGroup ? groupsPage : 1);
    } catch (err) {
      toastError(err instanceof Error ? err.message : t("groupFailed"));
    } finally {
      setSaving(false);
    }
  }

  async function deleteGroup(group: Group) {
    
    try {
      await ensureCsrf();
      await api(`/api/v1/org/groups/${group.id}`, {
        method: "DELETE",
        tenant: resolveTenant(),
      });
      toastSuccess(t("groupDeleted"));
      await afterMutation();
    } catch (err) {
      toastError(err instanceof Error ? err.message : tCommon("deleteFailed"));
      throw err;
    }
  }

  const columns: Array<DataTableColumn<Group>> = [
    {
      id: "name",
      header: tCommon("name"),
      accessorKey: "name",
      sticky: true,
      cell: (group) => group.name,
    },
    {
      id: "org_users_count",
      header: tCommon("members"),
      filter: "none",
      filterValue: (group) => group.org_users_count ?? group.org_user_ids?.length ?? 0,
      cell: (group) => group.org_users_count ?? group.org_user_ids?.length ?? 0,
    },
    ...(canManageGroups
      ? [
          {
            id: "actions",
            header: tCommon("actions"),
            filter: "none" as const,
            enableSorting: false,
            enableGlobalFilter: false,
            cell: (group: Group) => (
              <div className="flex items-center gap-2">
                <Button
                  type="button"
                  variant="outline"
                  size="compact"
                  onClick={() => openEditModal(group)}
                >
                  {tCommon("edit")}
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="compact"
                  onClick={() => setPendingDeleteGroup(group)}
                >
                  {tCommon("delete")}
                </Button>
              </div>
            ),
          },
        ]
      : []),
  ];

  if (loading) {
    return <PageSkeleton className="max-w-5xl" />;
  }

  return (
    <div className="mx-auto w-full max-w-5xl flex-1 px-4 py-8 sm:px-6">
      <PageHeader
        title={t("title")}
        description={statusLabel ?? t("description")}
        actions={
          canManageGroups ? (
            <Button type="button" onClick={openCreateModal}>
              {t("createGroup")}
            </Button>
          ) : undefined
        }
      />
      
      

      <section className="mt-10">
        <DataTable
          mode="server"
          caption={t("groupsCaption")}
          columns={columns}
          rows={groups}
          filterState={tableQuery.state}
          onFilterStateChange={tableQuery.setState}
          getRowId={(row) => row.id}
          emptyTitle={t("noGroupsYet")}
          emptyDescription={t("noGroupsHint")}
          pagination={{
            page: groupsPage,
            perPage: groupsPerPage,
            total: groupsMeta.total,
            onPageChange: setGroupsPage,
            onPerPageChange: (size) => {
              setGroupsPerPage(size);
              setGroupsPage(1);
            },
          }}
        />
      </section>

      <Dialog
        open={modalOpen}
        onOpenChange={(open) => {
          if (!open) closeModal();
          else setModalOpen(true);
        }}
        title={editingGroup ? t("editGroup") : t("createGroup")}
        description={t("formHint")}
        size="lg"
        className="max-w-2xl"
        dismissible={!saving}
        footer={
          <>
            <Button type="button" variant="outline" onClick={closeModal} disabled={saving}>
              Cancel
            </Button>
            <Button type="submit" form="group-form" disabled={saving || !groupName.trim()}>
              {saving ? tCommon("saving") : editingGroup ? tCommon("saveChanges") : t("createGroup")}
            </Button>
          </>
        }
      >
        <form id="group-form" onSubmit={(e) => void saveGroup(e)} className="space-y-4">
          <div className="space-y-1">
            <Label htmlFor="group-name">Group name</Label>
            <Input
              id="group-name"
              value={groupName}
              onChange={(e) => setGroupName(e.target.value)}
              required
              autoFocus
            />
          </div>
          <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <Label className="text-[var(--muted-foreground)]">Members</Label>
              <button
                type="button"
                className="text-xs text-[var(--muted-foreground)] underline-offset-2 hover:underline"
                onClick={() => {
                  const visibleIds = filteredOrgUsers.map((t) => t.id);
                  const allVisibleSelected =
                    visibleIds.length > 0 &&
                    visibleIds.every((id) => selectedOrgUserIds.includes(id));
                  if (allVisibleSelected) {
                    setSelectedOrgUserIds(
                      selectedOrgUserIds.filter((id) => !visibleIds.includes(id)),
                    );
                    return;
                  }
                  setSelectedOrgUserIds(
                    Array.from(new Set([...selectedOrgUserIds, ...visibleIds])),
                  );
                }}
              >
                {filteredOrgUsers.length > 0 &&
                filteredOrgUsers.every((row) => selectedOrgUserIds.includes(row.id))
                  ? tCommon("clear")
                  : tCommon("selectAll")}
              </button>
            </div>
            <Input
              value={memberQuery}
              onChange={(e) => setMemberQuery(e.target.value)}
              placeholder={tCommon("searchOrgUsersPlaceholder")}
              aria-label={tCommon("searchOrgUsers")}
            />
            <div className="max-h-64 space-y-1 overflow-y-auto rounded-[var(--radius)] border border-[var(--border)] p-2">
              {filteredOrgUsers.length === 0 ? (
                <p className="px-1 py-2 text-sm text-[var(--muted-foreground)]">
                  {orgUsers.length === 0
                    ? t("noOrgUsersAvailable")
                    : t("noOrgUsersMatch")}
                </p>
              ) : (
                filteredOrgUsers.map((orgUser) => (
                  <label
                    key={orgUser.id}
                    className="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-[var(--muted)]"
                  >
                    <input
                      type="checkbox"
                      checked={selectedOrgUserIds.includes(orgUser.id)}
                      onChange={() =>
                        setSelectedOrgUserIds(toggleId(selectedOrgUserIds, orgUser.id))
                      }
                    />
                    <span className="truncate">{orgUserLabel(orgUser)}</span>
                  </label>
                ))
              )}
            </div>
            <p className="text-xs text-[var(--muted-foreground)]">
              {selectedOrgUserIds.length} selected
            </p>
          </div>
        </form>
      </Dialog>

      <ConfirmDialog
        open={pendingDeleteGroup !== null}
        onOpenChange={(open) => {
          if (!open) setPendingDeleteGroup(null);
        }}
        title={t("deleteGroup")}
        description={`Delete group ${pendingDeleteGroup?.name}?`}
        confirmLabel={tCommon("delete")}
        variant="destructive"
        onConfirm={async () => {
          if (!pendingDeleteGroup) return;
          await deleteGroup(pendingDeleteGroup);
        }}
      />
    </div>
  );
}
