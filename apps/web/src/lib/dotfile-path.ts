/**
 * True when any path segment starts with a dot (for example `/.env`, `/app/.env`, `/.git/config`).
 * Such paths never belong to the app, so the proxy answers them with 404.
 * `/.well-known/` stays reachable for standards such as ACME and password-change discovery.
 */
export function isDotfilePath(pathname: string): boolean {
  let decoded: string;
  try {
    decoded = decodeURIComponent(pathname);
  } catch {
    return false;
  }

  if (decoded === "/.well-known" || decoded.startsWith("/.well-known/")) {
    return false;
  }

  return decoded.split("/").some((segment) => segment.startsWith("."));
}
