import { REPORT_TABS, type ReportTab } from "@/app/org/reports/report-types";

/** Analytics tabs and the summary/detailed APIs behind them need this permission. */
export const REPORTS_VIEW_PERMISSION = "org.reports.view";

/** The PDF archives tab (calendar, user reports, archive log) needs this permission. */
export const REPORTS_EXPORT_PERMISSION = "org.reports.export";

/**
 * Tabs the user may open, in display order. Analytics tabs need view access;
 * the archives tab needs export access. A user with neither gets no tabs.
 */
export function visibleReportTabs(permissions: readonly string[]): ReportTab[] {
  const tabs: ReportTab[] = [];
  if (permissions.includes(REPORTS_VIEW_PERMISSION)) {
    tabs.push(...REPORT_TABS);
  }
  if (permissions.includes(REPORTS_EXPORT_PERMISSION)) {
    tabs.push("archives");
  }
  return tabs;
}

/** First tab the user can open, or null when they hold neither reporting permission. */
export function defaultReportTab(permissions: readonly string[]): ReportTab | null {
  return visibleReportTabs(permissions)[0] ?? null;
}

/** Whether the page may load the summary, detailed analytics, schedules and the reports live topic. */
export function canViewAnalytics(permissions: readonly string[]): boolean {
  return permissions.includes(REPORTS_VIEW_PERMISSION);
}
