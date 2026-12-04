# Cloudflare DNS for hrneck.com

Nameservers are Cloudflare (`gabriella.ns.cloudflare.com`, `leif.ns.cloudflare.com`).
Named hosts below have their own cPanel vhosts and AutoSSL certificates. A new tenant subdomain does not: `ProvisionTenant` only creates the application database and domain row.

## Required records (proxied / orange cloud)

Point all of these to origin `15.204.81.140` (A) or CNAME to `hrneck.com` if apex A already exists.

| Type | Name | Content | Proxy |
|------|------|---------|-------|
| A | `hrneck.com` | `15.204.81.140` | Proxied |
| A or CNAME | `www` | `15.204.81.140` or `hrneck.com` | Proxied |
| A or CNAME | `admin` | `15.204.81.140` or `hrneck.com` | Proxied |
| A or CNAME | `api` | `15.204.81.140` or `hrneck.com` | Proxied |
| A or CNAME | `app` | `15.204.81.140` or `hrneck.com` | Proxied |
| A or CNAME | `itneck` | `15.204.81.140` or `hrneck.com` | Proxied |
| A or CNAME | `test` | `15.204.81.140` or `hrneck.com` | Proxied |
| A or CNAME | `company` | `15.204.81.140` or `hrneck.com` | Proxied |
| A | `*` | `15.204.81.140` | Proxied (tenant wildcard) |

SSL/TLS mode: **Full (strict)**. Leave it on strict.

AutoSSL does not cover tenant subdomains created later. `A *.hrneck.com` is proxied, so Cloudflare connects to the origin using the tenant hostname. The origin answers those names from the wildcard vhost in [apache-wildcard-tenant.conf](apache-wildcard-tenant.conf), installed at `/etc/apache2/conf.d/includes/post_virtualhost_global.conf`. That vhost uses a Let's Encrypt certificate for `hrneck.com` and `*.hrneck.com`, issued with a DNS-01 challenge through the Cloudflare API. The available API token can edit DNS and cannot create Cloudflare Origin CA certificates. Exact vhosts keep their own AutoSSL certificates. The wildcard key and certificate live only on the server under `/etc/ssl/hrneck/` and are not stored in this repo.

## API alternative

If a Cloudflare API token with `Zone.DNS:Edit` for `hrneck.com` is available:

```bash
export CF_API_TOKEN=...
export CF_ZONE_ID=...   # or look up via /zones?name=hrneck.com
# create A records as above via POST /zones/$CF_ZONE_ID/dns_records
```
