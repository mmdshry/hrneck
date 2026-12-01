"use client";

import { useState } from "react";
import { useTranslations } from "next-intl";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { checkUploadSize, CSV_IMPORT_MAX_BYTES, formatUploadSize } from "@/lib/uploads";

type ImportUploadStepProps = {
  file: File | null;
  onFileChange: (file: File | null) => void;
  busy: boolean;
};

export function ImportUploadStep({ file, onFileChange, busy }: ImportUploadStepProps) {
  const t = useTranslations("org.users");
  const tUploads = useTranslations("uploads");
  const [sizeError, setSizeError] = useState<string | null>(null);

  function handleChange(input: HTMLInputElement) {
    const next = input.files?.[0] ?? null;
    if (next) {
      const check = checkUploadSize(next, CSV_IMPORT_MAX_BYTES);
      if (!check.ok) {
        input.value = "";
        setSizeError(tUploads("tooLarge", { size: formatUploadSize(check.maxBytes) }));
        onFileChange(null);
        return;
      }
    }
    setSizeError(null);
    onFileChange(next);
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-[var(--muted-foreground)]">{t("importUploadHint")}</p>
      <div className="space-y-1">
        <Label htmlFor="user-import-csv">{t("csvFile")}</Label>
        <Input
          id="user-import-csv"
          type="file"
          accept=".csv,text/csv"
          disabled={busy}
          aria-describedby="user-import-csv-hint"
          onChange={(event) => handleChange(event.target)}
        />
        <p id="user-import-csv-hint" className="text-xs text-[var(--muted-foreground)]">
          {tUploads("maxSizeHint", { size: formatUploadSize(CSV_IMPORT_MAX_BYTES) })}
        </p>
        {sizeError ? (
          <p role="alert" className="text-xs text-[var(--destructive)]">
            {sizeError}
          </p>
        ) : null}
      </div>
      {file ? (
        <p className="text-xs text-[var(--muted-foreground)]">
          {t("selectedFile", {
            name: file.name,
            size: Math.max(1, Math.round(file.size / 1024)),
          })}
        </p>
      ) : null}
    </div>
  );
}
