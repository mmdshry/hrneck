"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useMemo, useState } from "react";
import { toastSuccess, toastError } from "@/lib/toast";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { LinkButton } from "@/components/ui/link-button";
import { PageHeader } from "@/components/ui/page-header";
import { PageSkeleton } from "@/components/ui/page-skeleton";
import { Panel } from "@/components/ui/panel";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { liveStatusLabel, useLiveStatusLabels, useLiveTopic } from "@/hooks/use-live-topic";
import { api, ensureCsrf, fetchSessionUser } from "@/lib/api";
import { orgLiveChannel } from "@/lib/live-topics";
import { hasPermission, type SessionUser } from "@/lib/session";
import { resolveTenant } from "@/lib/tenant";
import {
  ANSWERABLE,
  ITEM_TYPES,
  newItemKey,
  type ChecklistItem,
  type ChecklistItemType,
  type ChecklistTemplate,
} from "../checklist-types";

export function ChecklistBuilderClient({ templateId }: { templateId: number }) {
  const t = useTranslations("org.checklists");
  const tCommon = useTranslations("common");
  const tenant = resolveTenant();
  const [template, setTemplate] = useState<ChecklistTemplate | null>(null);
  const [items, setItems] = useState<ChecklistItem[]>([]);
  const [name, setName] = useState("");
  const [status, setStatus] = useState("draft");
  const [category, setCategory] = useState("custom");
  const [description, setDescription] = useState("");
  const [selectedKey, setSelectedKey] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [showApplyDialog, setShowApplyDialog] = useState(false);
  const [loading, setLoading] = useState(true);
  const [liveEpoch, setLiveEpoch] = useState(0);
  const [session, setSession] = useState<SessionUser | null>(null);
  const canManage = hasPermission(session, "org.checklists.manage");

  const channel = useMemo(
    () => (tenant ? orgLiveChannel(tenant, "checklists") : null),
    [tenant],
  );

  const onLivePayload = useCallback(() => {
    setLiveEpoch((n) => n + 1);
  }, []);

  const { status: liveStatus } = useLiveTopic({
    channel,
    onPayload: onLivePayload,
  });

  const load = useCallback(async () => {
    await ensureCsrf();
    const res = await api<{ data: ChecklistTemplate }>(
      `/api/v1/org/checklists/templates/${templateId}`,
      { tenant: resolveTenant() },
    );
    setTemplate(res.data);
    setName(res.data.name);
    setStatus(res.data.status);
    setCategory(res.data.category);
    setDescription(res.data.description ?? "");
    const nextItems = [...(res.data.schema_json?.items ?? [])].sort(
      (a, b) => a.order - b.order,
    );
    setItems(nextItems);
    setSelectedKey(nextItems[0]?.key ?? null);
  }, [templateId]);

  useEffect(() => {
    void fetchSessionUser()
      .then(setSession)
      .catch(() => setSession(null));
  }, []);

  useEffect(() => {
    setLoading(true);
    void load()
      .catch((err: unknown) => {
        toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      })
      .finally(() => setLoading(false));
  }, [templateId, liveEpoch, load]);

  const liveLabels = useLiveStatusLabels();
  const statusLabel = liveStatusLabel(liveStatus, liveLabels);

  const selected = useMemo(
    () => items.find((i) => i.key === selectedKey) ?? null,
    [items, selectedKey],
  );

  function updateSelected(patch: Partial<ChecklistItem>) {
    if (!selectedKey) return;
    setItems((prev) =>
      prev.map((item) => {
        if (item.key !== selectedKey) return item;
        const next = { ...item, ...patch };
        if (patch.type && !ANSWERABLE.has(patch.type)) {
          next.required = false;
        }
        return next;
      }),
    );
  }

  function addItem(type: ChecklistItemType = "checkbox") {
    const key = newItemKey();
    const item: ChecklistItem = {
      key,
      type,
      label: type === "section" ? t("newSection") : t("newItem"),
      required: false,
      order: items.length + 1,
      options:
        type === "single_select" || type === "multi_select"
          ? [
              { value: "option_a", label: t("optionA") },
              { value: "option_b", label: t("optionB") },
            ]
          : [],
      visible_when: null,
      requires: [],
    };
    setItems((prev) => [...prev, item]);
    setSelectedKey(key);
  }

  function removeSelected() {
    if (!selectedKey) return;
    setItems((prev) =>
      prev
        .filter((i) => i.key !== selectedKey)
        .map((i, idx) => ({ ...i, order: idx + 1 })),
    );
    setSelectedKey(null);
  }

  function moveSelected(dir: -1 | 1) {
    if (!selectedKey) return;
    setItems((prev) => {
      const idx = prev.findIndex((i) => i.key === selectedKey);
      const nextIdx = idx + dir;
      if (idx < 0 || nextIdx < 0 || nextIdx >= prev.length) return prev;
      const copy = [...prev];
      const tmp = copy[idx]!;
      copy[idx] = copy[nextIdx]!;
      copy[nextIdx] = tmp;
      return copy.map((i, order) => ({ ...i, order: order + 1 }));
    });
  }

  async function persist(applyToOpen: boolean) {
    if (!canManage) return;
    setSaving(true);
    
    try {
      await ensureCsrf();
      const normalized = items.map((item, index) => ({
        ...item,
        order: index + 1,
        required: ANSWERABLE.has(item.type) ? Boolean(item.required) : false,
        options: item.options ?? [],
        requires: item.requires ?? [],
        visible_when: item.visible_when?.item_key ? item.visible_when : null,
      }));
      const res = await api<{ data: ChecklistTemplate }>(
        `/api/v1/org/checklists/templates/${templateId}`,
        {
          method: "PATCH",
          tenant: resolveTenant(),
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            name,
            status,
            category,
            description: description || null,
            schema_json: { items: normalized },
            apply_to_open: applyToOpen,
          }),
        },
      );
      setTemplate(res.data);
      setItems([...(res.data.schema_json?.items ?? [])].sort((a, b) => a.order - b.order));
      setShowApplyDialog(false);
      toastSuccess(
        applyToOpen
          ? t("savedVersionApplied", { version: res.data.current_version })
          : t("savedVersionKept", { version: res.data.current_version }),
      );
    } catch (err) {
      toastError(err instanceof Error ? err.message : tCommon("saveFailed"));
    } finally {
      setSaving(false);
    }
  }

  if (loading) {
    return <PageSkeleton className="max-w-5xl" variant="form" rows={8} />;
  }

  if (!template) {
    return (
      <div className="mx-auto w-full max-w-5xl flex-1 space-y-4 px-4 py-8 sm:px-6">
        <PageHeader title={t("builderTitle")} />
        
      </div>
    );
  }

  if (template.is_system) {
    return (
      <div className="mx-auto w-full max-w-5xl flex-1 space-y-4 px-4 py-8 sm:px-6">
        <PageHeader
          title={template.name}
          description={t("systemReadOnly")}
          actions={<LinkButton href="/org/checklists" variant="secondary">{tCommon("back")}</LinkButton>}
        />
      </div>
    );
  }

  return (
    <div className="mx-auto w-full max-w-5xl flex-1 space-y-4 px-4 py-8 sm:px-6">
      <PageHeader
        title={t("builderTitle")}
        description={t("builderMeta", {
          slug: template.slug,
          version: String(template.current_version),
          status: statusLabel || tCommon("live"),
        })}
        actions={
          <>
            <LinkButton href="/org/checklists" variant="secondary" size="sm">
              {t("library")}
            </LinkButton>
            <LinkButton href="/org/checklists/instances" variant="secondary" size="sm">
              {t("instances")}
            </LinkButton>
            {canManage ? (
              <Button type="button" size="sm" onClick={() => setShowApplyDialog(true)} disabled={saving}>
                {tCommon("save")}
              </Button>
            ) : null}
          </>
        }
      />

      

      <fieldset disabled={!canManage} className="m-0 min-w-0 border-0 p-0">
      <Panel className="grid gap-3 p-4 sm:grid-cols-2">
        <div className="space-y-1.5">
          <Label>{tCommon("name")}</Label>
          <Input value={name} onChange={(e) => setName(e.target.value)} />
        </div>
        <div className="space-y-1.5">
          <Label>{tCommon("status")}</Label>
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="draft">{tCommon("draft")}</option>
            <option value="published">{tCommon("published")}</option>
            <option value="archived">{tCommon("archived")}</option>
          </Select>
        </div>
        <div className="space-y-1.5">
          <Label>{tCommon("category")}</Label>
          <Select value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="onboarding">{t("onboarding")}</option>
            <option value="offboarding">{t("offboarding")}</option>
            <option value="hr_ops">{t("hrOps")}</option>
            <option value="custom">{t("custom")}</option>
          </Select>
        </div>
        <div className="space-y-1.5 sm:col-span-2">
          <Label>{tCommon("descriptionLabel")}</Label>
          <Textarea value={description} onChange={(e) => setDescription(e.target.value)} rows={2} />
        </div>
      </Panel>
      </fieldset>

      <div className="grid gap-4 lg:grid-cols-[280px_1fr]">
        <Panel className="p-3">
          <div className="mb-2 flex items-center justify-between gap-2">
            <p className="text-sm font-medium">{tCommon("items")}</p>
            {canManage ? (
              <Button type="button" size="sm" variant="secondary" onClick={() => addItem()}>
                {tCommon("add")}
              </Button>
            ) : null}
          </div>
          <ul className="max-h-[28rem] space-y-1 overflow-y-auto">
            {items.map((item) => (
              <li key={item.key}>
                <button
                  type="button"
                  onClick={() => setSelectedKey(item.key)}
                  className={`w-full rounded-lg px-2 py-2 text-left text-sm ${
                    selectedKey === item.key
                      ? "bg-[var(--primary)] text-[var(--primary-foreground)]"
                      : "hover:bg-[var(--muted)]"
                  }`}
                >
                  <span className="block truncate font-medium">{item.label}</span>
                  <span className="block text-xs opacity-80">
                    {item.type}
                    {item.required ? ` · ${t("requiredBadge")}` : ""}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </Panel>

        <Panel className="space-y-3 p-4">
          {!selected ? (
            <p className="text-sm text-[var(--muted-foreground)]">{t("selectItemToEdit")}</p>
          ) : (
            <fieldset disabled={!canManage} className="m-0 min-w-0 space-y-3 border-0 p-0">
              <div className="flex flex-wrap gap-2">
                <Button type="button" size="sm" variant="secondary" onClick={() => moveSelected(-1)}>
                  {t("moveUp")}
                </Button>
                <Button type="button" size="sm" variant="secondary" onClick={() => moveSelected(1)}>
                  {t("moveDown")}
                </Button>
                <Button type="button" size="sm" variant="destructive" onClick={removeSelected}>
                  {tCommon("delete")}
                </Button>
              </div>
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-1.5">
                  <Label>{tCommon("key")}</Label>
                  <Input
                    value={selected.key}
                    onChange={(e) => updateSelected({ key: e.target.value.replace(/\s+/g, "_") })}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label>{tCommon("type")}</Label>
                  <Select
                    value={selected.type}
                    onChange={(e) =>
                      updateSelected({ type: e.target.value as ChecklistItemType })
                    }
                  >
                    {ITEM_TYPES.map((itemType) => (
                      <option key={itemType.value} value={itemType.value}>
                        {t(itemType.labelKey)}
                      </option>
                    ))}
                  </Select>
                </div>
                <div className="space-y-1.5 sm:col-span-2">
                  <Label>{tCommon("label")}</Label>
                  <Input
                    value={selected.label}
                    onChange={(e) => updateSelected({ label: e.target.value })}
                  />
                </div>
                <div className="space-y-1.5 sm:col-span-2">
                  <Label>{tCommon("help")}</Label>
                  <Input
                    value={selected.help ?? ""}
                    onChange={(e) => updateSelected({ help: e.target.value })}
                  />
                </div>
                {ANSWERABLE.has(selected.type) ? (
                  <label className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={Boolean(selected.required)}
                      onChange={(e) => updateSelected({ required: e.target.checked })}
                    />
                    {t("requiredLabel")}
                  </label>
                ) : null}
                {(selected.type === "single_select" || selected.type === "multi_select") && (
                  <div className="space-y-1.5 sm:col-span-2">
                    <Label>{t("optionsPerLine")}</Label>
                    <Textarea
                      rows={4}
                      value={(selected.options ?? [])
                        .map((o) => `${o.value}:${o.label}`)
                        .join("\n")}
                      onChange={(e) =>
                        updateSelected({
                          options: e.target.value
                            .split("\n")
                            .map((line) => line.trim())
                            .filter(Boolean)
                            .map((line) => {
                              const [value, ...rest] = line.split(":");
                              const label = rest.join(":") || value || "";
                              return { value: value || label, label };
                            }),
                        })
                      }
                    />
                  </div>
                )}
                <div className="space-y-3 rounded-[var(--radius)] border border-[var(--border)] p-3 sm:col-span-2">
                <div className="space-y-1.5">
                  <Label>{t("visibleWhenItem")}</Label>
                  <Select
                    value={selected.visible_when?.item_key ?? ""}
                    onChange={(e) =>
                      updateSelected({
                        visible_when: e.target.value
                          ? {
                              item_key: e.target.value,
                              op: selected.visible_when?.op ?? "eq",
                              value: selected.visible_when?.value ?? "yes",
                            }
                          : null,
                      })
                    }
                  >
                    <option value="">{tCommon("alwaysVisible")}</option>
                    {items
                      .filter((i) => i.key !== selected.key)
                      .map((i) => (
                        <option key={i.key} value={i.key}>
                          {i.label}
                        </option>
                      ))}
                  </Select>
                </div>
                <div className="space-y-1.5">
                  <Label>{tCommon("operator")}</Label>
                  <Select
                    value={selected.visible_when?.op ?? "eq"}
                    disabled={!selected.visible_when?.item_key}
                    onChange={(e) =>
                      updateSelected({
                        visible_when: selected.visible_when
                          ? {
                              ...selected.visible_when,
                              op: e.target.value as "eq" | "neq" | "in" | "not_empty",
                            }
                          : null,
                      })
                    }
                  >
                    <option value="eq">{t("operatorEquals")}</option>
                    <option value="neq">{t("operatorNotEquals")}</option>
                    <option value="not_empty">{t("operatorNotEmpty")}</option>
                  </Select>
                </div>
                <div className="space-y-1.5 sm:col-span-2">
                  <Label>{t("compareValue")}</Label>
                  <Input
                    disabled={!selected.visible_when?.item_key}
                    value={String(selected.visible_when?.value ?? "")}
                    onChange={(e) => {
                      const raw = e.target.value;
                      const value =
                        raw === "true" ? true : raw === "false" ? false : raw;
                      updateSelected({
                        visible_when: selected.visible_when
                          ? { ...selected.visible_when, value }
                          : null,
                      });
                    }}
                  />
                </div>
                </div>
                <div className="space-y-1.5 sm:col-span-2">
                  <Label>{t("requiresKeys")}</Label>
                  <Input
                    value={(selected.requires ?? []).join(", ")}
                    onChange={(e) =>
                      updateSelected({
                        requires: e.target.value
                          .split(",")
                          .map((s) => s.trim())
                          .filter(Boolean),
                      })
                    }
                  />
                </div>
              </div>
            </fieldset>
          )}
        </Panel>
      </div>

      <Dialog
        open={showApplyDialog}
        onOpenChange={setShowApplyDialog}
        title={t("applyTemplateChanges")}
        description={t("applyTemplateChangesBody")}
        dismissible={!saving}
      >
        <div className="flex flex-col gap-2">
          <Button
            type="button"
            disabled={saving}
            onClick={() => void persist(false)}
            variant="secondary"
          >
            {t("applyOnlyNewInstances")}
          </Button>
          <Button type="button" disabled={saving} onClick={() => void persist(true)}>
            {t("applyToOpenInstances")}
          </Button>
          <Button
            type="button"
            variant="ghost"
            disabled={saving}
            onClick={() => setShowApplyDialog(false)}
          >
            {tCommon("cancel")}
          </Button>
        </div>
      </Dialog>
    </div>
  );
}
