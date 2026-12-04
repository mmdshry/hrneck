"use client";

import {
  AlertTriangle,
  BadgeCheck,
  BarChart3,
  BellOff,
  Calculator,
  CalendarClock,
  CalendarX,
  CircleCheck,
  CircleDashed,
  CircleHelp,
  CircleMinus,
  CircleX,
  ClipboardList,
  Clock,
  Gauge,
  GraduationCap,
  Library,
  ListChecks,
  LogIn,
  Megaphone,
  MousePointerClick,
  Network,
  PenLine,
  RotateCcw,
  Shield,
  ShieldAlert,
  ShieldBan,
  ShieldOff,
  Timer,
  UserCheck,
  UserPlus,
  UserX,
  Users,
  UsersRound,
  type LucideIcon,
} from "lucide-react";
import Link from "next/link";
import { useTranslations } from "next-intl";
import type { ReactNode } from "react";
import { Panel } from "@/components/ui/panel";

const COUNT_ICONS: Record<string, LucideIcon> = {
  unknown: CircleHelp,
  low: Shield,
  medium: Gauge,
  high: ShieldAlert,
  manual: PenLine,
  computed: Calculator,
  active: UserCheck,
  inactive: UserX,
  hired: UserPlus,
  no_action: CircleMinus,
  incomplete: CircleDashed,
  failed: CircleX,
  passed: CircleCheck,
  d0_7: Clock,
  d8_30: Clock,
  d31_plus: CalendarClock,
  d0_1: Clock,
  d1_3: Clock,
  d3_7: Clock,
  d7_plus: CalendarClock,
};

type Row = Record<string, unknown>;

function asRows(value: unknown): Row[] {
  return Array.isArray(value) ? (value as Row[]) : [];
}

function asRecord(value: unknown): Record<string, number> {
  if (value === null || typeof value !== "object" || Array.isArray(value)) return {};
  const result: Record<string, number> = {};
  for (const [key, item] of Object.entries(value)) {
    if (typeof item === "number") result[key] = item;
  }
  return result;
}

function text(value: unknown, dash: string): string {
  if (value === null || value === undefined || value === "") return dash;
  if (typeof value === "boolean") return value ? "1" : "0";
  return String(value);
}

function MiniTable({
  columns,
  rows,
}: {
  columns: Array<{ key: string; header: string }>;
  rows: Row[];
}) {
  const tCommon = useTranslations("common");
  if (rows.length === 0) {
    return <p className="text-sm text-[var(--muted-foreground)]">{tCommon("emDash")}</p>;
  }
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="text-left text-xs text-[var(--muted-foreground)]">
            {columns.map((column) => (
              <th key={column.key} className="px-2 py-1 font-medium">
                {column.header}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, index) => (
            <tr key={index} className="border-t border-[var(--border)]">
              {columns.map((column) => {
                const value = row[column.key];
                return (
                  <td key={column.key} className="px-2 py-1 align-top">
                    {column.key === "href" && typeof value === "string" ? (
                      <Link href={value} className="underline">
                        {value}
                      </Link>
                    ) : typeof row.href === "string" && column.key === "name" ? (
                      <Link href={row.href} className="underline">
                        {text(value, tCommon("emDash"))}
                      </Link>
                    ) : (
                      text(value, tCommon("emDash"))
                    )}
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Counts({ counts }: { counts: Record<string, number> }) {
  const t = useTranslations("org.reports");
  const entries = Object.entries(counts);
  if (entries.length === 0) return null;
  return (
    <dl className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
      {entries.map(([key, value]) => {
        const CountIcon = COUNT_ICONS[key];
        return (
          <div key={key} className="rounded-md bg-[var(--muted)]/50 px-3 py-2">
            <dt className="flex items-center gap-1.5 text-xs text-[var(--muted-foreground)]">
              {CountIcon ? <CountIcon className="h-3.5 w-3.5 shrink-0" aria-hidden="true" /> : null}
              {t.has(`insights.countLabels.${key}`)
                ? t(`insights.countLabels.${key}`)
                : key.replaceAll("_", " ")}
            </dt>
            <dd className="mt-0.5 text-sm font-medium tabular-nums">{value}</dd>
          </div>
        );
      })}
    </dl>
  );
}

function Block({
  title,
  note,
  icon: Icon,
  children,
}: {
  title: string;
  note?: string;
  icon: LucideIcon;
  children: ReactNode;
}) {
  return (
    <Panel className="space-y-2 p-4">
      <h3 className="flex items-center gap-2 text-sm font-medium">
        <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[var(--primary)]/10 text-[var(--primary)]">
          <Icon className="h-4 w-4" aria-hidden="true" />
        </span>
        {title}
      </h3>
      {note ? <p className="text-xs text-[var(--muted-foreground)]">{note}</p> : null}
      {children}
    </Panel>
  );
}

export function ReportSummaryPanels({
  summary,
}: {
  summary?: Record<string, unknown>;
}) {
  const t = useTranslations("org.reports");
  if (!summary) return null;
  const risk = summary.risk as Record<string, unknown> | undefined;
  const people = summary.people as Record<string, unknown> | undefined;
  const training = summary.outcomes ? summary : undefined;

  return (
    <div className="space-y-3">
      {risk ? <RiskPanel risk={risk} /> : null}
      {people ? <PeoplePanel people={people} /> : null}
      {Array.isArray(summary.mfa_off_admins) ? (
        <Block title={t("insights.mfaOffAdmins")} note={t("insights.mfaNote")} icon={ShieldOff}>
          <p className="text-sm tabular-nums">
            {t("insights.count", { count: String(summary.mfa_off_admins_count ?? summary.mfa_off_admins.length) })}
          </p>
          <MiniTable
            rows={asRows(summary.mfa_off_admins)}
            columns={[
              { key: "name", header: t("insights.person") },
              { key: "email", header: t("insights.email") },
              { key: "roles", header: t("insights.roles") },
            ]}
          />
        </Block>
      ) : null}
      {Array.isArray(summary.high_no_action) ? (
        <Block title={t("insights.highNoAction")} note={t("insights.highNoActionNote")} icon={Megaphone}>
          <MiniTable
            rows={asRows(summary.high_no_action)}
            columns={[
              { key: "name", header: t("insights.subject") },
              { key: "no_action_pct", header: t("noActionPct") },
              { key: "recipients", header: t("insights.assigned") },
              { key: "expires_at", header: t("insights.expires") },
            ]}
          />
        </Block>
      ) : null}
      {Array.isArray(summary.expired_incomplete) ? (
        <Block title={t("insights.expiredIncomplete")} icon={CalendarX}>
          <MiniTable
            rows={asRows(summary.expired_incomplete)}
            columns={[
              { key: "name", header: t("insights.subject") },
              { key: "completed", header: t("insights.passed") },
              { key: "recipients", header: t("insights.assigned") },
              { key: "expires_at", header: t("insights.expires") },
            ]}
          />
        </Block>
      ) : null}
      {training ? <TrainingPanel summary={summary} /> : null}
      {summary.age_buckets ? (
        <Block title={t("insights.checklistAge")} icon={ClipboardList}>
          <Counts counts={asRecord(summary.age_buckets)} />
          <p className="text-sm">
            {t("insights.notStarted")}: {text(summary.not_started, "0")} · {t("insights.cancelledInPeriod")}:{" "}
            {text(summary.cancelled_in_period, "0")}
          </p>
          <MiniTable
            rows={asRows(summary.empty_questions)}
            columns={[
              { key: "label", header: t("insights.emptyQuestions") },
              { key: "empty_count", header: t("insights.emptyCount") },
            ]}
          />
        </Block>
      ) : null}
      {summary.response_minutes ? <TicketPanel summary={summary} /> : null}
    </div>
  );
}

function RiskPanel({ risk }: { risk: Record<string, unknown> }) {
  const t = useTranslations("org.reports");
  return (
    <>
      <Block title={t("insights.riskDistribution")} icon={ShieldAlert}>
        <Counts counts={asRecord(risk.distribution)} />
        <Counts counts={asRecord(risk.by_source)} />
      </Block>
      <Block title={t("insights.highRiskStale")} note={t("insights.highRiskStaleNote")} icon={ShieldBan}>
        <p className="text-sm tabular-nums">{text(risk.high_without_recent_training_count, "0")}</p>
        <MiniTable
          rows={asRows(risk.high_without_recent_training)}
          columns={[
            { key: "name", header: t("insights.person") },
            { key: "department", header: t("insights.department") },
            { key: "risk_score", header: t("insights.score") },
            { key: "risk_tier", header: t("insights.tier") },
            { key: "risk_source", header: t("insights.source") },
            { key: "last_training_completed_at", header: t("insights.lastTraining") },
          ]}
        />
      </Block>
      <Block title={t("insights.riskDrivers")} note={t("insights.riskDriversNote")} icon={MousePointerClick}>
        <MiniTable
          rows={asRows(risk.drivers)}
          columns={[
            { key: "name", header: t("insights.person") },
            { key: "clicks", header: t("insights.clicks") },
            { key: "submits", header: t("insights.submits") },
            { key: "reports", header: t("insights.reportsFiled") },
          ]}
        />
        <MiniTable
          rows={asRows(risk.driver_events_by_month)}
          columns={[
            { key: "month", header: t("insights.month") },
            { key: "clicks", header: t("insights.clicks") },
            { key: "submits", header: t("insights.submits") },
            { key: "reports", header: t("insights.reportsFiled") },
          ]}
        />
      </Block>
    </>
  );
}

function PeoplePanel({ people }: { people: Record<string, unknown> }) {
  const t = useTranslations("org.reports");
  return (
    <>
      <Block title={t("insights.people")} note={t("insights.peopleNote")} icon={Users}>
        <Counts
          counts={{
            active: Number(people.active ?? 0),
            inactive: Number(people.inactive ?? 0),
            hired: Number(people.hired_in_period ?? 0),
          }}
        />
        <Counts counts={asRecord(people.by_location)} />
        <Counts counts={asRecord(people.by_employment_type)} />
      </Block>
      <Block title={t("insights.managerTeams")} icon={Network}>
        <MiniTable
          rows={asRows(people.manager_teams)}
          columns={[
            { key: "manager", header: t("insights.manager") },
            { key: "team_size", header: t("insights.teamSize") },
            { key: "passed_pct", header: t("insights.passedPct") },
            { key: "high_risk", header: t("insights.tier") },
            { key: "open_checklists", header: t("insights.openChecklists") },
          ]}
        />
      </Block>
      <Block title={t("insights.noLogin")} icon={LogIn}>
        <MiniTable
          rows={asRows(people.no_login)}
          columns={[
            { key: "name", header: t("insights.person") },
            { key: "email", header: t("insights.email") },
            { key: "department", header: t("insights.department") },
          ]}
        />
      </Block>
      <Block title={t("insights.optOut")} icon={BellOff}>
        <MiniTable
          rows={asRows(people.opt_out)}
          columns={[
            { key: "name", header: t("insights.person") },
            { key: "email", header: t("insights.email") },
          ]}
        />
      </Block>
    </>
  );
}

function TrainingPanel({ summary }: { summary: Record<string, unknown> }) {
  const t = useTranslations("org.reports");
  const outcomes = (summary.outcomes ?? {}) as Record<string, unknown>;
  const current = (outcomes.current ?? {}) as Record<string, unknown>;
  const deltas = asRecord(outcomes.deltas);
  return (
    <>
      <Block title={t("insights.outcomes")} note={t("insights.outcomesNote")} icon={GraduationCap}>
        <Counts counts={asRecord(current.counts)} />
        <Counts counts={deltas} />
        <MiniTable
          rows={asRows(summary.months)}
          columns={[
            { key: "label", header: t("insights.month") },
            { key: "assigned", header: t("insights.assigned") },
          ]}
        />
      </Block>
      <Block title={t("insights.remedial")} icon={RotateCcw}>
        <Counts counts={asRecord((summary.remedial as Record<string, unknown> | undefined)?.counts)} />
      </Block>
      <Block title={t("insights.overdue")} icon={CalendarClock}>
        <MiniTable
          rows={asRows(summary.overdue)}
          columns={[
            { key: "kind", header: t("insights.kind") },
            { key: "person", header: t("insights.person") },
            { key: "manager", header: t("insights.manager") },
            { key: "course", header: t("insights.subject") },
            { key: "expires_at", header: t("insights.expires") },
          ]}
        />
      </Block>
      <Block title={t("insights.quizzes")} icon={ListChecks}>
        <MiniTable
          rows={asRows((summary.quizzes as Record<string, unknown> | undefined)?.rows)}
          columns={[
            { key: "name", header: t("insights.person") },
            { key: "quiz", header: t("insights.subject") },
            { key: "score", header: t("insights.score") },
            { key: "passed", header: t("insights.passed") },
            { key: "attempts", header: t("insights.attempts") },
          ]}
        />
      </Block>
      <Block title={t("insights.attestationPending")} icon={BadgeCheck}>
        <p className="text-sm tabular-nums">
          {text((summary.attestation as Record<string, unknown> | undefined)?.pending_count, "0")}
        </p>
        <MiniTable
          rows={asRows((summary.attestation as Record<string, unknown> | undefined)?.rows)}
          columns={[
            { key: "name", header: t("insights.person") },
            { key: "course", header: t("insights.subject") },
          ]}
        />
      </Block>
      <Block title={t("insights.byCourse")} icon={Library}>
        <MiniTable
          rows={asRows(summary.by_course)}
          columns={[
            { key: "label", header: t("insights.subject") },
            { key: "assigned", header: t("insights.assigned") },
            { key: "passed", header: t("insights.passed") },
            { key: "failed", header: t("insights.failed") },
            { key: "no_action", header: t("noActionCount") },
          ]}
        />
      </Block>
      <Block title={t("insights.byGroup")} icon={UsersRound}>
        <MiniTable
          rows={asRows(summary.by_group)}
          columns={[
            { key: "label", header: t("insights.subject") },
            { key: "assigned", header: t("insights.assigned") },
            { key: "passed", header: t("insights.passed") },
            { key: "failed", header: t("insights.failed") },
          ]}
        />
      </Block>
    </>
  );
}

function TicketPanel({ summary }: { summary: Record<string, unknown> }) {
  const t = useTranslations("org.reports");
  const response = (summary.response_minutes ?? {}) as Record<string, unknown>;
  const resolve = (summary.resolve_minutes ?? {}) as Record<string, unknown>;
  return (
    <>
      <Block title={t("insights.responseTime")} note={t("insights.ticketNote")} icon={Timer}>
        <p className="text-sm">
          {t("insights.median")} {text(response.median, "—")} {t("insights.minutes")} · {t("insights.p90")}{" "}
          {text(response.p90, "—")}
        </p>
        <p className="text-sm">
          {t("insights.resolveTime")}: {t("insights.median")} {text(resolve.median, "—")} {t("insights.minutes")} ·{" "}
          {t("insights.p90")} {text(resolve.p90, "—")}
        </p>
        <p className="text-sm">
          {t("insights.createdInPeriod")}: {text(summary.created_in_period, "0")} · {t("insights.resolvedInPeriod")}:{" "}
          {text(summary.resolved_in_period, "0")}
        </p>
        <Counts counts={asRecord(summary.open_age)} />
      </Block>
      <Block title={t("insights.assigneeLoad")} icon={Users}>
        <MiniTable
          rows={asRows(summary.assignee_load)}
          columns={[
            { key: "assignee", header: t("insights.assignee") },
            { key: "pool", header: t("insights.pool") },
            { key: "open", header: t("insights.open") },
            { key: "breached", header: t("insights.breached") },
            { key: "oldest_days", header: t("insights.ageDays") },
          ]}
        />
      </Block>
    </>
  );
}

export type ExceptionRow = {
  kind: string;
  person: string;
  email: string;
  manager: string;
  department: string;
  subject: string;
  detail: string;
  at: string | null;
  href: string | null;
};

export function ExceptionQueue({ rows }: { rows: ExceptionRow[] }) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  return (
    <Block title={t("insights.exceptions")} note={t("insights.exceptionsNote")} icon={AlertTriangle}>
      {rows.length === 0 ? (
        <p className="text-sm text-[var(--muted-foreground)]">{t("noRows")}</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-xs text-[var(--muted-foreground)]">
                <th className="px-2 py-1 font-medium">{t("insights.kind")}</th>
                <th className="px-2 py-1 font-medium">{t("insights.person")}</th>
                <th className="px-2 py-1 font-medium">{t("insights.manager")}</th>
                <th className="px-2 py-1 font-medium">{t("insights.department")}</th>
                <th className="px-2 py-1 font-medium">{t("insights.subject")}</th>
                <th className="px-2 py-1 font-medium">{t("insights.detail")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row, index) => (
                <tr key={`${row.kind}-${row.email}-${index}`} className="border-t border-[var(--border)]">
                  <td className="px-2 py-1">{t(`insights.kinds.${row.kind}`)}</td>
                  <td className="px-2 py-1">
                    {row.href ? (
                      <Link href={row.href} className="underline">
                        {row.person || tCommon("emDash")}
                      </Link>
                    ) : (
                      row.person || tCommon("emDash")
                    )}
                  </td>
                  <td className="px-2 py-1">{row.manager || tCommon("emDash")}</td>
                  <td className="px-2 py-1">{row.department || tCommon("emDash")}</td>
                  <td className="px-2 py-1">{row.subject || tCommon("emDash")}</td>
                  <td className="px-2 py-1">{row.detail || tCommon("emDash")}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Block>
  );
}

export function PerformanceTable({
  rows,
}: {
  rows: Array<Record<string, string | number>>;
}) {
  const t = useTranslations("org.reports");
  return (
    <Block title={t("insights.departmentPerformance")} note={t("insights.performanceNote")} icon={BarChart3}>
      <MiniTable
        rows={rows}
        columns={[
          { key: "department", header: t("insights.department") },
          { key: "active_org_users", header: t("insights.active") },
          { key: "high_risk", header: t("insights.tier") },
          { key: "training_assigned", header: t("insights.assigned") },
          { key: "training_passed", header: t("insights.passed") },
          { key: "training_failed", header: t("insights.failed") },
          { key: "training_incomplete", header: t("insights.incomplete") },
          { key: "training_no_action", header: t("noActionCount") },
          { key: "phishing_sent", header: t("insights.phishingSent") },
          { key: "phishing_clicked", header: t("insights.clicks") },
          { key: "phishing_submitted", header: t("insights.submits") },
          { key: "phishing_reported", header: t("insights.reportsFiled") },
          { key: "checklists_open", header: t("insights.openChecklists") },
          { key: "checklists_completed", header: t("insights.completed") },
          { key: "tickets_open", header: t("insights.openTickets") },
          { key: "tickets_sla_breached", header: t("insights.breached") },
        ]}
      />
    </Block>
  );
}
