import { render } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { BrandMark } from "./brand-mark";

const brandingState = vi.hoisted(() => ({
  logoUrl: null as string | null,
  displayName: "HRneck",
  loading: false,
}));

vi.mock("@/components/branding-provider", () => ({
  useBranding: () => brandingState,
}));

describe("BrandMark", () => {
  beforeEach(() => {
    brandingState.logoUrl = null;
    brandingState.displayName = "HRneck";
    brandingState.loading = false;
  });

  it("shows the tenant logo in logo-only sidebar mode", () => {
    brandingState.logoUrl = "/api/v1/org/branding/logo?tenant=itneck&v=tenants%2Fitneck%2Flogo.webp";
    const { container } = render(<BrandMark size="lg" showName={false} />);

    expect(container.querySelector("img")?.getAttribute("src")).toBe(brandingState.logoUrl);
    expect(container.querySelector("svg")).toBeNull();
  });

  it("falls back to the HRneck mark when the tenant has no logo", () => {
    const { container } = render(<BrandMark size="lg" showName={false} />);

    expect(container.querySelector("img")).toBeNull();
    expect(container.querySelector("svg")).not.toBeNull();
  });
});
