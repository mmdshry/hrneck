"use client";

import type { KeyboardEvent } from "react";
import { useTranslations } from "next-intl";
import { DataTable, type DataTableColumn } from "@/components/ui/data-table";
import { Label } from "@/components/ui/label";

export type AudienceOrgUser = {
  id: number;
  email: string;
  first_name?: string | null;
};

export type AudienceGroup = {
  id: number;
  name: string;
  org_users_count?: number;
};

type AudiencePickerProps = {
  orgUsers: AudienceOrgUser[];
  groups: AudienceGroup[];
  selectedOrgUserIds: number[];
  selectedGroupIds: number[];
  onChangeOrgUsers: (ids: number[]) => void;
  onChangeGroups: (ids: number[]) => void;
};

function toggleId(ids: number[], id: number): number[] {
  return ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id];
}

function preventFormSubmitOnEnter(event: KeyboardEvent<HTMLDivElement>) {
  if (event.key !== "Enter") return;
  const tag = (event.target as HTMLElement | null)?.tagName;
  if (tag === "INPUT" || tag === "SELECT" || tag === "TEXTAREA") {
    event.preventDefault();
  }
}

export function AudiencePicker({
  orgUsers,
  groups,
  selectedOrgUserIds,
  selectedGroupIds,
  onChangeOrgUsers,
  onChangeGroups,
}: AudiencePickerProps) {
  const t = useTranslations("org.training");
  const tCommon = useTranslations("common");
  const orgUserColumns: Array<DataTableColumn<AudienceOrgUser>> = [
    {
      id: "selected",
      header: tCommon("select"),
      filter: "none",
      enableSorting: false,
      enableGlobalFilter: false,
      className: "w-12",
      cell: (orgUser) => (
        <input
          type="checkbox"
          aria-label={t("pickerSelectItem", { name: orgUser.email })}
          checked={selectedOrgUserIds.includes(orgUser.id)}
          onChange={() => onChangeOrgUsers(toggleId(selectedOrgUserIds, orgUser.id))}
        />
      ),
    },
    {
      id: "email",
      header: tCommon("email"),
      accessorKey: "email",
      sticky: true,
      cell: (orgUser) => orgUser.email,
    },
    {
      id: "first_name",
      header: tCommon("firstName"),
      accessorKey: "first_name",
      cell: (orgUser) => orgUser.first_name || "—",
    },
  ];

  const groupColumns: Array<DataTableColumn<AudienceGroup>> = [
    {
      id: "selected",
      header: tCommon("select"),
      filter: "none",
      enableSorting: false,
      enableGlobalFilter: false,
      className: "w-12",
      cell: (group) => (
        <input
          type="checkbox"
          aria-label={t("pickerSelectItem", { name: group.name })}
          checked={selectedGroupIds.includes(group.id)}
          onChange={() => onChangeGroups(toggleId(selectedGroupIds, group.id))}
        />
      ),
    },
    {
      id: "name",
      header: tCommon("name"),
      accessorKey: "name",
      sticky: true,
      cell: (group) => group.name,
    },
    {
      id: "org_users_count",
      header: t("pickerOrgUsers"),
      accessorKey: "org_users_count",
      cell: (group) =>
        typeof group.org_users_count === "number" ? group.org_users_count : "—",
    },
  ];

  return (
    <div className="grid gap-4 sm:grid-cols-2" onKeyDown={preventFormSubmitOnEnter}>
      <div className="space-y-2">
        <Label className="text-[var(--muted-foreground)]">{t("pickerOrgUsers")}</Label>
        <DataTable
          mode="client"
          caption={t("pickerOrgUsers")}
          columns={orgUserColumns}
          rows={orgUsers}
          getRowId={(row) => row.id}
          emptyTitle={t("pickerNoOrgUsers")}
          toolbarExtra={
            <button
              type="button"
              className="text-xs text-[var(--muted-foreground)] underline-offset-2 hover:underline"
              onClick={() =>
                onChangeOrgUsers(
                  selectedOrgUserIds.length === orgUsers.length ? [] : orgUsers.map((row) => row.id),
                )
              }
            >
              {selectedOrgUserIds.length === orgUsers.length ? tCommon("clear") : tCommon("selectAll")}
            </button>
          }
        />
      </div>

      <div className="space-y-2">
        <Label className="text-[var(--muted-foreground)]">{tCommon("groups")}</Label>
        <DataTable
          mode="client"
          caption={tCommon("groups")}
          columns={groupColumns}
          rows={groups}
          getRowId={(row) => row.id}
          emptyTitle={t("pickerNoGroups")}
          toolbarExtra={
            <button
              type="button"
              className="text-xs text-[var(--muted-foreground)] underline-offset-2 hover:underline"
              onClick={() =>
                onChangeGroups(
                  selectedGroupIds.length === groups.length ? [] : groups.map((g) => g.id),
                )
              }
            >
              {selectedGroupIds.length === groups.length && groups.length > 0
                ? tCommon("clear")
                : tCommon("selectAll")}
            </button>
          }
        />
      </div>
    </div>
  );
}
