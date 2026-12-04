import { describe, expect, it } from "vitest";
import {
  filterSupportForTab,
  sharedFiltersForTab,
} from "./report-filter-support";
import type { ReportTab } from "./report-types";

const ALL_TABS: ReportTab[] = [
  "overview",
  "company",
  "users",
  "campaigns",
  "training",
  "checklists",
  "ticketing",
];

const DATED_TABS: ReportTab[] = [
  "overview",
  "company",
  "users",
  "campaigns",
  "training",
  "checklists",
  "ticketing",
];

const GROUP_TABS: ReportTab[] = [
  "overview",
  "company",
  "users",
  "training",
  "checklists",
  "ticketing",
];

const ALL_FILTERS = {
  department_id: "7",
  group_id: "3",
  from: "2026-01-01",
  to: "2026-03-31",
};

describe("filterSupportForTab", () => {
  it("supports the department filter on every tab", () => {
    for (const tab of ALL_TABS) {
      expect(filterSupportForTab(tab).department, tab).toBe(true);
    }
  });

  it("applies no shared filter on the PDF archives tab", () => {
    expect(filterSupportForTab("archives")).toEqual({
      department: false,
      dateRange: false,
      group: false,
    });
  });

  it("supports the date range on every analytics tab", () => {
    for (const tab of DATED_TABS) {
      expect(filterSupportForTab(tab).dateRange, tab).toBe(true);
    }
  });

  it("supports the group filter except on campaigns", () => {
    for (const tab of GROUP_TABS) {
      expect(filterSupportForTab(tab).group, tab).toBe(true);
    }
    expect(filterSupportForTab("campaigns").group).toBe(false);
  });
});

describe("sharedFiltersForTab", () => {
  it("sends the full filter set on a tab that uses every filter", () => {
    expect(sharedFiltersForTab("overview", ALL_FILTERS)).toEqual(ALL_FILTERS);
  });

  it("drops the group filter on campaigns", () => {
    expect(sharedFiltersForTab("campaigns", ALL_FILTERS)).toEqual({
      department_id: "7",
      from: "2026-01-01",
      to: "2026-03-31",
    });
  });

  it("sends nothing when no filter is set", () => {
    expect(sharedFiltersForTab("overview", {})).toEqual({});
  });

  it("omits empty values instead of sending blank filters", () => {
    expect(
      sharedFiltersForTab("overview", { department_id: "", from: "2026-01-01" }),
    ).toEqual({ from: "2026-01-01" });
  });
});
