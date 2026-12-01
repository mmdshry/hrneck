import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import type { SessionSubscription } from "@/lib/session";
import { SubscriptionUsageCard } from "./subscription-usage-card";

vi.mock("next-intl", () => ({
  useLocale: () => "en",
  useTranslations: () => (key: string, values?: Record<string, unknown>) =>
    values
      ? `${key} ${Object.entries(values)
          .map(([name, value]) => `${name}=${String(value)}`)
          .join(" ")}`
      : key,
}));

const subscription: SessionSubscription = {
  plan_name: "Growth",
  status: "active",
  effective_status: "active",
  read_only: false,
  ends_at: null,
  over_limit: true,
  usage: {
    users: { used: 9, limit: 5, over_limit: true },
  },
};

describe("SubscriptionUsageCard", () => {
  it("shows the plan, the status, and usage against each limit", () => {
    render(<SubscriptionUsageCard subscription={subscription} />);

    expect(screen.getByText("Growth")).toBeTruthy();
    expect(screen.getByText("statuses.active")).toBeTruthy();
    expect(screen.getByText("usedOfLimit used=9 limit=5")).toBeTruthy();
    expect(screen.getByText("overLimit")).toBeTruthy();
  });

  it("marks the user bar with its current usage", () => {
    render(<SubscriptionUsageCard subscription={subscription} />);

    const bar = screen.getByRole("progressbar", { name: "users" });
    expect(bar.getAttribute("aria-valuenow")).toBe("9");
    expect(bar.getAttribute("aria-valuemax")).toBe("5");
  });

  it("shows storage used against its quota in megabytes", () => {
    render(
      <SubscriptionUsageCard
        subscription={{
          ...subscription,
          storage: { used_bytes: 1024 * 1024, limit_bytes: 5 * 1024 * 1024, over_limit: false },
        }}
      />,
    );

    expect(screen.getByText("usedOfLimit used=1 MB limit=5 MB")).toBeTruthy();
    const bar = screen.getByRole("progressbar", { name: "storage" });
    expect(bar.getAttribute("aria-valuenow")).toBe(String(1024 * 1024));
    expect(bar.getAttribute("aria-valuemax")).toBe(String(5 * 1024 * 1024));
  });

  it("shows storage as unlimited when the plan has no storage quota", () => {
    render(
      <SubscriptionUsageCard
        subscription={{
          ...subscription,
          storage: { used_bytes: 1024 * 1024, limit_bytes: null, over_limit: false },
        }}
      />,
    );

    expect(screen.getByText("usedUnlimited used=1 MB")).toBeTruthy();
    expect(screen.queryByRole("progressbar", { name: "storage" })).toBeNull();
  });

  it("hides the storage row when the session carries no storage usage", () => {
    render(<SubscriptionUsageCard subscription={subscription} />);

    expect(screen.queryByText("storage")).toBeNull();
    expect(screen.queryByRole("progressbar", { name: "storage" })).toBeNull();
  });

  it("renders nothing without a subscription", () => {
    const { container } = render(<SubscriptionUsageCard subscription={undefined} />);

    expect(container.firstChild).toBeNull();
  });
});
