export type ExportOrgUser = { id: number; name: string; email: string };
export type ExportGroup = { id: number; name: string };
export type UserReportMode = "single" | "list";
export type UserReportPeriodType = "monthly" | "quarterly";

export type UserReportForm = {
  periodKey: string;
  mode: UserReportMode;
  orgUserSearch: string;
  selectedOrgUser: ExportOrgUser | null;
  groupId: string;
  includeTraining: boolean;
};

export function emptyUserReportForm(defaultPeriodKey: string): UserReportForm {
  return {
    periodKey: defaultPeriodKey,
    mode: "single",
    orgUserSearch: "",
    selectedOrgUser: null,
    groupId: "",
    includeTraining: true,
  };
}

/** Quarterly period keys contain "-Q"; every other key is monthly. */
export function periodTypeFor(periodKey: string): UserReportPeriodType {
  return periodKey.includes("-Q") ? "quarterly" : "monthly";
}

export function orgUserLabel(orgUser: ExportOrgUser): string {
  return orgUser.name === orgUser.email ? orgUser.email : `${orgUser.name} (${orgUser.email})`;
}

/**
 * Request body for a user report, or null when a single-user report has no user chosen.
 * Search text is UI-only and is not part of the body.
 */
export function userReportPayload(form: UserReportForm): Record<string, unknown> | null {
  const base = {
    scope: "user",
    period_type: periodTypeFor(form.periodKey),
    period_key: form.periodKey,
    include_training: form.includeTraining,
  };
  if (form.mode === "single") {
    if (form.selectedOrgUser === null) {
      return null;
    }
    return { ...base, mode: "single", org_user_id: form.selectedOrgUser.id };
  }
  return {
    ...base,
    mode: "list",
    group_id: form.groupId ? Number(form.groupId) : undefined,
  };
}

/** Every field is a primitive or the selected user object, which is replaced rather than mutated. */
export function isUserReportFormDirty(form: UserReportForm, initial: UserReportForm): boolean {
  return (Object.keys(form) as Array<keyof UserReportForm>).some(
    (key) => form[key] !== initial[key],
  );
}
