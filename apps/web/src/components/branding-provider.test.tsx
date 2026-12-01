import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { SessionUser } from "@/lib/session";
import { BrandingProvider, useBranding } from "./branding-provider";

const apiMock = vi.hoisted(() => vi.fn());
const fetchSessionUserMock = vi.hoisted(() => vi.fn());
const liveTopic = vi.hoisted(() => ({
  onPayload: null as ((payload: { data: unknown }) => void) | null,
}));

vi.mock("@/lib/api", () => ({
  api: (...args: unknown[]) => apiMock(...args),
  ensureCsrf: vi.fn(async () => undefined),
  fetchSessionUser: () => fetchSessionUserMock(),
}));

vi.mock("@/hooks/use-live-topic", () => ({
  useLiveTopic: (options: { onPayload: (payload: { data: unknown }) => void }) => {
    liveTopic.onPayload = options.onPayload;
    return { status: "connecting", error: null };
  },
}));

vi.mock("@/lib/tenant", () => ({
  resolveTenant: () => "itneck",
}));

const LOGO_PATH = "tenants/itneck/branding/logo-1.webp";

function sessionUser(overrides: Partial<SessionUser> = {}): SessionUser {
  return {
    id: 7,
    name: "Ada Lovelace",
    email: "ada@itneck.test",
    tenant_id: "itneck",
    roles: ["learner"],
    permissions: [],
    is_platform_staff: false,
    ...overrides,
  };
}

function brandingPayload() {
  return {
    data: {
      display_name: null,
      primary_color: "#115e59",
      logo_path: LOGO_PATH,
      logo_url: "/api/v1/org/branding/logo",
      timezone: "UTC",
    },
  };
}

function logoFor(tenant: string): string {
  return `/api/v1/org/branding/logo?${new URLSearchParams({ tenant, v: LOGO_PATH }).toString()}`;
}

function Probe() {
  const { logoUrl, refresh } = useBranding();
  return (
    <div>
      <span data-testid="logo">{logoUrl ?? "none"}</span>
      <button type="button" onClick={() => void refresh()}>
        refresh
      </button>
    </div>
  );
}

function renderProvider() {
  return render(
    <BrandingProvider>
      <Probe />
    </BrandingProvider>,
  );
}

async function settle(ms = 0) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms);
  });
}

function logoText(): string | null {
  return screen.getByTestId("logo").textContent;
}

describe("BrandingProvider", () => {
  beforeEach(() => {
    vi.useFakeTimers();
    apiMock.mockReset();
    fetchSessionUserMock.mockReset();
    fetchSessionUserMock.mockResolvedValue(sessionUser());
    liveTopic.onPayload = null;
  });

  afterEach(() => {
    vi.useRealTimers();
    for (const name of ["--primary", "--ring", "--color-primary", "--color-ring"]) {
      document.documentElement.style.removeProperty(name);
    }
  });

  it("retries a failed branding read and shows the logo once it arrives", async () => {
    apiMock
      .mockRejectedValueOnce(new Error("Too many requests"))
      .mockResolvedValueOnce(brandingPayload());
    renderProvider();

    await settle(0);
    expect(logoText()).toBe("none");
    expect(apiMock).toHaveBeenCalledTimes(1);

    await settle(1000);
    await settle(0);
    expect(apiMock).toHaveBeenCalledTimes(2);
    expect(logoText()).toBe(logoFor("itneck"));
  });

  it("keeps a loaded logo when a later refresh fails", async () => {
    apiMock.mockResolvedValueOnce(brandingPayload());
    renderProvider();
    await settle(0);
    expect(logoText()).toBe(logoFor("itneck"));

    apiMock.mockRejectedValue(new Error("Network down"));
    fireEvent.click(screen.getByRole("button", { name: "refresh" }));
    await settle(0);
    await settle(10_000);

    expect(logoText()).toBe(logoFor("itneck"));
    expect(apiMock).toHaveBeenCalledTimes(2);
  });

  it("clears the branding when there is no signed-in session", async () => {
    fetchSessionUserMock.mockResolvedValue(null);
    renderProvider();

    await settle(0);
    expect(logoText()).toBe("none");
    expect(apiMock).not.toHaveBeenCalled();
  });

  it("requests the logo for the organization the branding was read for", async () => {
    fetchSessionUserMock.mockResolvedValue(sessionUser({ tenant_id: "company" }));
    apiMock.mockResolvedValueOnce(brandingPayload());
    renderProvider();

    await settle(0);
    expect(apiMock).toHaveBeenCalledWith("/api/v1/org/branding", { tenant: "company" });
    expect(logoText()).toBe(logoFor("company"));
  });

  it("keeps the tenant colour applied after the live channel delivers branding", async () => {
    apiMock.mockReturnValue(new Promise(() => undefined));
    renderProvider();
    await settle(0);

    act(() => {
      liveTopic.onPayload?.(brandingPayload());
    });
    await settle(0);

    expect(logoText()).toBe(logoFor("itneck"));
    expect(document.documentElement.style.getPropertyValue("--primary")).toBe("#115e59");
  });
});
