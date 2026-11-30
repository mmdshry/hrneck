import { describe, expect, it } from "vitest";
import { displayRoleName, fallbackRoleLabel, formatRoleLabel } from "./role-label";

describe("role labels", () => {
  it("maps built-in role ids to human labels", () => {
    expect(fallbackRoleLabel("org_admin")).toBe("Org Admin");
    expect(fallbackRoleLabel("hr_manager")).toBe("HR Manager");
    expect(fallbackRoleLabel("learner")).toBe("Learner");
    expect(fallbackRoleLabel("platform_super_admin")).toBe("Platform Super Admin");
    expect(fallbackRoleLabel("platform_agent")).toBe("Platform Agent");
  });

  it("title-cases a custom role id", () => {
    expect(fallbackRoleLabel("security_analyst")).toBe("Security Analyst");
  });

  it("uses the translator for known roles and the fallback for custom ones", () => {
    const translate = (key: string) => `t:${key}`;
    expect(formatRoleLabel("hr_manager", translate)).toBe("t:hrManager");
    expect(formatRoleLabel("security_analyst", translate)).toBe("Security Analyst");
  });

  it("prefers an operator role over learner", () => {
    expect(displayRoleName(["learner", "hr_manager"])).toBe("hr_manager");
    expect(displayRoleName(["learner"])).toBe("learner");
    expect(displayRoleName([])).toBe("");
    expect(displayRoleName(null)).toBe("");
  });
});
