"use client";

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from "react";
import { useLiveTopic } from "@/hooks/use-live-topic";
import { api, ensureCsrf, fetchSessionUser } from "@/lib/api";
import {
  applyPrimaryColor,
  brandDisplayName,
  clearPrimaryColor,
  type OrgBranding,
} from "@/lib/branding";
import { orgLiveChannel } from "@/lib/live-topics";
import { resolveTenant } from "@/lib/tenant";

type BrandingContextValue = {
  branding: OrgBranding | null;
  displayName: string;
  logoUrl: string | null;
  loading: boolean;
  refresh: () => Promise<void>;
};

type BrandingPayload = {
  data: OrgBranding;
};

/** Pause before each retry of a failed branding read: four reads in total. */
const BRANDING_RETRY_DELAYS_MS: readonly number[] = [1000, 2000, 4000];

/** `unavailable` means there is no session or organization to read branding for. */
type LoadOutcome = "loaded" | "unavailable" | "failed";

const BrandingContext = createContext<BrandingContextValue | null>(null);

export function BrandingProvider({ children }: { children: ReactNode }) {
  const tenant = resolveTenant();
  const channel = tenant ? orgLiveChannel(tenant, "branding") : null;
  const [branding, setBranding] = useState<OrgBranding | null>(null);
  // Organization the branding was read for. The logo request must ask for this same tenant.
  const [brandingTenant, setBrandingTenant] = useState<string | null>(null);
  const [liveReady, setLiveReady] = useState(false);
  const [loading, setLoading] = useState(true);

  const applyBranding = useCallback(
    (next: OrgBranding | null, forTenant: string | null) => {
      setBranding(next);
      setBrandingTenant(next ? forTenant : null);
      if (next) {
        applyPrimaryColor(next.primary_color);
      } else {
        clearPrimaryColor();
      }
    },
    [],
  );

  const loadBranding = useCallback(async (): Promise<LoadOutcome> => {
    try {
      await ensureCsrf();
      const session = await fetchSessionUser();
      if (!session) {
        applyBranding(null, null);
        return "unavailable";
      }
      const nextTenant = session.tenant_id || resolveTenant();
      if (!nextTenant) {
        applyBranding(null, null);
        return "unavailable";
      }
      const res = await api<BrandingPayload>("/api/v1/org/branding", {
        tenant: nextTenant,
      });
      applyBranding(res.data, nextTenant);
      return "loaded";
    } catch {
      // A failed read must not wipe a logo that is already loaded. The caller retries.
      return "failed";
    }
  }, [applyBranding]);

  const onPayload = useCallback(
    (payload: BrandingPayload) => {
      setLiveReady(true);
      applyBranding(payload.data ?? null, tenant);
      setLoading(false);
    },
    [applyBranding, tenant],
  );

  const refresh = useCallback(async () => {
    await loadBranding();
    setLoading(false);
  }, [loadBranding]);

  useLiveTopic<BrandingPayload>({
    channel,
    onPayload,
  });

  useEffect(() => {
    // Once the live channel has delivered branding, it keeps the context up to date.
    if (liveReady) {
      return;
    }
    let cancelled = false;
    let retryTimer: ReturnType<typeof setTimeout> | undefined;

    const readWithRetries = async (attempt: number): Promise<void> => {
      const outcome = await loadBranding();
      if (cancelled) {
        return;
      }
      const retryDelay = BRANDING_RETRY_DELAYS_MS[attempt];
      if (outcome === "failed" && retryDelay !== undefined) {
        retryTimer = setTimeout(() => {
          void readWithRetries(attempt + 1);
        }, retryDelay);
        return;
      }
      setLoading(false);
    };

    void readWithRetries(0);
    return () => {
      cancelled = true;
      if (retryTimer) {
        clearTimeout(retryTimer);
      }
    };
  }, [liveReady, loadBranding]);

  useEffect(() => {
    // Reset the tenant color only when the provider unmounts. Clearing it whenever the
    // live channel takes over wiped the color that the live payload had just applied.
    return () => {
      clearPrimaryColor();
    };
  }, []);

  const value = useMemo<BrandingContextValue>(() => {
    const logoPath = branding?.logo_url?.trim() || null;
    // <img> cannot send X-Tenant, so the tenant travels in the query like training media.
    const logoTenant = brandingTenant ?? resolveTenant();
    const params = new URLSearchParams();
    if (logoTenant) params.set("tenant", logoTenant);
    if (branding?.logo_path) params.set("v", branding.logo_path);
    const query = params.toString();
    return {
      branding,
      displayName: brandDisplayName(branding),
      logoUrl: logoPath ? `${logoPath}${query ? `?${query}` : ""}` : null,
      loading,
      refresh,
    };
  }, [branding, brandingTenant, loading, refresh]);

  return (
    <BrandingContext.Provider value={value}>{children}</BrandingContext.Provider>
  );
}

export function useBranding(): BrandingContextValue {
  const ctx = useContext(BrandingContext);
  if (!ctx) {
    return {
      branding: null,
      displayName: "HRneck",
      logoUrl: null,
      loading: false,
      refresh: async () => undefined,
    };
  }
  return ctx;
}
