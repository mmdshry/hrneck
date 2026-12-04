"use client";

import type { RefObject } from "react";
import { useTranslations } from "next-intl";
import { AvatarUploader } from "@/components/ui/avatar-uploader";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { LocationSelect } from "@/components/ui/location-select";
import { formatRoleLabel } from "@/lib/role-label";
import { Select } from "@/components/ui/select";
import {
  PREFERRED_LANGUAGE_OPTIONS,
  type DepartmentOption,
  type OrgUser,
  type OrgUserFormState,
} from "./user-types";

/** Sets one field of the user form. */
export type PatchOrgUserField = <K extends keyof OrgUserFormState>(
  key: K,
  value: OrgUserFormState[K],
) => void;

export type RoleOption = { id: number; name: string };

/** Photo upload for an existing user. */
export type AvatarField = {
  endpoint: string;
  url: string | null;
  onChanged: (url: string | null) => void;
};

/** Sign-in fields, only shown when creating a user. */
export type CreateSignInFields = {
  password: string;
  onPasswordChange: (value: string) => void;
  /** Omit to hide the role field when the viewer cannot assign roles. */
  roleOptions?: RoleOption[];
  roleValue: string;
  onRoleChange: (value: string) => void;
};

export function useOrgUserStatusOptions() {
  const tCommon = useTranslations("common");
  return [
    { label: tCommon("active"), value: "active" },
    { label: tCommon("inactive"), value: "inactive" },
  ];
}

export function useEmploymentTypeOptions() {
  const t = useTranslations("org.users");
  return [
    { label: t("employmentTypeFullTime"), value: "full_time" },
    { label: t("employmentTypePartTime"), value: "part_time" },
    { label: t("employmentTypeContractor"), value: "contractor" },
    { label: t("employmentTypeIntern"), value: "intern" },
  ];
}

export function useRiskTierOptions() {
  const t = useTranslations("org.users");
  return [
    { label: t("riskTierUnknown"), value: "unknown" },
    { label: t("riskTierLow"), value: "low" },
    { label: t("riskTierMedium"), value: "medium" },
    { label: t("riskTierHigh"), value: "high" },
  ];
}

type IdentityStepProps = {
  form: OrgUserFormState;
  onPatch: PatchOrgUserField;
  emailRef: RefObject<HTMLInputElement | null>;
  passwordRef: RefObject<HTMLInputElement | null>;
  avatar?: AvatarField;
  createSignIn?: CreateSignInFields;
};

export function IdentityStep({
  form,
  onPatch,
  emailRef,
  passwordRef,
  avatar,
  createSignIn,
}: IdentityStepProps) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const tRoles = useTranslations("org.roles.roleLabels");
  return (
    <div className="space-y-4">
      {avatar ? (
        <div className="space-y-1">
          <Label>{tCommon("photo")}</Label>
          <AvatarUploader
            name={[form.first_name, form.last_name].filter(Boolean).join(" ")}
            email={form.email}
            avatarUrl={avatar.url}
            endpoint={avatar.endpoint}
            withTenant
            size="md"
            onChanged={avatar.onChanged}
          />
        </div>
      ) : null}
      <div className="space-y-1">
        <Label htmlFor="user-email">{tCommon("email")}</Label>
        <Input
          id="user-email"
          ref={emailRef}
          type="email"
          value={form.email}
          onChange={(e) => onPatch("email", e.target.value)}
          required
          autoFocus
        />
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-first-name">{tCommon("firstName")}</Label>
          <Input
            id="user-first-name"
            value={form.first_name}
            onChange={(e) => onPatch("first_name", e.target.value)}
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="user-last-name">{tCommon("lastName")}</Label>
          <Input
            id="user-last-name"
            value={form.last_name}
            onChange={(e) => onPatch("last_name", e.target.value)}
          />
        </div>
      </div>
      {createSignIn ? (
        <>
          <div className="space-y-1">
            <Label htmlFor="user-login-password">{t("loginPassword")}</Label>
            <Input
              id="user-login-password"
              ref={passwordRef}
              type="password"
              autoComplete="new-password"
              minLength={8}
              value={createSignIn.password}
              onChange={(e) => createSignIn.onPasswordChange(e.target.value)}
            />
            <p className="text-xs text-[var(--muted-foreground)]">{t("loginPasswordHint")}</p>
          </div>
          {createSignIn.roleOptions ? (
            <div className="space-y-1">
              <Label htmlFor="user-role">{tCommon("role")}</Label>
              <Select
                id="user-role"
                value={createSignIn.roleValue}
                onChange={(e) => createSignIn.onRoleChange(e.target.value)}
              >
                <option value="">{t("noRole")}</option>
                {createSignIn.roleOptions.map((role) => (
                  <option key={role.id} value={role.name}>
                    {formatRoleLabel(role.name, tRoles)}
                  </option>
                ))}
              </Select>
              <p className="text-xs text-[var(--muted-foreground)]">{t("roleHint")}</p>
            </div>
          ) : null}
        </>
      ) : null}
    </div>
  );
}

type EmploymentStepProps = {
  form: OrgUserFormState;
  onPatch: PatchOrgUserField;
  departments: DepartmentOption[];
  /** Users that can be picked as manager. The user being edited is excluded. */
  managers: OrgUser[];
};

export function EmploymentStep({ form, onPatch, departments, managers }: EmploymentStepProps) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const employmentTypeOptions = useEmploymentTypeOptions();
  return (
    <div className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-department">{tCommon("department")}</Label>
          <Select
            id="user-department"
            value={form.department_id}
            onChange={(e) => onPatch("department_id", e.target.value)}
          >
            <option value="">{t("noDepartment")}</option>
            {departments.map((department) => (
              <option key={department.id} value={String(department.id)}>
                {department.name}
              </option>
            ))}
          </Select>
        </div>
        <div className="space-y-1">
          <Label htmlFor="user-job-title">{tCommon("titleLabel")}</Label>
          <Input
            id="user-job-title"
            value={form.job_title}
            onChange={(e) => onPatch("job_title", e.target.value)}
          />
        </div>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-manager">{tCommon("manager")}</Label>
          <Select
            id="user-manager"
            value={form.manager_org_user_id}
            onChange={(e) => onPatch("manager_org_user_id", e.target.value)}
          >
            <option value="">{t("noManager")}</option>
            {managers.map((row) => (
              <option key={row.id} value={String(row.id)}>
                {[row.first_name, row.last_name].filter(Boolean).join(" ") || row.email} ({row.email})
              </option>
            ))}
          </Select>
        </div>
        <div className="space-y-1">
          <Label htmlFor="user-employment-type">{t("employmentType")}</Label>
          <Select
            id="user-employment-type"
            value={form.employment_type}
            onChange={(e) => onPatch("employment_type", e.target.value)}
          >
            <option value="">{t("notSet")}</option>
            {employmentTypeOptions.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </Select>
        </div>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-hire-date">{tCommon("hireDate")}</Label>
          <Input
            id="user-hire-date"
            type="date"
            value={form.hire_date}
            onChange={(e) => onPatch("hire_date", e.target.value)}
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="user-org-user-number">{tCommon("orgUserNumber")}</Label>
          <Input
            id="user-org-user-number"
            value={form.org_user_number}
            onChange={(e) => onPatch("org_user_number", e.target.value)}
          />
          <p className="text-xs text-[var(--muted-foreground)]">{t("orgUserNumberHint")}</p>
        </div>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-external-id">{tCommon("externalId")}</Label>
          <Input
            id="user-external-id"
            value={form.external_id}
            onChange={(e) => onPatch("external_id", e.target.value)}
          />
          <p className="text-xs text-[var(--muted-foreground)]">{t("externalIdHint")}</p>
        </div>
      </div>
    </div>
  );
}

type ContactStatusStepProps = {
  form: OrgUserFormState;
  onPatch: PatchOrgUserField;
  /** Account status is only editable for an existing user. */
  showStatus: boolean;
};

export function ContactStatusStep({ form, onPatch, showStatus }: ContactStatusStepProps) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const statusOptions = useOrgUserStatusOptions();
  return (
    <div className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-phone">{tCommon("phone")}</Label>
          <Input
            id="user-phone"
            value={form.phone}
            onChange={(e) => onPatch("phone", e.target.value)}
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="user-location">{tCommon("location")}</Label>
          <LocationSelect
            id="user-location"
            value={form.location}
            onChange={(next) => onPatch("location", next)}
          />
        </div>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="user-language">{t("preferredLanguage")}</Label>
          <Select
            id="user-language"
            value={form.preferred_language}
            onChange={(e) => onPatch("preferred_language", e.target.value)}
          >
            <option value="">{t("notSet")}</option>
            {PREFERRED_LANGUAGE_OPTIONS.map((option) => (
              <option key={option.code} value={option.code}>
                {option.label}
              </option>
            ))}
          </Select>
        </div>
        {showStatus ? (
          <div className="space-y-1">
            <Label htmlFor="user-status">{tCommon("status")}</Label>
            <Select
              id="user-status"
              value={form.status}
              onChange={(e) => onPatch("status", e.target.value)}
            >
              {statusOptions.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </Select>
          </div>
        ) : null}
      </div>
      <label className="flex items-center gap-2 text-sm">
        <input
          type="checkbox"
          checked={form.notification_opt_out}
          onChange={(e) => onPatch("notification_opt_out", e.target.checked)}
        />
        {t("optOutCampaignNotifications")}
      </label>
    </div>
  );
}
