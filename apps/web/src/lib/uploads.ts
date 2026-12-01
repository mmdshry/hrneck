const MB = 1024 * 1024;

/**
 * Largest file accepted by training media, checklist files and ticket attachments.
 * Keep in sync with `uploads.max_kb` in apps/api/config/uploads.php.
 */
export const UPLOAD_MAX_BYTES = 100 * MB;

/**
 * Raster images are decoded in memory on the server, so they have a lower cap.
 * Keep in sync with `uploads.image_max_kb` in apps/api/config/uploads.php.
 */
export const IMAGE_UPLOAD_MAX_BYTES = 10 * MB;

/** Avatar and logo uploads (`max:2048` on the server). */
export const AVATAR_MAX_BYTES = 2 * MB;
export const LOGO_MAX_BYTES = 2 * MB;

/** User CSV import (`max:5120` on the server). */
export const CSV_IMPORT_MAX_BYTES = 5 * MB;

export type UploadSizeCheck = { ok: true } | { ok: false; maxBytes: number };

/** Image uploads get the image cap, everything else the general cap. */
export function uploadLimitFor(file: Pick<File, "type">): number {
  return file.type.startsWith("image/") ? IMAGE_UPLOAD_MAX_BYTES : UPLOAD_MAX_BYTES;
}

export function checkUploadSize(
  file: Pick<File, "size" | "type">,
  maxBytes: number = uploadLimitFor(file),
): UploadSizeCheck {
  return file.size > maxBytes ? { ok: false, maxBytes } : { ok: true };
}

/** Whole megabytes print without decimals ("100 MB"), anything else with one decimal ("2.5 MB"). */
export function formatUploadSize(bytes: number): string {
  const megabytes = bytes / MB;
  return `${Number.isInteger(megabytes) ? megabytes : megabytes.toFixed(1)} MB`;
}
