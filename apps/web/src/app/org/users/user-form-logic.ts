import { payloadFromForm, type OrgUserFormState } from "./user-types";

/** Role preselected on the add-user form, so a new user can sign in to the portal. */
export const DEFAULT_CREATE_ROLE = "learner";

/** Keeps the selected role only when the viewer may assign it; otherwise the user gets no role. */
export function resolveCreateRole(assignableRoleNames: readonly string[], selected: string): string {
  return assignableRoleNames.includes(selected) ? selected : "";
}

/** True when any field differs from the state the form opened with. */
export function isOrgUserFormDirty(form: OrgUserFormState, initial: OrgUserFormState): boolean {
  return (Object.keys(initial) as Array<keyof OrgUserFormState>).some(
    (key) => form[key] !== initial[key],
  );
}

/** Create request body: the shared form payload plus the optional create-only password and role. */
export function createOrgUserBody(
  form: OrgUserFormState,
  options: { password: string; roleName: string },
): Record<string, unknown> {
  return {
    ...payloadFromForm(form),
    ...(options.password ? { password: options.password } : {}),
    ...(options.roleName ? { roles: [options.roleName] } : {}),
  };
}
