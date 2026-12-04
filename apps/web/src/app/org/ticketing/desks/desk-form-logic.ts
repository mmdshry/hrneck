import type { SdDesk } from "../ticketing-types";
import type { DeskProcedure, DeskSla, DeskStage, SupportTable } from "./desk-types";

export type DeskForm = {
  name: string;
  type: string;
  prefix: string;
  active: boolean;
};

export function emptyDeskForm(): DeskForm {
  return { name: "", type: "incident", prefix: "", active: true };
}

export function deskFormFromDesk(desk: SdDesk): DeskForm {
  return {
    name: desk.name,
    type: desk.type,
    prefix: desk.number_prefix ?? "",
    active: desk.is_active,
  };
}

export function isDeskFormDirty(form: DeskForm, initial: DeskForm): boolean {
  return (
    form.name !== initial.name ||
    form.type !== initial.type ||
    form.prefix !== initial.prefix ||
    form.active !== initial.active
  );
}

/** Body for `POST /desks`. New desks are always active. */
export function createDeskBody(form: DeskForm) {
  return {
    name: form.name,
    type: form.type,
    number_prefix: form.prefix || null,
    is_active: true,
  };
}

/** Body for `PATCH /desks/{id}`. The type is fixed once the desk exists. */
export function updateDeskBody(form: DeskForm) {
  return {
    name: form.name,
    number_prefix: form.prefix,
    is_active: form.active,
  };
}

export type StageForm = {
  name: string;
  sequence: string;
  escalation: string;
  terminal: boolean;
};

export function stageFormFromStage(stage: DeskStage | null): StageForm {
  if (!stage) {
    return { name: "", sequence: "0", escalation: "", terminal: false };
  }
  return {
    name: stage.name,
    sequence: String(stage.sequence),
    escalation:
      stage.default_escalation_minutes != null ? String(stage.default_escalation_minutes) : "",
    terminal: stage.is_terminal,
  };
}

export function buildStagePayload(form: StageForm) {
  return {
    name: form.name,
    sequence: Number(form.sequence) || 0,
    default_escalation_minutes: form.escalation ? Number(form.escalation) : null,
    is_terminal: form.terminal,
  };
}

export const PROCEDURE_ACTIONS = [
  "assign_pool",
  "assign_user",
  "set_field",
  "add_note",
  "set_escalation_minutes",
  "notify",
] as const;

export type KnownProcedureAction = (typeof PROCEDURE_ACTIONS)[number];

export function isKnownProcedureAction(value: string): value is KnownProcedureAction {
  return (PROCEDURE_ACTIONS as readonly string[]).includes(value);
}

/** One procedure step as edited in the desk form. `source` keeps keys the row does not edit. */
export type ProcedureStepDraft =
  | { kind: "assign_pool"; pool: string; source?: Record<string, unknown> }
  | { kind: "assign_user"; userId: string; source?: Record<string, unknown> }
  | {
      kind: "set_field";
      field: string;
      value: string;
      storedValue?: unknown;
      source?: Record<string, unknown>;
    }
  | { kind: "add_note"; body: string; isPublic: boolean; source?: Record<string, unknown> }
  | { kind: "set_escalation_minutes"; minutes: string; source?: Record<string, unknown> }
  | { kind: "notify"; delayMinutes: string; source?: Record<string, unknown> }
  | { kind: "preserved"; raw: unknown };

export type ProcedureForm = {
  name: string;
  hook: string;
  stageId: string;
  active: boolean;
  steps: ProcedureStepDraft[];
};

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function textValue(value: unknown): string {
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);
  return "";
}

function formatStoredValue(value: unknown): string {
  if (typeof value === "string") return value;
  if (value == null) return "";
  if (typeof value === "number" || typeof value === "boolean") return JSON.stringify(value);
  try {
    return JSON.stringify(value);
  } catch {
    return "";
  }
}

/** Blank row for a known action. Changing the action replaces the previous fields. */
export function blankProcedureStep(action: KnownProcedureAction): ProcedureStepDraft {
  switch (action) {
    case "assign_pool":
      return { kind: "assign_pool", pool: "" };
    case "assign_user":
      return { kind: "assign_user", userId: "" };
    case "set_field":
      return { kind: "set_field", field: "", value: "" };
    case "add_note":
      return { kind: "add_note", body: "", isPublic: false };
    case "set_escalation_minutes":
      return { kind: "set_escalation_minutes", minutes: "" };
    case "notify":
      return { kind: "notify", delayMinutes: "" };
    default: {
      const exhaustive: never = action;
      return exhaustive;
    }
  }
}

function stepFromStored(value: unknown): ProcedureStepDraft {
  const action = isRecord(value) ? String(value.action ?? "") : "";
  if (!isRecord(value) || !isKnownProcedureAction(action)) {
    return { kind: "preserved", raw: value };
  }
  const source = { ...value };
  switch (action) {
    case "assign_pool":
      return { kind: "assign_pool", pool: textValue(value.pool), source };
    case "assign_user":
      return { kind: "assign_user", userId: textValue(value.user_id), source };
    case "set_field":
      return {
        kind: "set_field",
        field: textValue(value.field),
        value: "value" in value ? formatStoredValue(value.value) : "",
        storedValue: "value" in value ? value.value : undefined,
        source,
      };
    case "add_note":
      return {
        kind: "add_note",
        body: textValue(value.body),
        isPublic: value.is_public === true,
        source,
      };
    case "set_escalation_minutes":
      return {
        kind: "set_escalation_minutes",
        minutes: textValue(value.minutes),
        source,
      };
    case "notify":
      return { kind: "notify", delayMinutes: textValue(value.delay_minutes), source };
    default: {
      const exhaustive: never = action;
      return exhaustive;
    }
  }
}

/** Integer text stays a number. Any other non-empty text is kept so a save does not drop it. */
function numericField(text: string): unknown {
  const trimmed = text.trim();
  if (trimmed === "") return undefined;
  if (/^-?\d+$/.test(trimmed)) return Number(trimmed);
  return trimmed;
}

function setFieldValue(step: Extract<ProcedureStepDraft, { kind: "set_field" }>): unknown {
  if (step.storedValue !== undefined && step.value === formatStoredValue(step.storedValue)) {
    return step.storedValue;
  }
  if (step.storedValue === undefined && step.value === "" && step.source && !("value" in step.source)) {
    return undefined;
  }
  return step.value;
}

function withoutEmpty(record: Record<string, unknown>): Record<string, unknown> {
  return Object.fromEntries(Object.entries(record).filter(([, item]) => item !== undefined));
}

/** API `steps` array. Unknown actions are written back unchanged. */
export function procedureStepsPayload(steps: ProcedureStepDraft[]): unknown[] {
  return steps.map((step) => {
    switch (step.kind) {
      case "assign_pool":
        return withoutEmpty({ ...step.source, action: "assign_pool", pool: step.pool });
      case "assign_user":
        return withoutEmpty({
          ...step.source,
          action: "assign_user",
          user_id: numericField(step.userId),
        });
      case "set_field":
        return withoutEmpty({
          ...step.source,
          action: "set_field",
          field: step.field,
          value: setFieldValue(step),
        });
      case "add_note":
        return withoutEmpty({
          ...step.source,
          action: "add_note",
          body: step.body,
          is_public: step.isPublic,
        });
      case "set_escalation_minutes":
        return withoutEmpty({
          ...step.source,
          action: "set_escalation_minutes",
          minutes: numericField(step.minutes),
        });
      case "notify":
        return withoutEmpty({
          ...step.source,
          action: "notify",
          delay_minutes: numericField(step.delayMinutes),
        });
      case "preserved":
        return step.raw;
      default: {
        const exhaustive: never = step;
        return exhaustive;
      }
    }
  });
}

export function procedureFormFromProcedure(procedure: DeskProcedure | null): ProcedureForm {
  if (!procedure) {
    return {
      name: "",
      hook: "on_create",
      stageId: "",
      active: true,
      steps: [{ kind: "assign_pool", pool: "tier1" }],
    };
  }
  const stored = Array.isArray(procedure.steps) ? procedure.steps : [];
  return {
    name: procedure.name,
    hook: procedure.hook,
    stageId: procedure.stage_id != null ? String(procedure.stage_id) : "",
    active: procedure.is_active,
    steps: stored.map(stepFromStored),
  };
}

const DEFAULT_SLA_GOALS = '[{"priority_slug":"medium","response_minutes":240,"resolve_minutes":1440}]';

export type SlaForm = {
  name: string;
  goalsJson: string;
  isDefault: boolean;
};

export function slaFormFromPolicy(policy: DeskSla | null): SlaForm {
  if (!policy) {
    return { name: "", goalsJson: DEFAULT_SLA_GOALS, isDefault: false };
  }
  return {
    name: policy.name,
    goalsJson: JSON.stringify(policy.goals ?? [], null, 2),
    isDefault: policy.is_default,
  };
}

export type SupportForm = {
  name: string;
  slug: string;
  closed: boolean;
  weight: string;
};

export const EMPTY_SUPPORT_FORM: SupportForm = { name: "", slug: "", closed: false, weight: "0" };

/** Body for a support row. Only statuses send `is_closed`; only priorities send `weight`. */
export function buildSupportPayload(
  table: SupportTable,
  form: SupportForm,
): Record<string, unknown> {
  const payload: Record<string, unknown> = {
    name: form.name,
    slug: form.slug || undefined,
  };
  if (table === "statuses") payload.is_closed = form.closed;
  if (table === "priorities") payload.weight = Number(form.weight) || 0;
  return payload;
}

/** Parses a JSON array typed into a textarea. Throws on invalid JSON and returns null when the value is not an array. */
export function parseJsonArray(text: string): unknown[] | null {
  const parsed: unknown = JSON.parse(text);
  return Array.isArray(parsed) ? parsed : null;
}
