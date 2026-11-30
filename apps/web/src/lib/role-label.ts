/** Message keys under `org.roles.roleLabels` for built-in roles. */
const ROLE_LABEL_KEYS = {
  org_admin: "orgAdmin",
  hr_manager: "hrManager",
  learner: "learner",
  platform_super_admin: "platformSuperAdmin",
  platform_agent: "platformAgent",
} as const;

export type RoleLabelKey = (typeof ROLE_LABEL_KEYS)[keyof typeof ROLE_LABEL_KEYS];

const ROLE_LABELS: Record<keyof typeof ROLE_LABEL_KEYS, string> = {
  org_admin: "Org Admin",
  hr_manager: "HR Manager",
  learner: "Learner",
  platform_super_admin: "Platform Super Admin",
  platform_agent: "Platform Agent",
};

type RoleTranslator = (key: RoleLabelKey) => string;

/** Role shown in headers: an operator role wins over the default learner role. */
export function displayRoleName(roles: readonly string[] | null | undefined): string {
  if (!roles || roles.length === 0) {
    return "";
  }
  return roles.find((role) => role !== "learner") ?? roles[0];
}

/** Title-cases an unknown role id. Underscores become spaces. */
export function fallbackRoleLabel(name: string): string {
  const known = ROLE_LABELS[name as keyof typeof ROLE_LABELS];
  if (known) {
    return known;
  }
  return name
    .split("_")
    .filter(Boolean)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
    .join(" ");
}

/** Human label for a role id. Known roles use the translator when one is passed. */
export function formatRoleLabel(name: string, translate?: RoleTranslator): string {
  const key = ROLE_LABEL_KEYS[name as keyof typeof ROLE_LABEL_KEYS];
  if (key && translate) {
    return translate(key);
  }
  return fallbackRoleLabel(name);
}
