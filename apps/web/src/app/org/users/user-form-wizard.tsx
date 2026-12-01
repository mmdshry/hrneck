"use client";

import { useEffect, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import { useWizardLabels } from "@/components/ui/use-wizard-labels";
import { WizardDialog, type WizardStep } from "@/components/ui/wizard-dialog";
import { api, ensureCsrf } from "@/lib/api";
import { paginationQuery, parsePaginatedResponse } from "@/lib/pagination";
import { resolveTenant } from "@/lib/tenant";
import { toastError, toastSuccess } from "@/lib/toast";
import {
  DEFAULT_CREATE_ROLE,
  createOrgUserBody,
  isOrgUserFormDirty,
  resolveCreateRole,
} from "./user-form-logic";
import {
  ContactStatusStep,
  EmploymentStep,
  IdentityStep,
  type AvatarField,
  type CreateSignInFields,
  type RoleOption,
} from "./user-form-steps";
import {
  emptyOrgUserForm,
  formFromOrgUser,
  payloadFromForm,
  type DepartmentOption,
  type OrgUser,
  type OrgUserFormState,
} from "./user-types";

type OrgUserFormWizardProps = {
  /** User to edit. Null starts the create flow. */
  orgUser: OrgUser | null;
  /** Roles the viewer may give a new user's sign-in. Omit to hide the role field. */
  roleOptions?: RoleOption[];
  onClose: () => void;
  /** Called with the saved user after a successful save. */
  onSaved: (saved: OrgUser) => void | Promise<void>;
  /** Edit only: reports a new photo so the caller can update its list. Enables the photo field. */
  onAvatarChanged?: (orgUserId: number, avatarUrl: string | null) => void;
};

async function loadFormOptions(): Promise<{ departments: DepartmentOption[]; managers: OrgUser[] }> {
  const tenant = resolveTenant();
  const [deptRes, mgrRes] = await Promise.all([
    api(`/api/v1/org/departments?${paginationQuery(1, 500, { active_only: "1" })}`, { tenant }),
    api(`/api/v1/org/users?${paginationQuery(1, 500)}`, { tenant }),
  ]);
  const departments = parsePaginatedResponse<DepartmentOption>(deptRes, 500);
  const managers = parsePaginatedResponse<OrgUser>(mgrRes, 500);
  return {
    departments: departments.data.filter((department) => department.is_active !== false),
    managers: managers.data,
  };
}

/**
 * Creates or edits one user with the same three steps and validation on both
 * the users list and the user detail page. Mounted only while open, so every
 * session starts from fresh form state.
 */
export function OrgUserFormWizard({
  orgUser,
  roleOptions,
  onClose,
  onSaved,
  onAvatarChanged,
}: OrgUserFormWizardProps) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const labels = useWizardLabels({ submit: orgUser ? tCommon("saveChanges") : t("addOrgUser") });
  const [initialForm] = useState<OrgUserFormState>(() =>
    orgUser ? formFromOrgUser(orgUser) : emptyOrgUserForm(),
  );
  const [form, setForm] = useState<OrgUserFormState>(initialForm);
  const [createPassword, setCreatePassword] = useState("");
  const [createRole, setCreateRole] = useState(DEFAULT_CREATE_ROLE);
  const [avatarUrl, setAvatarUrl] = useState<string | null>(orgUser?.avatar_url ?? null);
  const [departments, setDepartments] = useState<DepartmentOption[]>([]);
  const [managers, setManagers] = useState<OrgUser[]>([]);
  const [saving, setSaving] = useState(false);
  const emailRef = useRef<HTMLInputElement>(null);
  const passwordRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    let cancelled = false;
    void loadFormOptions()
      .then((options) => {
        if (cancelled) return;
        setDepartments(options.departments);
        setManagers(options.managers);
      })
      .catch((err: unknown) => {
        toastError(err instanceof Error ? err.message : t("failedFormOptions"));
      });
    return () => {
      cancelled = true;
    };
  }, [t]);

  function patchForm<K extends keyof OrgUserFormState>(key: K, value: OrgUserFormState[K]) {
    setForm((prev) => ({ ...prev, [key]: value }));
  }

  const managerChoices = managers.filter((row) => row.id !== orgUser?.id);
  const createRoleName = roleOptions
    ? resolveCreateRole(roleOptions.map((role) => role.name), createRole)
    : "";
  const isDirty =
    createPassword !== "" ||
    createRole !== DEFAULT_CREATE_ROLE ||
    isOrgUserFormDirty(form, initialForm);

  /** Uses the inputs' native constraints: a required, well-formed email and, when set, a password of 8+ characters. */
  function validateIdentity(): boolean {
    const emailValid = emailRef.current?.reportValidity() ?? false;
    return emailValid && (passwordRef.current?.reportValidity() ?? true);
  }

  const avatar: AvatarField | undefined =
    orgUser && onAvatarChanged
      ? {
          endpoint: `/api/v1/org/users/${orgUser.id}/avatar`,
          url: avatarUrl,
          onChanged: (url) => {
            setAvatarUrl(url);
            onAvatarChanged(orgUser.id, url);
          },
        }
      : undefined;

  const createSignIn: CreateSignInFields | undefined = orgUser
    ? undefined
    : {
        password: createPassword,
        onPasswordChange: setCreatePassword,
        roleOptions,
        roleValue: createRoleName,
        onRoleChange: setCreateRole,
      };

  const steps: WizardStep[] = [
    {
      id: "identity",
      title: t("stepIdentity"),
      description: orgUser ? t("editOrgUserDescription") : t("createOrgUserDescription"),
      validate: validateIdentity,
      render: () => (
        <IdentityStep
          form={form}
          onPatch={patchForm}
          emailRef={emailRef}
          passwordRef={passwordRef}
          avatar={avatar}
          createSignIn={createSignIn}
        />
      ),
    },
    {
      id: "employment",
      title: t("stepEmployment"),
      description: t("stepEmploymentHint"),
      render: () => (
        <EmploymentStep
          form={form}
          onPatch={patchForm}
          departments={departments}
          managers={managerChoices}
        />
      ),
    },
    {
      id: "contact",
      title: t("stepContact"),
      description: t("stepContactHint"),
      render: () => (
        <ContactStatusStep form={form} onPatch={patchForm} showStatus={orgUser !== null} />
      ),
    },
  ];

  async function save() {
    setSaving(true);
    try {
      await ensureCsrf();
      let saved: OrgUser;
      if (orgUser) {
        const res = await api<{ data: OrgUser }>(`/api/v1/org/users/${orgUser.id}`, {
          method: "PATCH",
          tenant: resolveTenant(),
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payloadFromForm(form, { includeStatus: true })),
        });
        saved = res.data;
        toastSuccess(t("orgUserUpdated"));
      } else {
        const res = await api<{
          data: OrgUser;
          meta?: { auto_assigned_instance_count?: number };
        }>("/api/v1/org/users", {
          method: "POST",
          tenant: resolveTenant(),
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(
            createOrgUserBody(form, { password: createPassword, roleName: createRoleName }),
          ),
        });
        saved = res.data;
        const autoCount = res.meta?.auto_assigned_instance_count ?? 0;
        toastSuccess(
          autoCount > 0
            ? `${t("orgUserCreated")} ${t("autoAssigned", { count: autoCount })}`
            : t("orgUserCreated"),
        );
      }
      onClose();
      await onSaved(saved);
    } catch (err) {
      toastError(
        err instanceof Error
          ? err.message
          : orgUser
            ? tCommon("updateFailed")
            : tCommon("createFailed"),
      );
    } finally {
      setSaving(false);
    }
  }

  return (
    <WizardDialog
      open
      onOpenChange={(next) => {
        if (!next) onClose();
      }}
      title={orgUser ? t("editOrgUser") : t("addOrgUser")}
      steps={steps}
      onSubmit={save}
      labels={labels}
      busy={saving}
      isDirty={isDirty}
    />
  );
}
