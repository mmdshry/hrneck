import { describe, expect, it } from "vitest";
import {
  checkUploadSize,
  formatUploadSize,
  IMAGE_UPLOAD_MAX_BYTES,
  UPLOAD_MAX_BYTES,
  uploadLimitFor,
} from "./uploads";

const MB = 1024 * 1024;

describe("upload size limits", () => {
  it("uses 100 MB as the general cap and 10 MB for images", () => {
    expect(UPLOAD_MAX_BYTES).toBe(100 * MB);
    expect(IMAGE_UPLOAD_MAX_BYTES).toBe(10 * MB);
    expect(uploadLimitFor({ type: "application/pdf" })).toBe(UPLOAD_MAX_BYTES);
    expect(uploadLimitFor({ type: "image/png" })).toBe(IMAGE_UPLOAD_MAX_BYTES);
  });

  it("accepts a file exactly at the limit and rejects one byte over", () => {
    expect(checkUploadSize({ size: UPLOAD_MAX_BYTES, type: "video/mp4" })).toEqual({ ok: true });
    expect(checkUploadSize({ size: UPLOAD_MAX_BYTES + 1, type: "video/mp4" })).toEqual({
      ok: false,
      maxBytes: UPLOAD_MAX_BYTES,
    });
  });

  it("applies the image cap to images even when they are under 100 MB", () => {
    expect(checkUploadSize({ size: 11 * MB, type: "image/jpeg" })).toEqual({
      ok: false,
      maxBytes: IMAGE_UPLOAD_MAX_BYTES,
    });
    expect(checkUploadSize({ size: 10 * MB, type: "image/jpeg" })).toEqual({ ok: true });
  });

  it("accepts an explicit smaller limit for forms with their own cap", () => {
    expect(checkUploadSize({ size: 3 * MB, type: "text/csv" }, 5 * MB)).toEqual({ ok: true });
    expect(checkUploadSize({ size: 6 * MB, type: "text/csv" }, 5 * MB)).toEqual({
      ok: false,
      maxBytes: 5 * MB,
    });
  });

  it("formats sizes for the hint and error text", () => {
    expect(formatUploadSize(UPLOAD_MAX_BYTES)).toBe("100 MB");
    expect(formatUploadSize(2 * MB)).toBe("2 MB");
    expect(formatUploadSize(MB + MB / 2)).toBe("1.5 MB");
  });
});
