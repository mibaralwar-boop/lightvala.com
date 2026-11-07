# Hostinger 403/404 diagnosis: 7 November 2026 (read-only)

**Method:** plain `GET`/`HEAD` requests from the Claude Code cloud session, after this session's network policy was changed to allow `lightvala.com`, `www.lightvala.com` and `staging.lightvala.com`.
- No login, no token, no POST.
- `/install/` was deliberately **not** requested, because a first visit creates setup state.

**Repository at the time:** `claude/new-session-qhuv3c` @ `f149fe9910f3bfc9d5e75aaf331d32331ef3bcf8`.

> The first probe at 06:55 UTC returned `403` from **this session's own egress proxy** (`CONNECT tunnel failed, response 403`, policy denial), not from Hostinger. Those results are discarded. Every result below came from Hostinger itself: response headers `server: hcdn`, `platform: hostinger`, `panel: hpanel`.

## Results (06:57–06:59 UTC)
| Request | Status | Body |
|---|---|---|
| `GET https://lightvala.com/` | **403** | Hostinger "403 Forbidden – Access to this resource on the server is denied!" (787 B) |
| `GET https://www.lightvala.com/` | **403** | same page |
| `GET https://lightvala.com/index.html` | **404** | Hostinger default "This Page Does Not Exist" page |
| `HEAD /index.php`, `/default.php` | 404 | — |
| `GET /api/v1/health`, `/api/index.php/v1/health` | **404** | same default 404 page (not the app's JSON) |
| `HEAD /api/`, `/api/index.php`, `/app/`, `/app.css`, `/i18n/hi.json`, `/.user.ini` | 404 | — |
| `HEAD /app/.htaccess`, `GET /.htaccess` | 403 | the host denies every `.ht*` name globally, so this does **not** show that a file exists |
| `HEAD /public_html/`, `/public_html/index.html` | 404 | no nested `public_html` |
| `HEAD /lightvala_lighthouse_deploy_v0.2.1-rc1/index.html`, `…v0.2.1-rc1.zip`, `…v0.2.0.zip`, `/lighthouse/index.html`, `/wp-login.php` | 404 | no sub-folder extraction, no leftover archive, no WordPress |
| `GET https://staging.lightvala.com/` | **no response** | the gateway could not connect upstream (502 at CONNECT). Most likely no DNS record / subdomain exists yet. Not confirmed: DNS could not be queried from this session |
| `http://…` (plain HTTP) | not testable | this environment only allows HTTPS egress, so the HTTP→HTTPS redirect has to be checked from another computer |

All six 404 bodies are byte-identical (md5 `b16e9097…`, `last-modified: 2025-04-22`). This is Hostinger's static default page, not anything from this project.

## Conclusion (evidence-based)
1. The domain **is connected** to Hostinger hosting (Hostinger CDN `hcdn` answers for apex and `www`).
2. **The application has not been deployed to the domain's document root.**
   - None of the release files exist there (`index.html`, `app.js`, `api/`, `app/`, `i18n/`).
   - The 403 on `/` is LiteSpeed refusing to list a folder that has **no index file**.
   - The 404s on `/api/...` are simply missing files. They are **not** caused by the project's `.htaccess` or rewrite rules, which are not on the server.
3. There is no sign of an existing website or data at this document root (no WordPress, no index page). This is not proof that the account is empty: other folders, databases or an extracted copy in a different domain's folder can only be seen in hPanel or the File Manager.
4. `staging.lightvala.com` is not reachable. The subdomain probably still needs to be created in hPanel and given an SSL certificate.

## Not observed / unknown (needs hPanel or File Manager access)
- The actual document-root path, its file list including hidden files, permissions and ownership.
- PHP version and extensions (web and CLI), databases, cron, SSL details.
- Whether old content exists anywhere else in the account.
- Whether Hostinger CDN is enabled in a mode that caches HTML. If it is, purge it after deployment.

## Why I could not continue to deployment from this session
This session has no write access to Hostinger:
- no Hostinger connector loaded
- no SSH/SFTP: only HTTPS egress is available, and no credentials

See `02_HOSTINGER_DEPLOY_CHECKLIST.md` for the exact owner actions.
