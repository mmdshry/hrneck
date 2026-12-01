"use client";

import { useEffect, useState } from "react";
import { useTranslations } from "next-intl";
import { Panel } from "@/components/ui/panel";
import { api } from "@/lib/api";
import { resolveTenant } from "@/lib/tenant";
import { toastError } from "@/lib/toast";
import { formatUploadSize } from "@/lib/uploads";

type StorageBreakdownRow = {
  source: string;
  label: string;
  file_count: number;
  bytes: number;
};

type StorageLargestFile = {
  id: number;
  name: string;
  source: string;
  source_label: string;
  size_bytes: number;
  mime: string | null;
  subject: string | null;
  created_at: string | null;
};

type StorageReport = {
  used_bytes: number;
  limit_bytes: number | null;
  remaining_bytes: number | null;
  over_limit: boolean;
  breakdown: StorageBreakdownRow[];
  largest_files: StorageLargestFile[];
};

/** Which files and items count against the organization's upload storage quota. */
export function StorageUsagePanel() {
  const t = useTranslations("org.subscription.storagePanel");
  const tCommon = useTranslations("common");
  const [report, setReport] = useState<StorageReport | null>(null);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const res = await api<{ data: StorageReport }>("/api/v1/org/storage", {
          tenant: resolveTenant(),
        });
        if (!cancelled) setReport(res.data);
      } catch (err) {
        if (!cancelled) toastError(err instanceof Error ? err.message : tCommon("loadFailed"));
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [tCommon]);

  if (!report) return null;

  return (
    <Panel title={t("title")} className="mt-8">
      <p className="text-sm text-[var(--muted-foreground)]">{t("description")}</p>
      {report.breakdown.length === 0 ? (
        <p className="mt-4 text-sm text-[var(--muted-foreground)]">{t("empty")}</p>
      ) : (
        <div className="mt-4 space-y-6">
          <section>
            <h3 className="text-sm font-semibold">{t("breakdownTitle")}</h3>
            <ul className="mt-2 divide-y divide-[var(--border)] text-sm">
              {report.breakdown.map((row) => (
                <li key={row.source} className="flex flex-wrap justify-between gap-2 py-2">
                  <span className="font-medium">{row.label}</span>
                  <span className="text-[var(--muted-foreground)]">
                    {t("filesCount", { count: row.file_count })} · {formatUploadSize(row.bytes)}
                  </span>
                </li>
              ))}
            </ul>
          </section>
          <section>
            <h3 className="text-sm font-semibold">{t("largestTitle")}</h3>
            <ul className="mt-2 divide-y divide-[var(--border)] text-sm">
              {report.largest_files.map((file) => (
                <li key={file.id} className="flex flex-wrap justify-between gap-2 py-2">
                  <span className="min-w-0 break-all">
                    <span className="font-medium">{file.name}</span>
                    <span className="block text-xs text-[var(--muted-foreground)]">
                      {file.source_label}
                      {file.subject ? ` · ${file.subject}` : ""}
                    </span>
                  </span>
                  <span className="shrink-0 text-[var(--muted-foreground)]">
                    {formatUploadSize(file.size_bytes)}
                  </span>
                </li>
              ))}
            </ul>
          </section>
        </div>
      )}
    </Panel>
  );
}
