import { test, expect } from "@playwright/test";
import { ORG_STORAGE_STATE, TENANT_ORIGIN } from "./helpers/auth";

test.use({ baseURL: TENANT_ORIGIN, storageState: ORG_STORAGE_STATE });

test.describe("DataTable filters", () => {
  test("ticketing queue exposes search and column filters", async ({ page }) => {
    test.setTimeout(90_000);
    await page.goto("/org/ticketing");
    await expect(page.getByRole("heading", { name: "Ticketing" })).toBeVisible();
    // Empty queues render EmptyState (no column filter row). Seed one ticket first.
    await page.getByRole("button", { name: "New ticket" }).click();
    const newTicketDialog = page.getByRole("dialog", { name: "New ticket" });
    await expect(newTicketDialog.locator("#new-ticket-desk")).not.toHaveValue("", { timeout: 20_000 });
    await newTicketDialog.locator("#new-ticket-summary").fill(`Filter seed ${Date.now()}`);
    await newTicketDialog.getByRole("button", { name: "Create ticket" }).click();
    await page.waitForURL(/\/org\/ticketing\/tickets\/\d+/, { timeout: 30_000 });
    await page.goto("/org/ticketing");
    await expect(page.getByLabel("Search table").filter({ visible: true })).toBeVisible({
      timeout: 20_000,
    });
    // Column filters sit in a desktop table row; on mobile they live in a sheet.
    // Both mount in the DOM — always user a visible control.
    let filterNumber = page.getByLabel("Filter Number").filter({ visible: true });
    if ((await filterNumber.count()) === 0) {
      await page.getByRole("button", { name: /^Filters/i }).filter({ visible: true }).click();
      filterNumber = page.getByLabel("Filter Number").filter({ visible: true });
    }
    await expect(filterNumber.first()).toBeVisible();
    const search = page.getByLabel("Search table").filter({ visible: true });
    await search.fill("INC");
    await expect(search).toHaveValue("INC");
  });

  test("reports users section has searchable DataTable", async ({ page }) => {
    test.setTimeout(90_000);
    await page.goto("/org/reports");
    await expect(page.getByRole("heading", { name: /Reports/i }).first()).toBeVisible({
      timeout: 20_000,
    });
    const usersTab = page.getByRole("tab", { name: "Users", exact: true });
    await expect(usersTab).toBeVisible();
    // A click during hydration is dropped and the page stays on Overview.
    await expect(async () => {
      if ((await usersTab.getAttribute("aria-selected")) !== "true") {
        await usersTab.click();
      }
      await expect(usersTab).toHaveAttribute("aria-selected", "true");
    }).toPass();
    await expect(page.getByRole("tabpanel").getByLabel("Search table").first()).toBeVisible({
      timeout: 20_000,
    });
  });

  test("portal kb uses DataTable search", async ({ page }) => {
    test.setTimeout(90_000);
    await page.goto("/portal/kb");
    await expect(page.getByRole("heading", { name: /Knowledge base/i })).toBeVisible();
    await expect(page.getByLabel("Search table")).toBeVisible();
  });
});
