import * as Sentry from "@sentry/nextjs";

// Browser errors and tracing for hrneck-web. Session Replay is intentionally not
// enabled: the app shows user and HR data. Empty DSN disables sending.
Sentry.init({
  dsn: process.env.NEXT_PUBLIC_SENTRY_DSN,
  environment: process.env.NEXT_PUBLIC_SENTRY_ENVIRONMENT,
  tracesSampleRate: Number(process.env.NEXT_PUBLIC_SENTRY_TRACES_SAMPLE_RATE ?? 0),
  // Same-origin relay on Cloudflare (deploy/sentry-tunnel), so browsers do not
  // call the Sentry ingest host directly. The Worker must be deployed first.
  tunnel: "/monitoring",
});

export const onRouterTransitionStart = Sentry.captureRouterTransitionStart;
