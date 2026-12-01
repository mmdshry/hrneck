// Sentry tunnel for hrneck.com.
//
// Browser and server SDKs POST Sentry envelopes to a same-origin path
// (/monitoring). This Worker reads the DSN from the envelope header, checks the
// project ID against an allowlist, and forwards the untouched body to the
// configured Sentry ingest host. It is not an open proxy: unknown projects and
// unexpected DSN hosts get 403, and the upstream host never comes from the request.

const MAX_BODY_BYTES = 1024 * 1024;

export default {
  async fetch(request, env) {
    if (request.method !== "POST") {
      return new Response("Method Not Allowed", { status: 405, headers: { Allow: "POST" } });
    }

    const declaredLength = Number(request.headers.get("content-length") ?? 0);
    if (declaredLength > MAX_BODY_BYTES) {
      return new Response("Payload Too Large", { status: 413 });
    }

    const encoding = (request.headers.get("content-encoding") ?? "identity").trim().toLowerCase();
    if (encoding !== "identity" && encoding !== "gzip") {
      return new Response("Unsupported Media Type", { status: 415 });
    }

    const raw = await request.arrayBuffer();
    if (raw.byteLength > MAX_BODY_BYTES) {
      return new Response("Payload Too Large", { status: 413 });
    }

    let plain;
    try {
      plain = encoding === "gzip" ? await gunzip(raw) : raw;
    } catch {
      return new Response("Bad Request", { status: 400 });
    }
    if (plain === null) {
      return new Response("Payload Too Large", { status: 413 });
    }

    const target = parseEnvelopeDsn(plain);
    if (!target) {
      return new Response("Bad Request", { status: 400 });
    }

    const ingestHost = env.SENTRY_INGEST_HOST;
    const allowedProjects = (env.SENTRY_PROJECT_IDS ?? "")
      .split(",")
      .map((id) => id.trim())
      .filter(Boolean);
    const tunnelHost = new URL(request.url).host;

    // Fail closed: nothing is forwarded until both variables are configured.
    if (!ingestHost || !allowedProjects.includes(target.projectId)) {
      return new Response("Forbidden", { status: 403 });
    }

    // The DSN host is either the real ingest host (browser SDK with tunnel)
    // or this tunnel's own host (server SDK pointed at /monitoring).
    if (target.host !== ingestHost && target.host !== tunnelHost) {
      return new Response("Forbidden", { status: 403 });
    }

    const headers = { "Content-Type": "application/x-sentry-envelope" };
    if (encoding === "gzip") {
      headers["Content-Encoding"] = "gzip";
    }

    const upstream = await fetch(`https://${ingestHost}/api/${target.projectId}/envelope/`, {
      method: "POST",
      headers,
      body: raw,
    });

    // Pass rate-limit signals back so the SDK backs off instead of retrying.
    const responseHeaders = new Headers();
    for (const name of ["content-type", "x-sentry-rate-limits", "retry-after"]) {
      const value = upstream.headers.get(name);
      if (value) {
        responseHeaders.set(name, value);
      }
    }

    return new Response(upstream.body, { status: upstream.status, headers: responseHeaders });
  },
};

// An envelope starts with a JSON header line that contains the DSN.
function parseEnvelopeDsn(bytes) {
  const text = new TextDecoder().decode(bytes);
  const newline = text.indexOf("\n");
  const headerLine = newline === -1 ? text : text.slice(0, newline);

  let dsn;
  try {
    dsn = new URL(JSON.parse(headerLine).dsn);
  } catch {
    return null;
  }

  const projectId = dsn.pathname.split("/").filter(Boolean).pop();
  return projectId ? { host: dsn.host, projectId } : null;
}

// Decompresses a gzip body. Returns null when the output exceeds the size limit.
async function gunzip(bytes) {
  const stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream("gzip"));
  const reader = stream.getReader();
  const chunks = [];
  let total = 0;

  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    total += value.byteLength;
    if (total > MAX_BODY_BYTES) {
      await reader.cancel();
      return null;
    }
    chunks.push(value);
  }

  const out = new Uint8Array(total);
  let offset = 0;
  for (const chunk of chunks) {
    out.set(chunk, offset);
    offset += chunk.byteLength;
  }
  return out;
}
