import { useTranslations } from "next-intl";
import { permissionIcons } from "./permission-icons";
import { permissionLabelKeys } from "./permission-labels";

type PermissionCheckboxGridProps = {
  legend: string;
  catalog: string[];
  selected: string[];
  onToggle: (permission: string) => void;
  disabled?: boolean;
};

export function PermissionCheckboxGrid({
  legend,
  catalog,
  selected,
  onToggle,
  disabled = false,
}: PermissionCheckboxGridProps) {
  const t = useTranslations("org.roles");
  return (
    <fieldset className="space-y-2">
      <legend className="text-sm text-[var(--muted-foreground)]">{legend}</legend>
      <div className="grid gap-2 sm:grid-cols-2">
        {catalog.map((permission) => {
          const keys = permissionLabelKeys(permission);
          const icons = permissionIcons(permission);
          const ModuleIcon = icons?.module;
          const ActionIcon = icons?.action;
          return (
            <label
              key={permission}
              className="flex min-h-11 items-center gap-2 text-sm"
              title={keys ? t(keys.description) : permission}
            >
              <input
                type="checkbox"
                checked={selected.includes(permission)}
                disabled={disabled}
                onChange={() => onToggle(permission)}
              />
              {ModuleIcon && ActionIcon ? (
                <span
                  className="inline-flex shrink-0 items-center gap-1 text-[var(--muted-foreground)]"
                  aria-hidden
                >
                  <ModuleIcon className="h-4 w-4" strokeWidth={1.75} />
                  <ActionIcon className="h-3.5 w-3.5 opacity-70" strokeWidth={1.75} />
                </span>
              ) : null}
              <span>{keys ? t(keys.label) : permission}</span>
              <span className="sr-only">{permission}</span>
            </label>
          );
        })}
      </div>
    </fieldset>
  );
}
