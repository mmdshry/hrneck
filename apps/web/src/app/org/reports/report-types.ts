/** Analytics tabs plus the PDF archives tab (calendar, user reports, archive log). */
export type ReportTab =
  | "overview"
  | "company"
  | "users"
  | "campaigns"
  | "training"
  | "checklists"
  | "ticketing"
  | "archives";

export type ReportSection =
  | "company"
  | "users"
  | "org_users"
  | "campaigns"
  | "recipients"
  | "training"
  | "checklists"
  | "ticketing"
  | "exceptions";

export type PaginationMeta = {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
};

export type CampaignSummary = {
  campaigns: number;
  campaigns_running: number;
  recipients: number;
  opened: number;
  completed: number;
  no_action: number;
  opened_pct: number;
  completed_pct: number;
  no_action_pct: number;
  enrollments: number;
  active_org_users: number;
};

export type StatusSegments = Record<string, number>;

export type TrainingBlock = {
  assigned: number;
  in_progress: number;
  completed: number;
  total: number;
  completion_rate: number;
  by_status: StatusSegments;
  segments: StatusSegments;
};

export type ChecklistsBlock = {
  open: number;
  completed: number;
  cancelled: number;
  total: number;
  completion_rate: number;
  by_status: StatusSegments;
  segments: StatusSegments;
};

export type TicketingBlock = {
  open: number;
  resolved: number;
  sla_response_breached: number;
  sla_resolve_breached: number;
  segments: StatusSegments;
};

export type CampaignsPeopleBlock = {
  campaigns_running: number;
  opened_pct: number;
  completed_pct: number;
  no_action_pct: number;
  active_org_users: number;
  segments: StatusSegments;
};

export type OverviewBlocks = {
  training: TrainingBlock;
  checklists: ChecklistsBlock;
  ticketing: TicketingBlock;
  campaigns_people: CampaignsPeopleBlock;
};

export type DetailedOverview = {
  campaign: CampaignSummary;
  blocks: OverviewBlocks;
  counts: {
    users: number;
    org_users: number;
    groups: number;
    campaigns: number;
    enrollments: number;
    checklist_templates: number;
    checklist_instances: number;
    tickets_open: number;
    tickets_resolved: number;
  };
  company: CompanyPayload;
  training_by_status: Record<string, number>;
  checklists_by_status: Record<string, number>;
  ticketing: TicketingSummary;
  exceptions?: {
    rows: Array<{
      kind: string;
      person: string;
      email: string;
      manager: string;
      department: string;
      subject: string;
      detail: string;
      at: string | null;
      href: string | null;
    }>;
  };
  filters?: {
    groups: Array<{ id: number; name: string }>;
  };
};

export type CompanyPayload = {
  profile: {
    display_name: string | null;
    primary_color: string | null;
    timezone: string | null;
    logo_path: string | null;
    sending_domain: string | null;
    webhook_url: string | null;
    updated_at: string | null;
  };
  by_department: Array<{
    department: string;
    org_users: number;
    sent: number;
    opened: number;
    completed: number;
    no_action: number;
    opened_pct: number;
    completed_pct: number;
    no_action_pct: number;
  }>;
  by_group: Array<{
    id: number;
    name: string;
    org_users: number;
    source: string | null;
  }>;
  by_role: Array<{
    role: string;
    users: number;
  }>;
  performance?: {
    by_department: Array<Record<string, string | number>>;
  };
};

export type TicketingSummary = {
  total_open: number;
  total_resolved: number;
  sla_response_breached: number;
  sla_resolve_breached: number;
  by_stage: Record<string, number>;
  by_priority: Record<string, number>;
  by_desk: Record<string, number>;
};

export type ReportSharedFilters = {
  department_id?: string;
  group_id?: string;
  from?: string;
  to?: string;
};

export type SectionResponse<T> = {
  section: string;
  data: T[] | CompanyPayload;
  meta?: PaginationMeta;
  summary?: Record<string, unknown>;
};

/**
 * Analytics tab order for the Reporting screen. Labels are translated where the tabs render.
 * The archives tab is appended by `visibleReportTabs` and is gated by export permission.
 */
export const REPORT_TABS: ReportTab[] = [
  "overview",
  "company",
  "users",
  "campaigns",
  "training",
  "checklists",
  "ticketing",
];
