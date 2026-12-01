import { describe, expect, it } from "vitest";
import { REPORT_TABS } from "@/app/org/reports/report-types";
import {
  canViewAnalytics,
  defaultReportTab,
  visibleReportTabs,
} from "./report-tabs";

describe("visibleReportTabs", () => {
  it("shows every analytics tab and no PDF tab for view-only access", () => {
    expect(visibleReportTabs(["org.reports.view"])).toEqual(REPORT_TABS);
  });

  it("shows only the PDF tab for export-only access", () => {
    expect(visibleReportTabs(["org.reports.export"])).toEqual(["archives"]);
  });

  it("shows analytics followed by the PDF tab when the user holds both", () => {
    const tabs = visibleReportTabs(["org.reports.export", "org.reports.view"]);

    expect(tabs).toEqual([...REPORT_TABS, "archives"]);
  });

  it("shows nothing without a reporting permission", () => {
    expect(visibleReportTabs(["org.training.view"])).toEqual([]);
    expect(visibleReportTabs([])).toEqual([]);
  });
});

describe("defaultReportTab", () => {
  it("opens the overview when analytics are available", () => {
    expect(defaultReportTab(["org.reports.view"])).toBe("overview");
    expect(defaultReportTab(["org.reports.view", "org.reports.export"])).toBe("overview");
  });

  it("opens the PDF tab for export-only users so they never hit analytics", () => {
    expect(defaultReportTab(["org.reports.export"])).toBe("archives");
  });

  it("returns null without a reporting permission", () => {
    expect(defaultReportTab([])).toBeNull();
  });
});

describe("canViewAnalytics", () => {
  it("is true only with the view permission", () => {
    expect(canViewAnalytics(["org.reports.view"])).toBe(true);
    expect(canViewAnalytics(["org.reports.export"])).toBe(false);
    expect(canViewAnalytics([])).toBe(false);
  });
});
