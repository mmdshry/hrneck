import { describe, expect, it } from "vitest";
import { isDotfilePath } from "./dotfile-path";

describe("isDotfilePath", () => {
  it("flags dotfile probes at the root and nested under an app prefix", () => {
    expect(isDotfilePath("/.env")).toBe(true);
    expect(isDotfilePath("/app/.env")).toBe(true);
    expect(isDotfilePath("/.git/config")).toBe(true);
    expect(isDotfilePath("/org/.htaccess")).toBe(true);
  });

  it("flags encoded dot segments", () => {
    expect(isDotfilePath("/%2Eenv")).toBe(true);
    expect(isDotfilePath("/app/%2eenv")).toBe(true);
  });

  it("keeps /.well-known reachable", () => {
    expect(isDotfilePath("/.well-known/acme-challenge/token")).toBe(false);
    expect(isDotfilePath("/.well-known")).toBe(false);
  });

  it("leaves normal app paths alone", () => {
    expect(isDotfilePath("/")).toBe(false);
    expect(isDotfilePath("/org/training")).toBe(false);
    expect(isDotfilePath("/portal/my-courses")).toBe(false);
    expect(isDotfilePath("/login")).toBe(false);
    expect(isDotfilePath("/org/training/media/12")).toBe(false);
  });

  it("does not throw on malformed percent-encoding", () => {
    expect(isDotfilePath("/%E0%A4%A")).toBe(false);
  });
});
