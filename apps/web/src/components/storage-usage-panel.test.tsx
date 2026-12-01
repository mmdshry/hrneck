import { render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { StorageUsagePanel } from "./storage-usage-panel";

const { apiMock, toastErrorMock } = vi.hoisted(() => ({
  apiMock: vi.fn(),
  toastErrorMock: vi.fn(),
}));

vi.mock("next-intl", () => ({
  useTranslations: () => (key: string, values?: Record<string, unknown>) =>
    values
      ? `${key} ${Object.entries(values)
          .map(([name, value]) => `${name}=${String(value)}`)
          .join(" ")}`
      : key,
}));

vi.mock("@/lib/api", () => ({
  api: (...args: unknown[]) => apiMock(...args),
}));

vi.mock("@/lib/tenant", () => ({
  resolveTenant: () => "acme",
}));

vi.mock("@/lib/toast", () => ({
  toastError: (message: string) => toastErrorMock(message),
}));

const MB = 1024 * 1024;

const report = {
  used_bytes: 3 * MB,
  limit_bytes: 5 * MB,
  remaining_bytes: 2 * MB,
  over_limit: false,
  breakdown: [
    { source: "training_media", label: "Training media", file_count: 2, bytes: 2 * MB },
    { source: "ticket_attachment", label: "Ticket attachments", file_count: 1, bytes: 1 * MB },
  ],
  largest_files: [
    {
      id: 7,
      name: "handbook.pdf",
      source: "training_media",
      source_label: "Training media",
      size_bytes: 2 * MB,
      mime: "application/pdf",
      subject: "Safety course",
      created_at: "2026-11-30T10:00:00Z",
    },
  ],
};

describe("StorageUsagePanel", () => {
  beforeEach(() => {
    apiMock.mockReset();
    toastErrorMock.mockReset();
  });

  it("requests the storage report for the resolved tenant", async () => {
    apiMock.mockResolvedValue({ data: report });

    render(<StorageUsagePanel />);

    await screen.findByText("handbook.pdf");
    expect(apiMock).toHaveBeenCalledWith("/api/v1/org/storage", { tenant: "acme" });
  });

  it("lists what occupies the quota by source and the largest files", async () => {
    apiMock.mockResolvedValue({ data: report });

    render(<StorageUsagePanel />);

    expect(await screen.findByText("Ticket attachments")).toBeTruthy();
    expect(screen.getByText("filesCount count=2 · 2 MB")).toBeTruthy();
    expect(screen.getByText("handbook.pdf")).toBeTruthy();
    expect(screen.getByText("Training media · Safety course")).toBeTruthy();
  });

  it("shows the empty state when no file counts against the quota", async () => {
    apiMock.mockResolvedValue({
      data: { ...report, used_bytes: 0, remaining_bytes: 5 * MB, breakdown: [], largest_files: [] },
    });

    render(<StorageUsagePanel />);

    expect(await screen.findByText("empty")).toBeTruthy();
    expect(screen.queryByText("breakdownTitle")).toBeNull();
  });

  it("reports a failed load and renders nothing", async () => {
    apiMock.mockRejectedValue(new Error("Storage report unavailable"));

    const { container } = render(<StorageUsagePanel />);

    await waitFor(() => expect(toastErrorMock).toHaveBeenCalledWith("Storage report unavailable"));
    expect(container.firstChild).toBeNull();
  });
});
