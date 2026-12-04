import { describe, expect, it } from "vitest";
import type { SessionUser } from "@/lib/session";
import { visibleOrgNav } from "./org-nav";

function user(permissions: string[]): SessionUser {
  return {
    id: 1,
    name: "Member",
    email: "member@itneck.test",
    tenant_id: "itneck",
    roles: ["custom"],
    permissions,
    is_platform_staff: false,
  };
}

function href(permissions: string[], label: string): string | undefined {
  return visibleOrgNav(user(permissions)).find((item) => item.label === label)?.href;
}

describe("visibleOrgNav destinations", () => {
  it("sends fill-only checklist users to instances", () => {
    expect(href(["org.checklists.fill"], "Checklists")).toBe("/org/checklists/instances");
  });

  it("keeps checklist viewers and managers on the template library", () => {
    expect(href(["org.checklists.view", "org.checklists.fill"], "Checklists")).toBe(
      "/org/checklists",
    );
    expect(href(["org.checklists.manage"], "Checklists")).toBe("/org/checklists");
  });

  it("keeps ticket workers on the queue even when they also administer ticketing", () => {
    expect(href(["org.ticketing.tickets", "org.ticketing.admin"], "Ticketing")).toBe(
      "/org/ticketing",
    );
  });

  it("sends a ticketing admin without the queue to email settings", () => {
    expect(href(["org.ticketing.admin"], "Ticketing")).toBe("/org/ticketing/email");
  });

  it("sends a ticketing reporter without the queue to ticketing reports", () => {
    expect(href(["org.ticketing.reports"], "Ticketing")).toBe("/org/ticketing/reports");
  });
});
