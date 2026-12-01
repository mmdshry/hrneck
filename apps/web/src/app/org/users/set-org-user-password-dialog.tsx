"use client";

import { FormEvent, useState } from "react";
import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { api, ensureCsrf } from "@/lib/api";
import { resolveTenant } from "@/lib/tenant";
import { toastError, toastSuccess } from "@/lib/toast";
import type { OrgUser } from "./user-types";

type SetOrgUserPasswordDialogProps = {
  orgUser: OrgUser | null;
  onClose: () => void;
};

/**
 * Admin sets a user's login password directly. Mounted with a `key` per user
 * so the fields reset every time it opens.
 */
export function SetOrgUserPasswordDialog({ orgUser, onClose }: SetOrgUserPasswordDialogProps) {
  const t = useTranslations("org.users");
  const tCommon = useTranslations("common");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    if (!orgUser) return;

    if (password !== confirmation) {
      setError(t("passwordMismatch"));
      return;
    }

    setSaving(true);
    setError(null);
    try {
      await ensureCsrf();
      await api(`/api/v1/org/users/${orgUser.id}/password`, {
        method: "POST",
        tenant: resolveTenant(),
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ password, password_confirmation: confirmation }),
      });
      toastSuccess(t("passwordSet"));
      onClose();
    } catch (err) {
      toastError(err instanceof Error ? err.message : tCommon("updateFailed"));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog
      open={orgUser !== null}
      onOpenChange={(open) => {
        if (!open && !saving) onClose();
      }}
      title={t("setPasswordTitle")}
      description={orgUser ? t("setPasswordDescription", { email: orgUser.email }) : undefined}
      dismissible={!saving}
      footer={
        <>
          <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
            {tCommon("cancel")}
          </Button>
          <Button
            type="submit"
            form="set-org-user-password-form"
            disabled={saving || password.length < 8 || confirmation.length < 8}
          >
            {saving ? tCommon("saving") : t("setPasswordSubmit")}
          </Button>
        </>
      }
    >
      <form
        id="set-org-user-password-form"
        onSubmit={(e) => void onSubmit(e)}
        className="space-y-4"
      >
        <div className="space-y-1">
          <Label htmlFor="user-new-password">{t("newPassword")}</Label>
          <Input
            id="user-new-password"
            type="password"
            autoComplete="new-password"
            minLength={8}
            value={password}
            onChange={(e) => {
              setPassword(e.target.value);
              setError(null);
            }}
            required
            autoFocus
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="user-confirm-password">{t("confirmPassword")}</Label>
          <Input
            id="user-confirm-password"
            type="password"
            autoComplete="new-password"
            minLength={8}
            value={confirmation}
            onChange={(e) => {
              setConfirmation(e.target.value);
              setError(null);
            }}
            required
          />
        </div>
        {error ? (
          <p role="alert" className="text-sm text-[var(--destructive)]">
            {error}
          </p>
        ) : null}
      </form>
    </Dialog>
  );
}
