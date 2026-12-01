import type { NextConfig } from "next";
import { withSentryConfig } from "@sentry/nextjs/config";
import createNextIntlPlugin from "next-intl/plugin";

const withNextIntl = createNextIntlPlugin("./src/i18n/request.ts");

const apiOrigin = process.env.API_ORIGIN ?? "http://127.0.0.1:8000";

const nextConfig: NextConfig = {
  experimental: {
    agentUpgrade: "security",
    // Next.js forwards /api/* rewrites with only the first 10 MB of the body (its default), which truncates uploads.
    // Keep this above the 100 MB upload validation limit in TrainingController::uploadMedia.
    proxyClientMaxBodySize: "110mb",
  },
  cacheComponents: true,
  partialPrefetching: true,
  allowedDevOrigins: [
    "hrneck.test",
    "app.hrneck.test",
    "itneck.hrneck.test",
    "test.hrneck.test",
    "company.hrneck.test",
    "*.hrneck.test",
  ],
  async headers() {
    const csp = [
      "default-src 'self'",
      "base-uri 'self'",
      "frame-ancestors 'none'",
      "object-src 'none'",
      // YouTube IFrame API loads from www.youtube.com for lesson video completion tracking.
      "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://challenges.cloudflare.com https://www.youtube.com",
      "style-src 'self' 'unsafe-inline'",
      "img-src 'self' data: blob:",
      "font-src 'self' data:",
      // Browser error and trace reports go to Sentry (hrneck-web).
      "connect-src 'self' ws: wss: https://*.ingest.de.sentry.io https://*.ingest.sentry.io",
      // Turnstile renders its challenge inside this iframe; lesson videos embed YouTube and Vimeo players.
      "frame-src https://challenges.cloudflare.com https://www.youtube.com https://player.vimeo.com",
      "form-action 'self'",
    ].join("; ");

    return [
      {
        source: "/:path*",
        headers: [
          { key: "Content-Security-Policy", value: csp },
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
        ],
      },
    ];
  },
  async redirects() {
    return [
      // The learner portal is the user dashboard; query strings (course, enrollment) carry over.
      { source: "/learn", destination: "/portal", permanent: false },
      { source: "/learn/:path*", destination: "/portal", permanent: false },
      // Knowledge base is its own workspace section with its own permissions.
      { source: "/org/ticketing/kb", destination: "/org/kb", permanent: false },
      // PDF archives moved into the Reporting screen as its PDF tab.
      { source: "/org/reports/export", destination: "/org/reports", permanent: true },
    ];
  },
  async rewrites() {
    return [
      { source: "/api/:path*", destination: `${apiOrigin}/api/:path*` },
      { source: "/sanctum/:path*", destination: `${apiOrigin}/sanctum/:path*` },
      { source: "/broadcasting/:path*", destination: `${apiOrigin}/broadcasting/:path*` },
      { source: "/t/:path*", destination: `${apiOrigin}/t/:path*` },
    ];
  },
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

// Source maps upload only when SENTRY_AUTH_TOKEN is set (builds on the server).
export default withSentryConfig(withNextIntl(nextConfig), {
  org: process.env.SENTRY_ORG,
  project: process.env.SENTRY_PROJECT,
  authToken: process.env.SENTRY_AUTH_TOKEN,
  silent: !process.env.CI,
});
