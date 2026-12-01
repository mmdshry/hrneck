import { test, expect } from "@playwright/test";
import { ORG_STORAGE_STATE, TENANT_ORIGIN } from "./helpers/auth";

test.use({ baseURL: TENANT_ORIGIN, storageState: ORG_STORAGE_STATE });

test.describe("Learner portal", () => {
  test("assigns a course then shows progress in /portal", async ({ page }) => {
    test.setTimeout(120_000);
    // page.evaluate below calls same-origin /api routes and reads XSRF-TOKEN, so open the app origin first.
    await page.goto("/org");

    const result = await page.evaluate(async () => {
      const xsrf = decodeURIComponent(
        document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? "",
      );
      const headers = (extra: Record<string, string> = {}) => ({
        "X-Tenant": "itneck",
        Accept: "application/json",
        "X-XSRF-TOKEN": xsrf,
        "X-Requested-With": "XMLHttpRequest",
        ...extra,
      });

      const coursesRes = await fetch("/api/v1/org/training/courses", {
        credentials: "include",
        headers: headers(),
      });
      const coursesBody = await coursesRes.json();
      const courseId = coursesBody.data?.[0]?.id;
      if (!coursesRes.ok || !courseId) {
        return { ok: false as const, step: "courses", status: coursesRes.status };
      }

      const orgUserRes = await fetch("/api/v1/org/users", {
        method: "POST",
        credentials: "include",
        headers: headers({ "Content-Type": "application/json" }),
        body: JSON.stringify({
          email: "admin@itneck.test",
          first_name: "Org",
          last_name: "Admin",
          department: "Security",
          timezone: "UTC",
        }),
      });
      let orgUserId: number | undefined;
      if (orgUserRes.status === 201) {
        orgUserId = (await orgUserRes.json()).data?.id;
      } else {
        const existing = await fetch("/api/v1/org/users?q=admin%40itneck.test", {
          credentials: "include",
          headers: headers(),
        });
        orgUserId = (await existing.json()).data?.[0]?.id;
      }
      if (!orgUserId) {
        return { ok: false as const, step: "user", status: orgUserRes.status };
      }

      const assignRes = await fetch("/api/v1/org/training/assign", {
        method: "POST",
        credentials: "include",
        headers: headers({ "Content-Type": "application/json" }),
        body: JSON.stringify({
          course_id: courseId,
          org_user_ids: [orgUserId],
        }),
      });
      if (!assignRes.ok) {
        return { ok: false as const, step: "assign", status: assignRes.status };
      }

      return { ok: true as const };
    });

    expect(result.ok).toBeTruthy();

    await page.goto("/portal");
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
    await expect(
      page.getByText(/security fundamentals|learner portal|progress|assigned/i).first(),
    ).toBeVisible({ timeout: 20_000 });
  });
});
