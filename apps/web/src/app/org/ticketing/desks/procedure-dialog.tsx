"use client";

import { useState, type FormEvent } from "react";
import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { api, ensureCsrf } from "@/lib/api";
import { resolveTenant } from "@/lib/tenant";
import { toastError, toastSuccess } from "@/lib/toast";
import {
  PROCEDURE_ACTIONS,
  blankProcedureStep,
  isKnownProcedureAction,
  procedureFormFromProcedure,
  procedureStepsPayload,
  type KnownProcedureAction,
  type ProcedureForm,
  type ProcedureStepDraft,
} from "./desk-form-logic";
import type { DeskProcedure } from "./desk-types";

const FORM_ID = "desk-procedure-form";
const STORED_STEP_VALUE = "__stored_step__";

type ProcedureDialogProps = {
  deskId: number;
  /** Procedure to edit. Null adds a procedure. */
  procedure: DeskProcedure | null;
  /** Stages of the desk, offered as the optional stage trigger. */
  stages: Array<{ id: number; name: string }>;
  onClose: () => void;
  /** Runs after a successful save so the caller can reload the desk. */
  onSaved: () => void | Promise<void>;
};

function actionLabelKey(action: KnownProcedureAction):
  | "actionAssignPool"
  | "actionAssignUser"
  | "actionSetField"
  | "actionAddNote"
  | "actionSetEscalationMinutes"
  | "actionNotify" {
  switch (action) {
    case "assign_pool":
      return "actionAssignPool";
    case "assign_user":
      return "actionAssignUser";
    case "set_field":
      return "actionSetField";
    case "add_note":
      return "actionAddNote";
    case "set_escalation_minutes":
      return "actionSetEscalationMinutes";
    case "notify":
      return "actionNotify";
    default: {
      const exhaustive: never = action;
      return exhaustive;
    }
  }
}

function storedActionName(raw: unknown): string | null {
  if (typeof raw !== "object" || raw === null || Array.isArray(raw)) return null;
  const action = (raw as { action?: unknown }).action;
  return typeof action === "string" && action.trim() !== "" ? action : null;
}

export function ProcedureDialog({
  deskId,
  procedure,
  stages,
  onClose,
  onSaved,
}: ProcedureDialogProps) {
  const t = useTranslations("org.ticketing");
  const tCommon = useTranslations("common");
  const [form, setForm] = useState<ProcedureForm>(() => procedureFormFromProcedure(procedure));
  const [saving, setSaving] = useState(false);

  function patch<K extends keyof ProcedureForm>(key: K, value: ProcedureForm[K]) {
    setForm((prev) => ({ ...prev, [key]: value }));
  }

  function patchStep(index: number, next: ProcedureStepDraft) {
    setForm((prev) => ({
      ...prev,
      steps: prev.steps.map((step, i) => (i === index ? next : step)),
    }));
  }

  function moveStep(index: number, direction: -1 | 1) {
    setForm((prev) => {
      const target = index + direction;
      if (target < 0 || target >= prev.steps.length) return prev;
      const steps = [...prev.steps];
      const [row] = steps.splice(index, 1);
      steps.splice(target, 0, row);
      return { ...prev, steps };
    });
  }

  function removeStep(index: number) {
    setForm((prev) => ({ ...prev, steps: prev.steps.filter((_, i) => i !== index) }));
  }

  function addStep() {
    setForm((prev) => ({ ...prev, steps: [...prev.steps, blankProcedureStep("assign_pool")] }));
  }

  function changeAction(index: number, value: string) {
    if (value === STORED_STEP_VALUE || !isKnownProcedureAction(value)) return;
    patchStep(index, blankProcedureStep(value));
  }

  async function save(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    try {
      const steps = procedureStepsPayload(form.steps);
      if (steps.length === 0) throw new Error(t("stepsRequired"));
      await ensureCsrf();
      const payload = {
        name: form.name,
        hook: form.hook,
        stage_id: form.stageId ? Number(form.stageId) : null,
        is_active: form.active,
        steps,
      };
      const proceduresPath = `/api/v1/org/ticketing/desks/${deskId}/procedures`;
      if (procedure) {
        await api(`${proceduresPath}/${procedure.id}`, {
          method: "PATCH",
          tenant: resolveTenant(),
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        });
        toastSuccess(t("procedureUpdated"));
      } else {
        await api(proceduresPath, {
          method: "POST",
          tenant: resolveTenant(),
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        });
        toastSuccess(t("procedureAdded"));
      }
      onClose();
      await onSaved();
    } catch (err) {
      toastError(err instanceof Error ? err.message : t("procedureSaveFailed"));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog
      open
      onOpenChange={onClose}
      title={procedure ? t("editProcedure") : t("addProcedure")}
      size="lg"
      busy={saving}
      closeLabel={tCommon("close")}
      footer={
        <>
          <Button type="button" variant="secondary" disabled={saving} onClick={onClose}>
            {tCommon("cancel")}
          </Button>
          <Button type="submit" form={FORM_ID} disabled={saving}>
            {procedure ? t("updateProcedure") : t("addProcedure")}
          </Button>
        </>
      }
    >
      <form id={FORM_ID} className="grid gap-3 sm:grid-cols-2" onSubmit={save}>
        <div className="space-y-1 sm:col-span-2">
          <Label htmlFor="procedure-name">{tCommon("name")}</Label>
          <Input
            id="procedure-name"
            value={form.name}
            onChange={(e) => patch("name", e.target.value)}
            required
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="procedure-hook">{t("hook")}</Label>
          <Select
            id="procedure-hook"
            value={form.hook}
            onChange={(e) => patch("hook", e.target.value)}
          >
            <option value="on_create">{t("onCreate")}</option>
            <option value="on_stage_enter">{t("onStageEnter")}</option>
            <option value="on_escalation">{t("onEscalation")}</option>
          </Select>
        </div>
        <div className="space-y-1">
          <Label htmlFor="procedure-stage">{t("stageOptional")}</Label>
          <Select
            id="procedure-stage"
            value={form.stageId}
            onChange={(e) => patch("stageId", e.target.value)}
          >
            <option value="">{tCommon("none")}</option>
            {stages.map((stage) => (
              <option key={stage.id} value={stage.id}>
                {stage.name}
              </option>
            ))}
          </Select>
        </div>
        <div className="space-y-3 sm:col-span-2">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="text-sm font-medium text-[var(--foreground)]">{t("steps")}</p>
            <Button type="button" variant="outline" size="sm" onClick={addStep}>
              {t("addStep")}
            </Button>
          </div>
          {form.steps.length === 0 ? (
            <p className="text-sm text-[var(--muted-foreground)]">{t("stepsRequired")}</p>
          ) : null}
          {form.steps.map((step, index) => (
            <div
              key={`${step.kind}-${index}`}
              className="space-y-3 rounded-[var(--radius)] border border-[var(--border)] p-3"
            >
              <div className="flex flex-wrap items-end gap-2">
                <div className="min-w-[12rem] flex-1 space-y-1">
                  <Label htmlFor={`procedure-step-${index}-action`}>{t("stepAction")}</Label>
                  <Select
                    id={`procedure-step-${index}-action`}
                    value={step.kind === "preserved" ? STORED_STEP_VALUE : step.kind}
                    onChange={(e) => changeAction(index, e.target.value)}
                  >
                    {PROCEDURE_ACTIONS.map((action) => (
                      <option key={action} value={action}>
                        {t(actionLabelKey(action))}
                      </option>
                    ))}
                    {step.kind === "preserved" ? (
                      <option value={STORED_STEP_VALUE}>
                        {storedActionName(step.raw) ?? t("storedStep")}
                      </option>
                    ) : null}
                  </Select>
                </div>
                <div className="flex flex-wrap gap-1">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={index === 0}
                    onClick={() => moveStep(index, -1)}
                  >
                    {t("moveStepUp")}
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={index === form.steps.length - 1}
                    onClick={() => moveStep(index, 1)}
                  >
                    {t("moveStepDown")}
                  </Button>
                  <Button type="button" variant="outline" size="sm" onClick={() => removeStep(index)}>
                    {t("removeStep")}
                  </Button>
                </div>
              </div>
              <ProcedureStepFields index={index} step={step} onChange={(next) => patchStep(index, next)} />
            </div>
          ))}
        </div>
        <label htmlFor="procedure-active" className="flex items-center gap-2 sm:col-span-2">
          <input
            id="procedure-active"
            type="checkbox"
            checked={form.active}
            onChange={(e) => patch("active", e.target.checked)}
            className="h-4 w-4 rounded border border-[var(--border)]"
          />
          {tCommon("active")}
        </label>
      </form>
    </Dialog>
  );
}

function ProcedureStepFields({
  index,
  step,
  onChange,
}: {
  index: number;
  step: ProcedureStepDraft;
  onChange: (step: ProcedureStepDraft) => void;
}) {
  const t = useTranslations("org.ticketing");
  const tCommon = useTranslations("common");

  switch (step.kind) {
    case "assign_pool":
      return (
        <div className="space-y-1">
          <Label htmlFor={`procedure-step-${index}-pool`}>{t("poolName")}</Label>
          <Input
            id={`procedure-step-${index}-pool`}
            value={step.pool}
            onChange={(e) => onChange({ ...step, pool: e.target.value })}
          />
        </div>
      );
    case "assign_user":
      return (
        <div className="space-y-1">
          <Label htmlFor={`procedure-step-${index}-user`}>{tCommon("userId")}</Label>
          <Input
            id={`procedure-step-${index}-user`}
            value={step.userId}
            onChange={(e) => onChange({ ...step, userId: e.target.value })}
          />
        </div>
      );
    case "set_field":
      return (
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1">
            <Label htmlFor={`procedure-step-${index}-field`}>{t("fieldName")}</Label>
            <Input
              id={`procedure-step-${index}-field`}
              value={step.field}
              onChange={(e) => onChange({ ...step, field: e.target.value })}
            />
          </div>
          <div className="space-y-1">
            <Label htmlFor={`procedure-step-${index}-value`}>{tCommon("value")}</Label>
            <Input
              id={`procedure-step-${index}-value`}
              value={step.value}
              onChange={(e) => onChange({ ...step, value: e.target.value, storedValue: undefined })}
            />
          </div>
        </div>
      );
    case "add_note":
      return (
        <div className="space-y-3">
          <div className="space-y-1">
            <Label htmlFor={`procedure-step-${index}-body`}>{t("noteBody")}</Label>
            <Textarea
              id={`procedure-step-${index}-body`}
              rows={3}
              value={step.body}
              onChange={(e) => onChange({ ...step, body: e.target.value })}
            />
          </div>
          <label htmlFor={`procedure-step-${index}-public`} className="flex items-center gap-2 text-sm">
            <input
              id={`procedure-step-${index}-public`}
              type="checkbox"
              checked={step.isPublic}
              onChange={(e) => onChange({ ...step, isPublic: e.target.checked })}
              className="h-4 w-4 rounded border border-[var(--border)]"
            />
            {tCommon("public")}
          </label>
        </div>
      );
    case "set_escalation_minutes":
      return (
        <div className="space-y-1">
          <Label htmlFor={`procedure-step-${index}-minutes`}>{tCommon("minutes")}</Label>
          <Input
            id={`procedure-step-${index}-minutes`}
            inputMode="numeric"
            value={step.minutes}
            onChange={(e) => onChange({ ...step, minutes: e.target.value })}
          />
        </div>
      );
    case "notify":
      return (
        <div className="space-y-1">
          <Label htmlFor={`procedure-step-${index}-delay`}>{t("delayMinutes")}</Label>
          <Input
            id={`procedure-step-${index}-delay`}
            inputMode="numeric"
            value={step.delayMinutes}
            onChange={(e) => onChange({ ...step, delayMinutes: e.target.value })}
          />
        </div>
      );
    case "preserved":
      return <p className="text-sm text-[var(--muted-foreground)]">{t("storedStepKept")}</p>;
    default: {
      const exhaustive: never = step;
      return exhaustive;
    }
  }
}
