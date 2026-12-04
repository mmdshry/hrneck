"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useMemo, useState, type ReactNode } from "react";
import { Button } from "@/components/ui/button";
import { Panel } from "@/components/ui/panel";
import { useDataTableQuery } from "@/hooks/use-data-table-query";
import { useLiveTopic } from "@/hooks/use-live-topic";
import { useOrgTimezone } from "@/hooks/use-org-timezone";
import { api, ensureCsrf } from "@/lib/api";
import { formatDateTime } from "@/lib/format-datetime";
import { serializeDataTableQuery } from "@/lib/data-table-query";
import { orgLiveChannel } from "@/lib/live-topics";
import {
  DEFAULT_PAGE_SIZE,
  type PageSize,
  paginationQuery,
} from "@/lib/pagination";
import { formatRoleLabel } from "@/lib/role-label";
import { resolveTenant } from "@/lib/tenant";
import { toastError, toastSuccess, toastWarning } from "@/lib/toast";
import { downloadReportCsv, queueFullReportExport, REPORT_CSV_ROW_CAP } from "./download-report-csv";
import { PerformanceTable, ReportSummaryPanels } from "./report-insight-panels";
import { ReportTable, type ReportColumn } from "./report-table";
import type {
  CompanyPayload,
  PaginationMeta,
  ReportSection,
  ReportSharedFilters,
  TicketingSummary,
} from "./report-types";

function withSharedFilters(
  filters: Record<string, string | number | undefined>,
  shared?: ReportSharedFilters,
): Record<string, string | number | undefined> {
  return {
    ...filters,
    ...(shared?.department_id ? { department_id: shared.department_id } : {}),
    ...(shared?.group_id ? { group_id: shared.group_id } : {}),
    ...(shared?.from ? { from: shared.from } : {}),
    ...(shared?.to ? { to: shared.to } : {}),
  };
}

type ListState<T> = {
  rows: T[];
  meta: PaginationMeta;
  summary?: Record<string, unknown>;
};

const emptyMeta = (perPage: number): PaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: perPage,
  total: 0,
});

function useReportSection<T>(
  section: ReportSection,
  filters: Record<string, string | number | undefined>,
  enabled = true,
) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState<PageSize>(DEFAULT_PAGE_SIZE);
  const [state, setState] = useState<ListState<T>>({
    rows: [],
    meta: emptyMeta(DEFAULT_PAGE_SIZE),
  });
  const [loading, setLoading] = useState(false);

  const filterKey = JSON.stringify(filters);
  const [liveEpoch, setLiveEpoch] = useState(0);
  const tenant = resolveTenant();
  const liveChannel = useMemo(
    () => (tenant ? orgLiveChannel(tenant, "reports-detailed") : null),
    [tenant],
  );

  const onLivePayload = useCallback(() => {
    setLiveEpoch((n) => n + 1);
  }, []);

  useLiveTopic({
    channel: liveChannel,
    enabled,
    onPayload: onLivePayload,
  });

  useEffect(() => {
    setPage(1);
  }, [filterKey, section]);

  const load = useCallback(async () => {
    if (!enabled) return;
    setLoading(true);
    try {
      await ensureCsrf();
      const parsed = JSON.parse(filterKey) as Record<
        string,
        string | number | undefined
      >;
      const qs = paginationQuery(page, perPage, parsed);
      const res = await api<{
        data: {
          data?: T[] | CompanyPayload;
          meta?: PaginationMeta;
          summary?: Record<string, unknown>;
        };
      }>(`/api/v1/org/reports/detailed/${section}?${qs}`, {
        tenant: resolveTenant(),
      });
      const payload = res.data;
      const rows = Array.isArray(payload.data) ? payload.data : [];
      setState({
        rows: rows as T[],
        meta: payload.meta ?? emptyMeta(perPage),
        summary: payload.summary,
      });
    } catch (err) {
      toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
    } finally {
      setLoading(false);
    }
  }, [enabled, filterKey, page, perPage, section, tCommon]);

  useEffect(() => {
    void load();
  }, [load, liveEpoch]);

  async function onCsv() {
    try {
      const parsed = JSON.parse(filterKey) as Record<
        string,
        string | number | undefined
      >;
      const result = await downloadReportCsv(section, parsed);
      if (result.truncated) {
        toastWarning(t("csvTruncated", { limit: REPORT_CSV_ROW_CAP }));
      }
    } catch {
      toastError(t("csvExportFailed"));
    }
  }

  return {
    ...state,
    page,
    perPage,
    loading,
    setPage,
    setPerPage,
    onCsv,
    reload: load,
  };
}

/** Label for an organization profile field; unknown fields fall back to their raw key. */
function profileFieldLabel(key: string, translate: (id: string) => string): string {
  switch (key) {
    case "display_name":
      return translate("profileLabels.displayName");
    case "primary_color":
      return translate("profileLabels.primaryColor");
    case "timezone":
      return translate("profileLabels.timezone");
    case "logo_path":
      return translate("profileLabels.logoPath");
    case "sending_domain":
      return translate("profileLabels.sendingDomain");
    case "webhook_url":
      return translate("profileLabels.webhookUrl");
    case "updated_at":
      return translate("profileLabels.updatedAt");
    default:
      return key.replaceAll("_", " ");
  }
}

/** Timestamp in the organization timezone, or the dash when the event has not happened. */
function dateCell(value: string | null | undefined, timeZone: string, dash: string): string {
  return value ? formatDateTime(value, timeZone) || dash : dash;
}

function useServerTableFilters() {
  const tableQuery = useDataTableQuery();
  const filters = useMemo(
    () => serializeDataTableQuery(tableQuery.debounced),
    [tableQuery.debounced],
  );
  return { tableQuery, filters };
}

function CsvButton({
  onCsv,
  section,
  filters,
}: {
  onCsv: () => void;
  section?: ReportSection;
  filters?: Record<string, string | number | undefined | null>;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  return (
    <div className="flex flex-wrap gap-2">
      <Button type="button" variant="outline" onClick={onCsv}>
        {tCommon("exportCsv")}
      </Button>
      {section ? (
        <Button
          type="button"
          variant="outline"
          onClick={() => {
            void queueFullReportExport(section, filters ?? {})
              .then(() => toastSuccess(t("insights.fullExportQueued")))
              .catch(() => toastError(t("csvExportFailed")));
          }}
        >
          {t("insights.queueFullExport")}
        </Button>
      ) : null}
    </div>
  );
}

export function CompanySection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const orgTimeZone = useOrgTimezone();
  const [company, setCompany] = useState<CompanyPayload | null>(null);
  const [liveEpoch, setLiveEpoch] = useState(0);
  const tenant = resolveTenant();
  const filterKey = JSON.stringify(sharedFilters ?? {});
  const liveChannel = useMemo(
    () => (tenant ? orgLiveChannel(tenant, "reports-detailed") : null),
    [tenant],
  );
  const onLivePayload = useCallback(() => {
    setLiveEpoch((n) => n + 1);
  }, []);

  useLiveTopic({
    channel: liveChannel,
    onPayload: onLivePayload,
  });

  useEffect(() => {
    void (async () => {
      try {
        await ensureCsrf();
        const parsed = JSON.parse(filterKey) as ReportSharedFilters;
        const params = new URLSearchParams();
        if (parsed.department_id) params.set("department_id", parsed.department_id);
        if (parsed.group_id) params.set("group_id", parsed.group_id);
        if (parsed.from) params.set("from", parsed.from);
        if (parsed.to) params.set("to", parsed.to);
        const qs = params.toString();
        const res = await api<{ data: { data: CompanyPayload } }>(
          `/api/v1/org/reports/detailed/company${qs ? `?${qs}` : ""}`,
          { tenant: resolveTenant() },
        );
        setCompany(res.data.data as CompanyPayload);
      } catch (err) {
        toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      }
    })();
  }, [filterKey, liveEpoch, tCommon]);

  if (!company) {
    return <p className="text-sm text-[var(--muted-foreground)]">{t("loadingCompany")}</p>;
  }

  // Every profile field is listed so an unset value is visible as a dash, not silently missing.
  const profileEntries = Object.entries(company.profile);

  return (
    <div className="space-y-6">
      <div className="flex justify-end gap-2">
        <Button
          type="button"
          variant="outline"
          onClick={() => {
            void downloadReportCsv("company", withSharedFilters({}, sharedFilters)).catch(() =>
              toastError(t("csvExportFailed")),
            );
          }}
        >
          {tCommon("exportCsv")}
        </Button>
        <Button
          type="button"
          variant="outline"
          onClick={() => {
            void queueFullReportExport("company", withSharedFilters({}, sharedFilters))
              .then(() => toastSuccess(t("insights.fullExportQueued")))
              .catch(() => toastError(t("csvExportFailed")));
          }}
        >
          {t("insights.queueFullExport")}
        </Button>
      </div>
      <Panel className="p-4">
        <h3 className="text-sm font-medium">{t("organizationProfile")}</h3>
        <dl className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {profileEntries.map(([key, value]) => (
            <div key={key}>
              <dt className="text-xs uppercase tracking-wide text-[var(--muted-foreground)]">
                {profileFieldLabel(key, t)}
              </dt>
              <dd className="mt-1 text-sm">
                {key === "updated_at"
                  ? dateCell(value, orgTimeZone, tCommon("emDash"))
                  : value || tCommon("emDash")}
              </dd>
            </div>
          ))}
        </dl>
      </Panel>

      {company.performance ? <PerformanceTable rows={company.performance.by_department} /> : null}
      <p className="text-xs text-[var(--muted-foreground)]">{t("insights.companyNote")}</p>

      <Panel className="space-y-3 p-4">
        <h3 className="text-sm font-medium">{t("byDepartment")}</h3>
        <ReportTable
          rows={company.by_department}
          columns={[
            { key: "department", header: tCommon("department"), cell: (r) => r.department },
            { key: "org_users", header: tCommon("users"), cell: (r) => r.org_users },
            { key: "sent", header: t("sent"), cell: (r) => r.sent },
            { key: "opened", header: t("opened"), cell: (r) => r.opened },
            { key: "completed", header: tCommon("completed"), cell: (r) => r.completed },
            { key: "no_action", header: t("noActionCount"), cell: (r) => r.no_action },
            { key: "opened_pct", header: t("openPct"), cell: (r) => r.opened_pct },
            { key: "completed_pct", header: t("completePct"), cell: (r) => r.completed_pct },
            { key: "no_action_pct", header: t("noActionPct"), cell: (r) => r.no_action_pct },
          ]}
        />
      </Panel>

      <Panel className="space-y-3 p-4">
        <h3 className="text-sm font-medium">{t("byGroup")}</h3>
        <ReportTable
          rows={company.by_group}
          columns={[
            { key: "name", header: tCommon("group"), cell: (r) => r.name },
            { key: "org_users", header: tCommon("users"), cell: (r) => r.org_users },
            { key: "source", header: tCommon("source"), cell: (r) => r.source ?? tCommon("emDash") },
          ]}
        />
      </Panel>

      <Panel className="space-y-3 p-4">
        <h3 className="text-sm font-medium">{t("byRole")}</h3>
        <p className="text-xs text-[var(--muted-foreground)]">{t("insights.roleNote")}</p>
        <ReportTable
          rows={company.by_role}
          columns={[
            { key: "role", header: tCommon("role"), cell: (r) => r.role },
            { key: "users", header: tCommon("users"), cell: (r) => r.users },
          ]}
        />
      </Panel>
    </div>
  );
}

type UserRow = {
  id: number;
  name: string;
  email: string;
  roles: string[];
  mfa_enabled: boolean;
};

export function UsersSection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const tRoles = useTranslations("org.roles.roleLabels");
  const { tableQuery, filters } = useServerTableFilters();
  const list = useReportSection<UserRow>("users", withSharedFilters(filters, sharedFilters));

  return (
    <SectionShell list={list}>
      <ReportSummaryPanels summary={list.summary} />
      <ReportTable
        mode="server"
        filterState={tableQuery.state}
        onFilterStateChange={tableQuery.setState}
        loading={list.loading}
        pagination={{
          page: list.page,
          perPage: list.perPage,
          total: list.meta.total,
          onPageChange: list.setPage,
          onPerPageChange: (size) => {
            list.setPerPage(size);
            list.setPage(1);
          },
        }}
        toolbarExtra={
          <CsvButton
            onCsv={() => void list.onCsv()}
            section="users"
            filters={withSharedFilters(filters, sharedFilters)}
          />
        }
        rows={list.rows}
        columns={[
          { key: "name", header: tCommon("name"), cell: (r) => r.name, accessorKey: "name" },
          { key: "email", header: tCommon("email"), cell: (r) => r.email, accessorKey: "email" },
          {
            key: "roles",
            header: tCommon("roles"),
            cell: (r) =>
              r.roles.map((name) => formatRoleLabel(name, tRoles)).filter(Boolean).join(", ") ||
              tCommon("emDash"),
            filterValue: (r) => r.roles,
          },
          {
            key: "mfa",
            header: t("mfa"),
            cell: (r) => (r.mfa_enabled ? tCommon("yes") : tCommon("no")),
            filter: "select",
            filterOptions: [
              { label: tCommon("yes"), value: "yes" },
              { label: tCommon("no"), value: "no" },
            ],
            filterValue: (r) => (r.mfa_enabled ? "yes" : "no"),
          },
        ]}
      />
    </SectionShell>
  );
}

type OrgUserRow = {
  id: number;
  email: string;
  first_name: string | null;
  last_name: string | null;
  department: string | null;
  job_title?: string | null;
  manager?: string | null;
  hire_date?: string | null;
  location?: string | null;
  employment_type?: string | null;
  preferred_language?: string | null;
  joined_via?: string | null;
  status: string;
  risk_score: number;
  risk_tier?: string | null;
  risk_source?: string | null;
  last_training_completed_at?: string | null;
  notification_opt_out?: boolean;
  has_login?: boolean;
  groups: string[];
};

export function OrgUsersSection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const orgTimeZone = useOrgTimezone();
  const { tableQuery, filters } = useServerTableFilters();
  const list = useReportSection<OrgUserRow>(
    "org_users",
    withSharedFilters(filters, sharedFilters),
  );

  return (
    <SectionShell list={list}>
      <p className="text-xs text-[var(--muted-foreground)]">{t("insights.peopleNote")}</p>
      <ReportSummaryPanels summary={list.summary} />
      <ReportTable
        mode="server"
        filterState={tableQuery.state}
        onFilterStateChange={tableQuery.setState}
        loading={list.loading}
        pagination={{
          page: list.page,
          perPage: list.perPage,
          total: list.meta.total,
          onPageChange: list.setPage,
          onPerPageChange: (size) => {
            list.setPerPage(size);
            list.setPage(1);
          },
        }}
        toolbarExtra={
          <CsvButton
            onCsv={() => void list.onCsv()}
            section="org_users"
            filters={withSharedFilters(filters, sharedFilters)}
          />
        }
        rows={list.rows}
        columns={[
          { key: "email", header: tCommon("email"), cell: (r) => r.email, accessorKey: "email" },
          {
            key: "name",
            header: tCommon("name"),
            cell: (r) =>
              `${r.first_name ?? ""} ${r.last_name ?? ""}`.trim() || tCommon("emDash"),
            filterValue: (r) => `${r.first_name ?? ""} ${r.last_name ?? ""}`.trim(),
          },
          {
            key: "department",
            header: tCommon("department"),
            cell: (r) => r.department ?? tCommon("emDash"),
            accessorKey: "department",
          },
          {
            key: "groups",
            header: tCommon("groups"),
            cell: (r) => r.groups.join(", ") || tCommon("emDash"),
            filterValue: (r) => r.groups,
          },
          {
            key: "status",
            header: tCommon("status"),
            cell: (r) => r.status,
            accessorKey: "status",
          },
          {
            key: "risk",
            header: tCommon("risk"),
            cell: (r) => r.risk_score,
            filterValue: (r) => r.risk_score,
          },
          { key: "job_title", header: t("insights.jobTitle"), cell: (r) => r.job_title || tCommon("emDash") },
          { key: "manager", header: t("insights.manager"), cell: (r) => r.manager || tCommon("emDash") },
          { key: "hire_date", header: t("insights.hireDate"), cell: (r) => r.hire_date || tCommon("emDash") },
          { key: "location", header: t("insights.location"), cell: (r) => r.location || tCommon("emDash") },
          {
            key: "employment_type",
            header: t("insights.employmentType"),
            cell: (r) => r.employment_type || tCommon("emDash"),
          },
          {
            key: "language",
            header: t("insights.language"),
            cell: (r) => r.preferred_language || tCommon("emDash"),
          },
          { key: "risk_tier", header: t("insights.tier"), cell: (r) => r.risk_tier || tCommon("emDash") },
          { key: "risk_source", header: t("insights.source"), cell: (r) => r.risk_source || tCommon("emDash") },
          {
            key: "last_training",
            header: t("insights.lastTraining"),
            cell: (r) => dateCell(r.last_training_completed_at, orgTimeZone, tCommon("emDash")),
          },
          {
            key: "opt_out",
            header: t("insights.notificationsOff"),
            cell: (r) => (r.notification_opt_out ? tCommon("yes") : tCommon("emDash")),
          },
          {
            key: "has_login",
            header: t("insights.hasLogin"),
            cell: (r) => (r.has_login ? tCommon("yes") : tCommon("emDash")),
          },
        ]}
      />
    </SectionShell>
  );
}

type CampaignRow = {
  id: number;
  name: string;
  type: string;
  status: string;
  course: string | null;
  recipients: number;
  sent: number;
  opened: number;
  completed: number;
  no_action: number;
  opened_pct: number;
  completed_pct: number;
  no_action_pct: number;
  is_remedial?: boolean;
  starts_at?: string | null;
  expires_at?: string | null;
  operational_status?: string | null;
  audience_size?: number | null;
  audience_gap?: number | null;
};

type RecipientRow = {
  id: number;
  campaign_id: number;
  campaign_name: string | null;
  email: string | null;
  name: string;
  department: string | null;
  status: string;
  sent_at: string | null;
  opened_at: string | null;
  completed: boolean;
};

export function CampaignsSection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const orgTimeZone = useOrgTimezone();
  const { tableQuery, filters } = useServerTableFilters();
  const recipientsQuery = useServerTableFilters();
  const [campaignId, setCampaignId] = useState<number | null>(null);
  const campaigns = useReportSection<CampaignRow>(
    "campaigns",
    withSharedFilters(filters, sharedFilters),
  );
  const recipientFilters = withSharedFilters(
    {
      campaign_id: campaignId ?? undefined,
      ...recipientsQuery.filters,
    },
    sharedFilters,
  );
  const recipients = useReportSection<RecipientRow>(
    "recipients",
    recipientFilters,
    campaignId != null,
  );

  const campaignColumns: Array<ReportColumn<CampaignRow>> = [
    {
      key: "campaign",
      header: tCommon("campaign"),
      cell: (r) => r.name,
      filterValue: (r) => r.name,
    },
    { key: "type", header: tCommon("type"), cell: (r) => r.type, accessorKey: "type" },
    {
      key: "course",
      header: tCommon("course"),
      cell: (r) => r.course ?? tCommon("emDash"),
      filterValue: (r) => r.course ?? "",
    },
    {
      key: "status",
      header: tCommon("status"),
      cell: (r) => r.status,
      accessorKey: "status",
    },
    {
      key: "operational_status",
      header: t("insights.operationalStatus"),
      cell: (r) => r.operational_status ?? tCommon("emDash"),
      filter: "none",
    },
    {
      key: "expires_at",
      header: t("insights.expires"),
      cell: (r) => dateCell(r.expires_at, orgTimeZone, tCommon("emDash")),
      filter: "none",
    },
    {
      key: "audience_size",
      header: t("insights.audienceSize"),
      cell: (r) => r.audience_size ?? tCommon("emDash"),
      filter: "none",
    },
    {
      key: "audience_gap",
      header: t("insights.audienceGap"),
      cell: (r) => r.audience_gap ?? tCommon("emDash"),
      filter: "none",
    },
    {
      key: "remedial",
      header: t("insights.remedialFlag"),
      cell: (r) => (r.is_remedial ? tCommon("yes") : tCommon("emDash")),
      filter: "none",
    },
    {
      key: "recipients",
      header: tCommon("recipients"),
      cell: (r) => r.recipients,
      filter: "none",
      enableSorting: true,
    },
    { key: "sent", header: t("sent"), cell: (r) => r.sent, filter: "none", enableSorting: true },
    {
      key: "opened",
      header: t("opened"),
      cell: (r) => r.opened,
      filter: "none",
      enableSorting: true,
    },
    {
      key: "completed",
      header: tCommon("completed"),
      cell: (r) => r.completed,
      filter: "none",
      enableSorting: true,
    },
    {
      key: "opened_pct",
      header: t("openPct"),
      cell: (r) => r.opened_pct,
      filter: "none",
      enableSorting: true,
    },
    {
      key: "completed_pct",
      header: t("completePct"),
      cell: (r) => r.completed_pct,
      filter: "none",
      enableSorting: true,
    },
    {
      key: "no_action",
      header: t("noActionCount"),
      cell: (r) => r.no_action,
      filter: "none",
      enableSorting: true,
    },
    {
      key: "no_action_pct",
      header: t("noActionPct"),
      cell: (r) => r.no_action_pct,
      filter: "none",
      enableSorting: true,
    },
  ];

  return (
    <div className="space-y-6">
      <ReportSummaryPanels summary={campaigns.summary} />
      <SectionShell list={campaigns}>
        <ReportTable
          mode="server"
          filterState={tableQuery.state}
          onFilterStateChange={tableQuery.setState}
          loading={campaigns.loading}
          pagination={{
            page: campaigns.page,
            perPage: campaigns.perPage,
            total: campaigns.meta.total,
            onPageChange: campaigns.setPage,
            onPerPageChange: (size) => {
              campaigns.setPerPage(size);
              campaigns.setPage(1);
            },
          }}
          toolbarExtra={
            <CsvButton
              onCsv={() => void campaigns.onCsv()}
              section="campaigns"
              filters={withSharedFilters(filters, sharedFilters)}
            />
          }
          rows={campaigns.rows}
          columns={campaignColumns}
          onRowClick={(row) => setCampaignId(row.id)}
        />
        <p className="mt-2 text-xs text-[var(--muted-foreground)]">
          {t("clickCampaignForRecipients")}
        </p>
      </SectionShell>

      {campaignId != null ? (
        <Panel className="space-y-3 p-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h3 className="text-sm font-medium">
              {t("recipientsForCampaign", { id: campaignId })}
            </h3>
            <div className="flex gap-2">
              <CsvButton
                onCsv={() => void recipients.onCsv()}
                section="recipients"
                filters={recipientFilters}
              />
              <Button type="button" variant="secondary" onClick={() => setCampaignId(null)}>
                {tCommon("close")}
              </Button>
            </div>
          </div>
          <SectionShell list={recipients}>
            <ReportTable
              mode="server"
              filterState={recipientsQuery.tableQuery.state}
              onFilterStateChange={recipientsQuery.tableQuery.setState}
              loading={recipients.loading}
              pagination={{
                page: recipients.page,
                perPage: recipients.perPage,
                total: recipients.meta.total,
                onPageChange: recipients.setPage,
                onPerPageChange: (size) => {
                  recipients.setPerPage(size);
                  recipients.setPage(1);
                },
              }}
              rows={recipients.rows}
              columns={[
                {
                  key: "email",
                  header: tCommon("email"),
                  cell: (r) => r.email ?? tCommon("emDash"),
                  accessorKey: "email",
                },
                {
                  key: "name",
                  header: tCommon("name"),
                  cell: (r) => r.name || tCommon("emDash"),
                  accessorKey: "name",
                },
                {
                  key: "department",
                  header: tCommon("department"),
                  cell: (r) => r.department ?? tCommon("emDash"),
                  accessorKey: "department",
                },
                {
                  key: "status",
                  header: tCommon("status"),
                  cell: (r) => r.status,
                  accessorKey: "status",
                },
                {
                  key: "sent_at",
                  header: t("sentAt"),
                  cell: (r) => dateCell(r.sent_at, orgTimeZone, tCommon("emDash")),
                  filter: "none",
                },
                {
                  key: "opened_at",
                  header: t("openedAt"),
                  cell: (r) => dateCell(r.opened_at, orgTimeZone, tCommon("emDash")),
                  filter: "none",
                },
                {
                  key: "completed",
                  header: tCommon("completed"),
                  cell: (r) => (r.completed ? tCommon("yes") : tCommon("emDash")),
                  filter: "none",
                },
              ]}
            />
          </SectionShell>
        </Panel>
      ) : null}
    </div>
  );
}

type TrainingRow = {
  id: number;
  email: string | null;
  name: string;
  department: string | null;
  course: string | null;
  status: string;
  progress: number;
  opened_at: string | null;
  completed_at: string | null;
  attested_at?: string | null;
  attestation_pending?: boolean;
  source: string;
};

export function TrainingSection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const orgTimeZone = useOrgTimezone();
  const { tableQuery, filters } = useServerTableFilters();
  const [dateBasis, setDateBasis] = useState<"created" | "completed">("created");
  const list = useReportSection<TrainingRow>(
    "training",
    withSharedFilters({ ...filters, date_basis: dateBasis }, sharedFilters),
  );

  return (
    <SectionShell list={list}>
      <label className="flex items-center gap-2 text-sm">
        <span>{t("insights.dateBasis")}</span>
        <select
          className="min-h-11 rounded-[var(--radius)] border border-[var(--border)] bg-[var(--card)] px-3 py-2"
          value={dateBasis}
          onChange={(event) => setDateBasis(event.target.value === "completed" ? "completed" : "created")}
        >
          <option value="created">{t("insights.created")}</option>
          <option value="completed">{t("insights.completed")}</option>
        </select>
      </label>
      <ReportSummaryPanels summary={list.summary} />
      <p className="text-xs text-[var(--muted-foreground)]">{t("trainingDefinition")}</p>
      <ReportTable
        mode="server"
        filterState={tableQuery.state}
        onFilterStateChange={tableQuery.setState}
        loading={list.loading}
        pagination={{
          page: list.page,
          perPage: list.perPage,
          total: list.meta.total,
          onPageChange: list.setPage,
          onPerPageChange: (size) => {
            list.setPerPage(size);
            list.setPage(1);
          },
        }}
        toolbarExtra={
          <CsvButton
            onCsv={() => void list.onCsv()}
            section="training"
            filters={withSharedFilters({ ...filters, date_basis: dateBasis }, sharedFilters)}
          />
        }
        rows={list.rows}
        columns={[
          {
            key: "email",
            header: tCommon("email"),
            cell: (r) => r.email ?? tCommon("emDash"),
            accessorKey: "email",
          },
          {
            key: "name",
            header: tCommon("name"),
            cell: (r) => r.name || tCommon("emDash"),
            accessorKey: "name",
          },
          {
            key: "department",
            header: tCommon("department"),
            cell: (r) => r.department ?? tCommon("emDash"),
            accessorKey: "department",
          },
          {
            key: "course",
            header: tCommon("course"),
            cell: (r) => r.course ?? tCommon("emDash"),
            accessorKey: "course",
          },
          {
            key: "status",
            header: tCommon("status"),
            cell: (r) => r.status,
            accessorKey: "status",
          },
          {
            key: "progress",
            header: tCommon("progress"),
            cell: (r) => `${r.progress}%`,
            filterValue: (r) => r.progress,
          },
          {
            key: "opened_at",
            header: t("openedAt"),
            cell: (r) => dateCell(r.opened_at, orgTimeZone, tCommon("emDash")),
            filter: "none",
          },
          {
            key: "completed_at",
            header: t("completedAt"),
            cell: (r) => dateCell(r.completed_at, orgTimeZone, tCommon("emDash")),
            filter: "none",
          },
          {
            key: "attested_at",
            header: t("insights.attestedAt"),
            cell: (r) => dateCell(r.attested_at, orgTimeZone, tCommon("emDash")),
            filter: "none",
          },
          {
            key: "attestation_pending",
            header: t("insights.attestationPending"),
            cell: (r) => (r.attestation_pending ? tCommon("yes") : tCommon("emDash")),
            filter: "none",
          },
          {
            key: "source",
            header: tCommon("source"),
            cell: (r) => r.source,
            accessorKey: "source",
          },
        ]}
      />
    </SectionShell>
  );
}

type ChecklistRow = {
  id: number;
  title: string;
  template: string | null;
  category: string | null;
  email: string | null;
  name: string;
  status: string;
  progress_pct: number;
  age_days?: number | null;
  assigned_by?: string | null;
  started_at: string | null;
  completed_at: string | null;
};

function humanizeKey(key: string): string {
  const spaced = key.replaceAll("_", " ");
  return spaced.length > 0
    ? spaced.charAt(0).toUpperCase() + spaced.slice(1)
    : spaced;
}

function checklistCategoryLabel(key: string, translate: (id: string) => string): string {
  switch (key) {
    case "custom":
      return translate("custom");
    case "hr_ops":
      return translate("hrOps");
    case "offboarding":
      return translate("offboarding");
    case "onboarding":
      return translate("onboarding");
    default:
      return humanizeKey(key);
  }
}

function checklistStatusLabel(key: string, translate: (id: string) => string): string {
  switch (key) {
    case "not_started":
      return translate("notStarted");
    case "in_progress":
      return translate("inProgress");
    case "completed":
      return translate("completed");
    case "cancelled":
      return translate("cancelled");
    default:
      return humanizeKey(key);
  }
}

function checklistStatusBarColor(key: string): string {
  switch (key) {
    case "completed":
      return "var(--success)";
    case "in_progress":
      return "var(--primary)";
    case "not_started":
      return "var(--muted-foreground)";
    case "cancelled":
      return "var(--destructive)";
    default:
      return "var(--primary)";
  }
}

function BreakdownPanel({
  title,
  counts,
  emptyLabel,
  labelFor,
  barColorFor,
}: {
  title: string;
  counts: Record<string, number>;
  emptyLabel: string;
  labelFor: (key: string) => string;
  barColorFor: (key: string) => string;
}) {
  const t = useTranslations("org.reports");
  const entries = Object.entries(counts).sort((a, b) => b[1] - a[1]);
  const total = entries.reduce((sum, [, value]) => sum + value, 0);

  return (
    <Panel className="p-4">
      <h3 className="text-sm font-medium">{title}</h3>
      {entries.length === 0 ? (
        <p className="mt-2 text-sm text-[var(--muted-foreground)]">{emptyLabel}</p>
      ) : (
        <ul className="mt-3 space-y-3">
          {entries.map(([key, value]) => {
            const label = labelFor(key);
            const pct = total > 0 ? Math.round((value / total) * 100) : 0;
            return (
              <li key={key}>
                <div className="flex items-baseline justify-between gap-2 text-sm">
                  <span className="text-[var(--muted-foreground)]">{label}</span>
                  <span className="text-base font-medium tabular-nums">{value}</span>
                </div>
                <div
                  className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-[var(--muted)]"
                  role="progressbar"
                  aria-valuenow={pct}
                  aria-valuemin={0}
                  aria-valuemax={100}
                  aria-label={t("breakdownValueOfTotal", { label, value, total })}
                >
                  <div
                    className="h-full rounded-full"
                    style={{
                      width: `${Math.min(100, Math.max(0, pct))}%`,
                      backgroundColor: barColorFor(key),
                    }}
                  />
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </Panel>
  );
}

export function ChecklistsSection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const tChecklists = useTranslations("org.checklists");
  const orgTimeZone = useOrgTimezone();
  const { tableQuery, filters } = useServerTableFilters();
  const list = useReportSection<ChecklistRow>(
    "checklists",
    withSharedFilters(filters, sharedFilters),
  );
  const byCategory = (list.summary?.by_category ?? {}) as Record<string, number>;
  const byStatus = (list.summary?.by_status ?? {}) as Record<string, number>;

  return (
    <div className="space-y-4">
      <ReportSummaryPanels summary={list.summary} />
      <div className="grid gap-3 sm:grid-cols-2">
        <BreakdownPanel
          title={t("byCategory")}
          counts={byCategory}
          emptyLabel={t("noTemplates")}
          labelFor={(key) => checklistCategoryLabel(key, tChecklists)}
          barColorFor={() => "var(--primary)"}
        />
        <BreakdownPanel
          title={t("byStatus")}
          counts={byStatus}
          emptyLabel={t("noInstances")}
          labelFor={(key) => checklistStatusLabel(key, tCommon)}
          barColorFor={checklistStatusBarColor}
        />
      </div>
      <SectionShell list={list}>
        <ReportTable
          mode="server"
          filterState={tableQuery.state}
          onFilterStateChange={tableQuery.setState}
          loading={list.loading}
          pagination={{
            page: list.page,
            perPage: list.perPage,
            total: list.meta.total,
            onPageChange: list.setPage,
            onPerPageChange: (size) => {
              list.setPerPage(size);
              list.setPage(1);
            },
          }}
          toolbarExtra={
            <CsvButton
              onCsv={() => void list.onCsv()}
              section="checklists"
              filters={withSharedFilters(filters, sharedFilters)}
            />
          }
          rows={list.rows}
          columns={[
            {
              key: "title",
              header: tCommon("titleLabel"),
              cell: (r) => r.title,
              accessorKey: "title",
            },
            {
              key: "template",
              header: tCommon("template"),
              cell: (r) => r.template ?? tCommon("emDash"),
              accessorKey: "template",
            },
            {
              key: "category",
              header: tCommon("category"),
              cell: (r) => r.category ?? tCommon("emDash"),
              accessorKey: "category",
            },
            {
              key: "assignee",
              header: tCommon("assignee"),
              cell: (r) => r.email ?? tCommon("emDash"),
              filterValue: (r) => r.email,
            },
            {
              key: "name",
              header: tCommon("name"),
              cell: (r) => r.name || tCommon("emDash"),
              accessorKey: "name",
            },
            {
              key: "status",
              header: tCommon("status"),
              cell: (r) => r.status,
              accessorKey: "status",
            },
            {
              key: "progress",
              header: tCommon("progress"),
              cell: (r) => `${r.progress_pct}%`,
              filterValue: (r) => r.progress_pct,
            },
            {
              key: "age_days",
              header: t("insights.ageDays"),
              cell: (r) => r.age_days ?? tCommon("emDash"),
              filter: "none",
            },
            {
              key: "assigned_by",
              header: t("insights.assignedBy"),
              cell: (r) => r.assigned_by || tCommon("emDash"),
              filter: "none",
            },
            {
              key: "started_at",
              header: t("startedAt"),
              cell: (r) => dateCell(r.started_at, orgTimeZone, tCommon("emDash")),
              filter: "none",
            },
            {
              key: "completed_at",
              header: t("completedAt"),
              cell: (r) => dateCell(r.completed_at, orgTimeZone, tCommon("emDash")),
              filter: "none",
            },
          ]}
        />
      </SectionShell>
    </div>
  );
}

type TicketRow = {
  id: number;
  number: string;
  summary: string;
  desk: string | null;
  stage: string | null;
  priority: string | null;
  status: string | null;
  sla_response_breached: boolean;
  sla_resolve_breached: boolean;
  requester?: string | null;
  requester_department?: string | null;
  assignee?: string | null;
  assignee_pool?: string | null;
  response_lateness_hours?: number | null;
  resolve_lateness_hours?: number | null;
  age_days?: number | null;
  created_at: string | null;
  resolved_at: string | null;
};

export function TicketingSection({
  sharedFilters,
}: {
  sharedFilters?: ReportSharedFilters;
}) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const tTicketing = useTranslations("org.ticketing");
  const orgTimeZone = useOrgTimezone();
  const { tableQuery, filters } = useServerTableFilters();
  const [deskId, setDeskId] = useState("");
  const list = useReportSection<TicketRow>(
    "ticketing",
    withSharedFilters(
      { ...filters, ...(deskId ? { desk_id: deskId } : {}) },
      sharedFilters,
    ),
  );
  const summary = list.summary as (TicketingSummary & { desks?: Array<{ id: number; name: string }> }) | undefined;

  return (
    <div className="space-y-4">
      <label className="flex items-center gap-2 text-sm">
        <span>{t("insights.desk")}</span>
        <select
          className="min-h-11 rounded-[var(--radius)] border border-[var(--border)] bg-[var(--card)] px-3 py-2"
          value={deskId}
          onChange={(event) => setDeskId(event.target.value)}
        >
          <option value="">{t("insights.allDesks")}</option>
          {(summary?.desks ?? []).map((desk) => (
            <option key={desk.id} value={String(desk.id)}>
              {desk.name}
            </option>
          ))}
        </select>
      </label>
      <ReportSummaryPanels summary={list.summary} />
      {summary ? (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Panel className="px-4 py-3">
              <p className="text-xs uppercase tracking-wide text-[var(--muted-foreground)]">
                {tCommon("open")}
              </p>
              <p className="mt-1 text-2xl font-medium">{summary.total_open}</p>
            </Panel>
            <Panel className="px-4 py-3">
              <p className="text-xs uppercase tracking-wide text-[var(--muted-foreground)]">
                {tCommon("resolved")}
              </p>
              <p className="mt-1 text-2xl font-medium">{summary.total_resolved}</p>
            </Panel>
            <Panel className="px-4 py-3">
              <p className="text-xs uppercase tracking-wide text-[var(--muted-foreground)]">
                {t("responseBreach")}
              </p>
              <p className="mt-1 text-2xl font-medium">{summary.sla_response_breached}</p>
            </Panel>
            <Panel className="px-4 py-3">
              <p className="text-xs uppercase tracking-wide text-[var(--muted-foreground)]">
                {t("resolveBreach")}
              </p>
              <p className="mt-1 text-2xl font-medium">{summary.sla_resolve_breached}</p>
            </Panel>
          </div>
          <div className="grid gap-3 lg:grid-cols-3">
            <BreakdownPanel
              title={t("byDesk")}
              counts={summary.by_desk ?? {}}
              emptyLabel={t("noDesks")}
              labelFor={humanizeKey}
              barColorFor={() => "var(--primary)"}
            />
            <BreakdownPanel
              title={t("byPriority")}
              counts={summary.by_priority ?? {}}
              emptyLabel={t("noPriorities")}
              labelFor={humanizeKey}
              barColorFor={() => "var(--primary)"}
            />
            <BreakdownPanel
              title={t("byStage")}
              counts={summary.by_stage ?? {}}
              emptyLabel={t("noStages")}
              labelFor={humanizeKey}
              barColorFor={() => "var(--primary)"}
            />
          </div>
        </div>
      ) : null}
      <SectionShell list={list}>
        <ReportTable
          mode="server"
          filterState={tableQuery.state}
          onFilterStateChange={tableQuery.setState}
          loading={list.loading}
          pagination={{
            page: list.page,
            perPage: list.perPage,
            total: list.meta.total,
            onPageChange: list.setPage,
            onPerPageChange: (size) => {
              list.setPerPage(size);
              list.setPage(1);
            },
          }}
          toolbarExtra={
            <CsvButton
              onCsv={() => void list.onCsv()}
              section="ticketing"
              filters={withSharedFilters(
                { ...filters, ...(deskId ? { desk_id: deskId } : {}) },
                sharedFilters,
              )}
            />
          }
          rows={list.rows}
          columns={[
            {
              key: "number",
              header: tCommon("number"),
              cell: (r) => r.number,
              accessorKey: "number",
            },
            {
              key: "summary",
              header: tCommon("summary"),
              cell: (r) => r.summary,
              accessorKey: "summary",
            },
            {
              key: "desk",
              header: tCommon("desk"),
              cell: (r) => r.desk ?? tCommon("emDash"),
              accessorKey: "desk",
            },
            {
              key: "stage",
              header: tCommon("stage"),
              cell: (r) => r.stage ?? tCommon("emDash"),
              accessorKey: "stage",
            },
            {
              key: "priority",
              header: tCommon("priority"),
              cell: (r) => r.priority ?? tCommon("emDash"),
              accessorKey: "priority",
            },
            {
              key: "status",
              header: tCommon("status"),
              cell: (r) => r.status ?? tCommon("emDash"),
              accessorKey: "status",
            },
            {
              key: "sla",
              header: tTicketing("sla"),
              cell: (r) =>
                [
                  r.sla_response_breached ? t("slaResponse") : null,
                  r.sla_resolve_breached ? t("slaResolve") : null,
                ]
                  .filter(Boolean)
                  .join(", ") || tCommon("ok"),
              filterValue: (r) =>
                r.sla_response_breached || r.sla_resolve_breached ? "breach" : "ok",
            },
            {
              key: "requester",
              header: t("insights.requester"),
              cell: (r) => r.requester || tCommon("emDash"),
              filter: "none",
            },
            {
              key: "requester_department",
              header: t("insights.department"),
              cell: (r) => r.requester_department || tCommon("emDash"),
              filter: "none",
            },
            {
              key: "assignee_name",
              header: t("insights.assignee"),
              cell: (r) => r.assignee || tCommon("emDash"),
              filter: "none",
            },
            {
              key: "pool",
              header: t("insights.pool"),
              cell: (r) => r.assignee_pool || tCommon("emDash"),
              filter: "none",
            },
            {
              key: "response_lateness",
              header: t("insights.latenessHours"),
              cell: (r) => r.response_lateness_hours ?? tCommon("emDash"),
              filter: "none",
            },
            {
              key: "age_days",
              header: t("insights.ageDays"),
              cell: (r) => r.age_days ?? tCommon("emDash"),
              filter: "none",
            },
            {
              key: "created_at",
              header: t("createdAt"),
              cell: (r) => dateCell(r.created_at, orgTimeZone, tCommon("emDash")),
              filter: "none",
            },
            {
              key: "resolved_at",
              header: t("resolvedAt"),
              cell: (r) => dateCell(r.resolved_at, orgTimeZone, tCommon("emDash")),
              filter: "none",
            },
          ]}
        />
      </SectionShell>
    </div>
  );
}

function SectionShell<T>({
  children,
}: {
  list: ReturnType<typeof useReportSection<T>>;
  children: ReactNode;
}) {
  return <div className="space-y-3">{children}</div>;
}
