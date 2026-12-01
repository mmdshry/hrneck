import { describe, expect, it } from "vitest";
import {
  createOrgUserBody,
  isOrgUserFormDirty,
  resolveCreateRole,
} from "./user-form-logic";
import { emptyOrgUserForm, type OrgUserFormState } from "./user-types";

describe("resolveCreateRole", () => {
  it("keeps the selected role when the viewer can assign it", () => {
    expect(resolveCreateRole(["learner", "manager"], "manager")).toBe("manager");
  });

  it("drops the selection when the role is not assignable", () => {
    expect(resolveCreateRole(["manager"], "learner")).toBe("");
  });
});

describe("isOrgUserFormDirty", () => {
  it("is clean when nothing differs from the opening state", () => {
    const initial = emptyOrgUserForm();

    expect(isOrgUserFormDirty({ ...initial }, initial)).toBe(false);
  });

  it("is dirty when any field differs from the opening state", () => {
    const initial = emptyOrgUserForm();

    expect(isOrgUserFormDirty({ ...initial, job_title: "Analyst" }, initial)).toBe(true);
  });
});

describe("createOrgUserBody", () => {
  const form: OrgUserFormState = { ...emptyOrgUserForm(), email: " ana@example.test " };

  it("sends the shared payload without status, password or roles when unset", () => {
    const body = createOrgUserBody(form, { password: "", roleName: "" });

    expect(body.email).toBe("ana@example.test");
    expect(body).not.toHaveProperty("status");
    expect(body).not.toHaveProperty("password");
    expect(body).not.toHaveProperty("roles");
  });

  it("adds the password and role when provided", () => {
    const body = createOrgUserBody(form, { password: "secret123", roleName: "learner" });

    expect(body.password).toBe("secret123");
    expect(body.roles).toEqual(["learner"]);
  });
});
