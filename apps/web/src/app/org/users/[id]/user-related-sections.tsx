"use client";

import { ClipboardList, GraduationCap, Library, Send, Ticket, type LucideIcon } from "lucide-react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useState } from "react";
import type { ChecklistInstance, ChecklistPack, ChecklistTemplate } from "@/app/org/checklists/checklist-types";
import type { EnrollmentRow } from "@/app/org/training/training-shared";
import { Button } from "@/components/ui/button";
import { DataTable, type DataTableColumn } from "@/components/ui/data-table";
import { LinkButton } from "@/components/ui/link-button";
import { hasAnyPermission, hasPermission, type SessionUser } from "@/lib/session";
import { ConnectChecklistDialog } from "./connect-checklist-dialog";

const TRAINING_PERMISSIONS = ["org.training.view", "org.training.manage"] as const;
const CAMPAIGN_PERMISSIONS = ["org.campaigns.view", "org.campaigns.manage"] as const;
const CHECKLIST_PERMISSIONS = [
  "org.checklists.view",
  "org.checklists.fill",
  "org.checklists.manage",
] as const;

export type UserCampaign = {
  id: number;
  name: string;
  status: string;
  recipients?: Array<{ org_user_id: number; status: string }>;
};

export type UserTicket = {
  id: number;
  number: string;
  summary: string;
  stage?: { name?: string | null } | null;
  priority?: { name?: string | null } | null;
};

type UserCourseRow = {
  id: number;
  title: string;
  enrollmentCount: number;
  latestStatus: string;
};

type UserRelatedSectionsProps = {
  orgUserId: number;
  session: SessionUser | null;
  enrollments: EnrollmentRow[];
  campaigns: UserCampaign[];
  tickets: UserTicket[];
  instances: ChecklistInstance[];
  templates: ChecklistTemplate[];
  packs: ChecklistPack[];
  onConnected: () => void | Promise<void>;
};

function SectionHeading({ icon: Icon, title }: { icon: LucideIcon; title: string }) {
  return (
    <h2 className="flex items-center gap-2 text-xl font-medium text-[var(--foreground)]">
      <Icon className="size-5 text-[var(--muted-foreground)]" aria-hidden />
      {title}
    </h2>
  );
}

function CourseTitleLink({ id, title }: { id: number; title: string }) {
  return (
    <Link href={`/org/courses?course=${id}`} className="underline-offset-2 hover:underline">
      {title}
    </Link>
  );
}

function distinctCourses(enrollments: EnrollmentRow[]): UserCourseRow[] {
  const byCourse = new Map<number, UserCourseRow>();
  for (const enrollment of enrollments) {
    const course = enrollment.course;
    if (!course) continue;
    const existing = byCourse.get(course.id);
    if (!existing) {
      byCourse.set(course.id, {
        id: course.id,
        title: course.title,
        enrollmentCount: 1,
        latestStatus: enrollment.status,
      });
      continue;
    }
    existing.enrollmentCount += 1;
  }
  return [...byCourse.values()];
}

function completedOn(value: string | null | undefined, emDash: string): string {
  if (!value) return emDash;
  return String(value).slice(0, 10);
}

export function UserRelatedSections({
  orgUserId,
  session,
  enrollments,
  campaigns,
  tickets,
  instances,
  templates,
  packs,
  onConnected,
}: UserRelatedSectionsProps) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const tNav = useTranslations("nav");
  const [connectOpen, setConnectOpen] = useState(false);

  const canViewTraining = hasAnyPermission(session, TRAINING_PERMISSIONS);
  const canViewCampaigns = hasAnyPermission(session, CAMPAIGN_PERMISSIONS);
  const canViewChecklists = hasAnyPermission(session, CHECKLIST_PERMISSIONS);
  const canManageChecklists = hasPermission(session, "org.checklists.manage");
  const canViewTickets = hasPermission(session, "org.ticketing.tickets");
  const courses = distinctCourses(enrollments);
  const emDash = tCommon("emDash");

  const checklistStatusOptions = [
    { label: tCommon("notStarted"), value: "not_started" },
    { label: tCommon("inProgress"), value: "in_progress" },
    { label: tCommon("completed"), value: "completed" },
    { label: tCommon("cancelled"), value: "cancelled" },
  ];

  const trainingColumns: Array<DataTableColumn<EnrollmentRow>> = [
    {
      id: "course",
      header: tNav("courses"),
      sticky: true,
      filterValue: (row) => row.course?.title ?? "",
      cell: (row) =>
        row.course ? (
          <CourseTitleLink id={row.course.id} title={row.course.title} />
        ) : (
          emDash
        ),
    },
    {
      id: "status",
      header: tCommon("status"),
      accessorKey: "status",
      cell: (row) => row.status,
    },
    {
      id: "progress",
      header: tCommon("progress"),
      filter: "none",
      filterValue: (row) => row.progress,
      cell: (row) => `${row.progress}%`,
    },
    {
      id: "completed_at",
      header: t("completedAt"),
      filter: "none",
      filterValue: (row) => row.completed_at ?? "",
      cell: (row) => completedOn(row.completed_at, emDash),
    },
  ];

  const courseColumns: Array<DataTableColumn<UserCourseRow>> = [
    {
      id: "title",
      header: tCommon("titleLabel"),
      accessorKey: "title",
      sticky: true,
      cell: (row) => <CourseTitleLink id={row.id} title={row.title} />,
    },
    {
      id: "enrollmentCount",
      header: t("enrollmentCount"),
      filter: "none",
      filterValue: (row) => row.enrollmentCount,
      cell: (row) => row.enrollmentCount,
    },
    {
      id: "latestStatus",
      header: t("latestStatus"),
      accessorKey: "latestStatus",
      cell: (row) => row.latestStatus,
    },
  ];

  const campaignColumns: Array<DataTableColumn<UserCampaign>> = [
    {
      id: "name",
      header: tCommon("name"),
      accessorKey: "name",
      sticky: true,
      cell: (row) => row.name,
    },
    {
      id: "status",
      header: tCommon("status"),
      accessorKey: "status",
      cell: (row) => row.status,
    },
    {
      id: "recipient",
      header: t("recipientStatus"),
      filter: "none",
      enableSorting: false,
      filterValue: (row) =>
        row.recipients?.find((recipient) => recipient.org_user_id === orgUserId)?.status ?? "",
      cell: (row) =>
        row.recipients?.find((recipient) => recipient.org_user_id === orgUserId)?.status || emDash,
    },
  ];

  const checklistColumns: Array<DataTableColumn<ChecklistInstance>> = [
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
      filterOptions: checklistStatusOptions,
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
        <LinkButton href={`/org/checklists/instances/${row.id}`} variant="outline" size="compact">
          {tCommon("fillReview")}
        </LinkButton>
      ),
    },
  ];

  const ticketColumns: Array<DataTableColumn<UserTicket>> = [
    {
      id: "number",
      header: tCommon("number"),
      accessorKey: "number",
      sticky: true,
      cell: (row) => (
        <Link
          href={`/org/ticketing/tickets/${row.id}`}
          className="underline-offset-2 hover:underline"
        >
          {row.number}
        </Link>
      ),
    },
    {
      id: "summary",
      header: tCommon("summary"),
      accessorKey: "summary",
      cell: (row) => row.summary,
    },
    {
      id: "stage",
      header: tCommon("stage"),
      filterValue: (row) => row.stage?.name ?? "",
      cell: (row) => row.stage?.name || emDash,
    },
    {
      id: "priority",
      header: tCommon("priority"),
      filterValue: (row) => row.priority?.name ?? "",
      cell: (row) => row.priority?.name || emDash,
    },
  ];

  return (
    <>
      {canViewTraining ? (
        <section className="space-y-3">
          <SectionHeading icon={GraduationCap} title={tNav("training")} />
          <DataTable
            mode="client"
            caption={tNav("training")}
            columns={trainingColumns}
            rows={enrollments}
            getRowId={(row) => row.id}
            emptyTitle={t("noTrainingYet")}
            emptyDescription={t("noTrainingHint")}
          />
        </section>
      ) : null}

      {canViewTraining ? (
        <section className="space-y-3">
          <SectionHeading icon={Library} title={tNav("courses")} />
          <DataTable
            mode="client"
            caption={tNav("courses")}
            columns={courseColumns}
            rows={courses}
            getRowId={(row) => row.id}
            emptyTitle={t("noCoursesYet")}
            emptyDescription={t("noCoursesHint")}
          />
        </section>
      ) : null}

      {canViewCampaigns ? (
        <section className="space-y-3">
          <SectionHeading icon={Send} title={tNav("campaigns")} />
          <DataTable
            mode="client"
            caption={tNav("campaigns")}
            columns={campaignColumns}
            rows={campaigns}
            getRowId={(row) => row.id}
            emptyTitle={t("noCampaignsYet")}
            emptyDescription={t("noCampaignsHint")}
          />
        </section>
      ) : null}

      {canViewChecklists ? (
        <section className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <SectionHeading icon={ClipboardList} title={tNav("checklists")} />
            {canManageChecklists ? (
              <Button type="button" variant="secondary" onClick={() => setConnectOpen(true)}>
                {t("connectChecklist")}
              </Button>
            ) : null}
          </div>
          <DataTable
            mode="client"
            caption={tNav("checklists")}
            columns={checklistColumns}
            rows={instances}
            getRowId={(row) => row.id}
            emptyTitle={t("noChecklistsYet")}
            emptyDescription={t("noChecklistsHint")}
          />
          {connectOpen ? (
            <ConnectChecklistDialog
              orgUserId={orgUserId}
              templates={templates}
              packs={packs}
              onClose={() => setConnectOpen(false)}
              onConnected={onConnected}
            />
          ) : null}
        </section>
      ) : null}

      {canViewTickets ? (
        <section className="space-y-3">
          <SectionHeading icon={Ticket} title={tNav("ticketing")} />
          <DataTable
            mode="client"
            caption={tNav("ticketing")}
            columns={ticketColumns}
            rows={tickets}
            getRowId={(row) => row.id}
            emptyTitle={t("noTicketsYet")}
            emptyDescription={t("noTicketsHint")}
          />
        </section>
      ) : null}
    </>
  );
}
