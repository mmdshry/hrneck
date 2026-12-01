"use client";

import { useTranslations } from "next-intl";
import { useEffect, useRef, useState } from "react";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { useWizardLabels } from "@/components/ui/use-wizard-labels";
import { WizardDialog, type WizardStep } from "@/components/ui/wizard-dialog";
import { api, ensureCsrf } from "@/lib/api";
import { resolveTenant } from "@/lib/tenant";
import { toastError } from "@/lib/toast";
import {
  emptyUserReportForm,
  orgUserLabel,
  isUserReportFormDirty,
  userReportPayload,
  type ExportGroup,
  type ExportOrgUser,
  type UserReportForm,
  type UserReportMode,
} from "./user-report-form";

type ExportOptionsPayload = {
  org_users: ExportOrgUser[];
  groups: ExportGroup[];
};

/**
 * Mirrors the backend rule in ReportExportController::generate. The HTML pattern attribute
 * is implicitly anchored, so no ^ or $ is needed.
 */
const PERIOD_KEY_PATTERN = "\\d{4}-(0[1-9]|1[0-2]|Q[1-4])";

type UserReportWizardProps = {
  /** Period pre-selected from the export calendar. */
  defaultPeriodKey: string;
  onClose: () => void;
  /** Posts the report and refreshes the log. Resolves true when the report was generated. */
  onGenerate: (payload: Record<string, unknown>, label: string) => Promise<boolean>;
};

/**
 * Builds one user or group PDF in four steps. Mounted only while open, so every
 * session starts from fresh form state.
 */
export function UserReportWizard({
  defaultPeriodKey,
  onClose,
  onGenerate,
}: UserReportWizardProps) {
  const t = useTranslations("org.reports");
  const tCommon = useTranslations("common");
  const labels = useWizardLabels({ submit: t("generatePdf") });
  const [initialForm] = useState<UserReportForm>(() => emptyUserReportForm(defaultPeriodKey));
  const [form, setForm] = useState<UserReportForm>(initialForm);
  const [orgUserOptions, setOrgUserOptions] = useState<ExportOrgUser[]>([]);
  const [groupOptions, setGroupOptions] = useState<ExportGroup[]>([]);
  const [generating, setGenerating] = useState(false);
  const periodRef = useRef<HTMLInputElement>(null);

  const selectedOrgUser = form.selectedOrgUser;
  const orgUserSearch = form.orgUserSearch;

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void (async () => {
        try {
          await ensureCsrf();
          const search = orgUserSearch.trim();
          const res = await api<{ data: ExportOptionsPayload }>(
            `/api/v1/org/reports/export/options${search ? `?q=${encodeURIComponent(search)}` : ""}`,
            { tenant: resolveTenant() },
          );
          setOrgUserOptions(res.data.org_users ?? []);
          setGroupOptions(res.data.groups ?? []);
        } catch (err) {
          toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
        }
      })();
    }, 300);
    return () => window.clearTimeout(timer);
  }, [orgUserSearch, tCommon]);

  /** Keeps the chosen user selectable even when the current search no longer returns them. */
  const visibleOrgUserOptions =
    selectedOrgUser && !orgUserOptions.some((item) => item.id === selectedOrgUser.id)
      ? [selectedOrgUser, ...orgUserOptions]
      : orgUserOptions;

  const isDirty = isUserReportFormDirty(form, initialForm);

  function patch(next: Partial<UserReportForm>) {
    setForm((prev) => ({ ...prev, ...next }));
  }

  function validatePeriod(): boolean {
    return periodRef.current?.reportValidity() ?? false;
  }

  function validateScope(): boolean {
    if (userReportPayload(form) !== null) {
      return true;
    }
    toastError(t("selectOrgUserFirst"));
    return false;
  }

  function scopeSummary(): string {
    if (form.mode === "single") {
      return selectedOrgUser ? orgUserLabel(selectedOrgUser) : "";
    }
    const group = groupOptions.find((item) => String(item.id) === form.groupId);
    return group?.name ?? t("allGroupsWithActivity");
  }

  async function generate() {
    const payload = userReportPayload(form);
    if (payload === null) {
      toastError(t("selectOrgUserFirst"));
      return;
    }
    setGenerating(true);
    try {
      const generated = await onGenerate(payload, form.periodKey);
      if (generated) {
        onClose();
      }
    } finally {
      setGenerating(false);
    }
  }

  const steps: WizardStep[] = [
    {
      id: "period",
      title: tCommon("period"),
      validate: validatePeriod,
      render: () => (
        <div className="space-y-1">
          <Label htmlFor="export-period-key" className="text-[var(--muted-foreground)]">
            {t("periodKey")}
          </Label>
          <Input
            id="export-period-key"
            ref={periodRef}
            value={form.periodKey}
            onChange={(e) => patch({ periodKey: e.target.value })}
            placeholder="2026-Q3"
            pattern={PERIOD_KEY_PATTERN}
            title={t("periodKeyFormat")}
            required
          />
        </div>
      ),
    },
    {
      id: "scope",
      title: tCommon("scope"),
      validate: validateScope,
      render: () => (
        <div className="grid gap-4">
          <div className="space-y-1">
            <Label htmlFor="export-org-user-mode" className="text-[var(--muted-foreground)]">
              {t("orgUserReportMode")}
            </Label>
            <Select
              id="export-org-user-mode"
              value={form.mode}
              onChange={(e) => patch({ mode: e.target.value as UserReportMode })}
            >
              <option value="single">{t("singleOrgUser")}</option>
              <option value="list">{t("orgUserList")}</option>
            </Select>
          </div>
          {form.mode === "single" ? (
            <>
              <div className="space-y-1">
                <Label htmlFor="export-org-user-search" className="text-[var(--muted-foreground)]">
                  {t("searchOrgUsers")}
                </Label>
                <Input
                  id="export-org-user-search"
                  value={form.orgUserSearch}
                  onChange={(e) => patch({ orgUserSearch: e.target.value })}
                  placeholder={t("searchOrgUsers")}
                />
              </div>
              <div className="space-y-1">
                <Label htmlFor="export-org-user-org-user" className="text-[var(--muted-foreground)]">
                  {t("orgUserOrgUser")}
                </Label>
                <Select
                  id="export-org-user-org-user"
                  value={selectedOrgUser ? String(selectedOrgUser.id) : ""}
                  onChange={(e) => {
                    const next = visibleOrgUserOptions.find(
                      (item) => String(item.id) === e.target.value,
                    );
                    patch({ selectedOrgUser: next ?? null });
                  }}
                >
                  <option value="">{t("chooseOrgUser")}</option>
                  {visibleOrgUserOptions.map((item) => (
                    <option key={item.id} value={String(item.id)}>
                      {orgUserLabel(item)}
                    </option>
                  ))}
                </Select>
              </div>
            </>
          ) : (
            <div className="space-y-1">
              <Label htmlFor="export-org-user-group" className="text-[var(--muted-foreground)]">
                {tCommon("group")}
              </Label>
              <Select
                id="export-org-user-group"
                value={form.groupId}
                onChange={(e) => patch({ groupId: e.target.value })}
              >
                <option value="">{t("allGroupsWithActivity")}</option>
                {groupOptions.map((group) => (
                  <option key={group.id} value={String(group.id)}>
                    {group.name}
                  </option>
                ))}
              </Select>
            </div>
          )}
        </div>
      ),
    },
    {
      id: "options",
      title: tCommon("options"),
      render: () => (
        <label className="flex min-h-11 items-center gap-2 text-sm">
          <input
            type="checkbox"
            checked={form.includeTraining}
            onChange={(e) => patch({ includeTraining: e.target.checked })}
            className="h-4 w-4 rounded border border-[var(--border)]"
          />
          {t("includeTraining")}
        </label>
      ),
    },
    {
      id: "review",
      title: t("stepReview"),
      render: () => (
        <dl className="grid gap-3 text-sm sm:grid-cols-[auto_1fr]">
          <dt className="text-[var(--muted-foreground)]">{t("periodKey")}</dt>
          <dd className="font-medium">{form.periodKey}</dd>
          <dt className="text-[var(--muted-foreground)]">{t("orgUserReportMode")}</dt>
          <dd>{form.mode === "single" ? t("singleOrgUser") : t("orgUserList")}</dd>
          <dt className="text-[var(--muted-foreground)]">
            {form.mode === "single" ? t("orgUserOrgUser") : tCommon("group")}
          </dt>
          <dd className="break-words">{scopeSummary()}</dd>
          <dt className="text-[var(--muted-foreground)]">{t("includeTraining")}</dt>
          <dd>{form.includeTraining ? tCommon("yes") : tCommon("no")}</dd>
        </dl>
      ),
    },
  ];

  return (
    <WizardDialog
      open
      onOpenChange={(next) => {
        if (!next) onClose();
      }}
      title={t("newUserReport")}
      steps={steps}
      onSubmit={generate}
      labels={labels}
      busy={generating}
      isDirty={isDirty}
    />
  );
}
