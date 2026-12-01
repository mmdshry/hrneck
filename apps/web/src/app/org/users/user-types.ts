import { isAppLocale, localeOptions, normalizeLocale } from "@/i18n/config";

export type DepartmentOption = {
  id: number;
  name: string;
  is_active?: boolean;
};

export type OrgUserManager = {
  id: number;
  email: string;
  first_name?: string | null;
  last_name?: string | null;
};

export type OrgUser = {
  id: number;
  email: string;
  first_name?: string | null;
  last_name?: string | null;
  department?: string | null;
  department_id?: number | null;
  job_title?: string | null;
  manager_org_user_id?: number | null;
  manager?: OrgUserManager | null;
  hire_date?: string | null;
  org_user_number?: string | null;
  phone?: string | null;
  location?: string | null;
  employment_type?: string | null;
  preferred_language?: string | null;
  status?: string | null;
  external_id?: string | null;
  avatar_path?: string | null;
  avatar_url?: string | null;
  risk_score?: number | null;
  risk_tier?: string | null;
  risk_source?: string | null;
  risk_updated_at?: string | null;
  last_training_completed_at?: string | null;
  notification_opt_out?: boolean | null;
  joined_via?: string | null;
  user_id?: number | null;
  /** Role names of the linked login in this organization (empty when it has none or no login). */
  account_roles?: string[] | null;
  groups?: Array<{ id: number; name: string }>;
};

export type OrgUserFormState = {
  email: string;
  first_name: string;
  last_name: string;
  department_id: string;
  job_title: string;
  manager_org_user_id: string;
  hire_date: string;
  org_user_number: string;
  phone: string;
  location: string;
  employment_type: string;
  preferred_language: string;
  external_id: string;
  notification_opt_out: boolean;
  status: string;
};

export const PREFERRED_LANGUAGE_OPTIONS = localeOptions;

export const CSV_HEADERS =
  "email,first_name,last_name,department,job_title,org_user_number,phone,location,employment_type,hire_date,manager_email,preferred_language,external_id";

export function languageLabel(code: string | null | undefined): string {
  if (!code) {
    return "—";
  }
  const normalized = isAppLocale(code) ? code : normalizeLocale(code);
  return localeOptions.find((option) => option.code === normalized)?.label ?? normalized;
}

export function emptyOrgUserForm(): OrgUserFormState {
  return {
    email: "",
    first_name: "",
    last_name: "",
    department_id: "",
    job_title: "",
    manager_org_user_id: "",
    hire_date: "",
    org_user_number: "",
    phone: "",
    location: "",
    employment_type: "",
    preferred_language: "",
    external_id: "",
    notification_opt_out: false,
    status: "active",
  };
}

export function formFromOrgUser(orgUser: OrgUser): OrgUserFormState {
  const language = orgUser.preferred_language?.trim() ?? "";
  return {
    email: orgUser.email ?? "",
    first_name: orgUser.first_name ?? "",
    last_name: orgUser.last_name ?? "",
    department_id: orgUser.department_id != null ? String(orgUser.department_id) : "",
    job_title: orgUser.job_title ?? "",
    manager_org_user_id: orgUser.manager_org_user_id != null ? String(orgUser.manager_org_user_id) : "",
    hire_date: orgUser.hire_date ? String(orgUser.hire_date).slice(0, 10) : "",
    org_user_number: orgUser.org_user_number ?? "",
    phone: orgUser.phone ?? "",
    location: orgUser.location ?? "",
    employment_type: orgUser.employment_type ?? "",
    preferred_language: language
      ? isAppLocale(language)
        ? language
        : normalizeLocale(language)
      : "",
    external_id: orgUser.external_id ?? "",
    notification_opt_out: Boolean(orgUser.notification_opt_out),
    status: orgUser.status ?? "active",
  };
}

export function payloadFromForm(form: OrgUserFormState, options?: { includeStatus?: boolean }) {
  const body: Record<string, unknown> = {
    email: form.email.trim(),
    first_name: form.first_name.trim() || null,
    last_name: form.last_name.trim() || null,
    department_id: form.department_id ? Number(form.department_id) : null,
    job_title: form.job_title.trim() || null,
    manager_org_user_id: form.manager_org_user_id ? Number(form.manager_org_user_id) : null,
    hire_date: form.hire_date || null,
    org_user_number: form.org_user_number.trim() || null,
    phone: form.phone.trim() || null,
    location: form.location.trim() || null,
    employment_type: form.employment_type || null,
    preferred_language: form.preferred_language.trim() || null,
    external_id: form.external_id.trim() || null,
    notification_opt_out: form.notification_opt_out,
  };

  if (options?.includeStatus) {
    body.status = form.status || "active";
  }

  return body;
}
