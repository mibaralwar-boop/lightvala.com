# Hostinger web deployment checklist (LOCAL / hPanel / HOSTINGER SSH): v0.2.1-rc2

**Package:** `lightvala_lighthouse_deploy_v0.2.1-rc2.zip`.
- Built from commit `2a71faa` (local tag `v0.2.1-rc2`); its `public_html` is identical to `e78a292`, where all suites were run.
- Built twice with identical hashes: reproducible.
- 115 entries, no path traversal or symlinks, root maps onto `public_html`, byte-identical to the tested tree.
- rc2 = rc1 + the authorize-before-validate fixes. **Use rc2, not rc1.**

```
SHA-256  239cad868495233d74dc6756e79d9511864cf9974302b0616c2884b0d43a9291  lightvala_lighthouse_deploy_v0.2.1-rc2.zip
SHA-256  1e6b8541347e6dcb08f4d79245d78ab79817aa0ee150c89b2b12c15a8d954bc2  lighthouse_source_v0.2.1-rc2.zip
```

Rules for this deployment:
- **Staging first.** Production only after the WEB staging gates in `03_WEB_STAGING_ACCEPTANCE.md` pass.
- Never use `chmod 777`.
- Never delete `.htaccess` files.
- Never use hPanel "Password Protect Directories" on the app: it consumes the `Authorization` header that logins need.

## Route A: let Claude Code do it (preferred; least manual work)
1. At https://claude.ai/customize/connectors, add Hostinger's official connector (custom connector URL `https://mcp.hostinger.com`, sign in with your Hostinger account).
2. Start a **new** Claude Code session on this repository, in the `lightvala.com` cloud environment (already created; it allows `lightvala.com`, `www.` and `staging.`). Connectors are only read when a session starts.
3. Ask it to continue from `docs/web-release/`. It can then read the document roots and file lists, create the staging subdomain and database, deploy, add cron jobs, and run every check itself. The tool list comes from Hostinger's README, read in summary form: verify it in that session before relying on it.

## Route B: you do it in hPanel (about 30 minutes)

### B1. Look before changing anything (hPanel → Websites → lightvala.com)
1. **Files → File Manager**. Note the folder the domain points to, usually `domains/lightvala.com/public_html`.
2. Turn on **Show hidden files**.
3. If there is **anything** in that folder, select all → **Download/Compress** and keep the backup on your computer. The diagnosis suggests it is empty.
4. **Databases → Management**: note which databases already exist. **Do not delete any.**
5. **Advanced → PHP Configuration**: set PHP **8.3**. Extensions on: `pdo_mysql`, `mbstring`, `gd`, `sodium`, `fileinfo`, `curl`, `exif`.
6. **Performance → CDN**: if it is on, use **Development mode** while installing, and **Purge cache** after each deployment.

### B2. Staging (`staging.lightvala.com`)
1. **Domains → Subdomains** → create `staging` with a custom folder **outside** the main `public_html` if offered (e.g. `staging_lightvala`).
2. **Security → SSL** → issue SSL for `staging.lightvala.com`. Wait until `https://staging.lightvala.com` opens. It currently does not resolve.
3. **Databases** → create a **new empty** database + user (e.g. `…_lh_staging`).
4. File Manager → staging folder → upload the deploy ZIP → right-click → **Extract** here (not into a sub-folder) → delete the ZIP.
5. Open `https://staging.lightvala.com/install/`. Copy the token from `app/config/setup_token.php` (File Manager → Edit), then do steps 2–6 of `public_html/app/docs/DEPLOY_LIGHTVALA.md` §3.
   - Firm code e.g. `lh-staging`.
   - Use test accounts only.
   - Copy the staging `APP_KEY` offline.
6. **Advanced → Cron Jobs**: add the two commands shown on the installer's last page (`cron.php` every 5 minutes, `backup.php` daily). Use the PHP 8.3 binary hPanel shows.
7. Tell Claude "staging installed". With the network allow-list in place, it can then run S2–S6 and S11 from the cloud. S1/S4 come from the installer and the Admin Security-check screen; S7–S9 need cron output and SSH/File Manager.

### B3. Production (only after staging approval)
Same as B2, on `lightvala.com`'s own folder:
- a **separate empty** database
- a new `APP_KEY` (copy it offline)
- the **same ZIP with the same SHA-256**
- staging data is never copied over

Then `DEPLOY_LIGHTVALA.md` §5 checks 1–16, and purge the CDN cache.

## Route C: Hostinger SSH (Premium supports SSH: hPanel → Advanced → SSH Access)
```bash
# [LOCAL] check the package
sha256sum -c SHA256SUMS.txt
```
```bash
# [LOCAL] upload it outside the web root
scp -P <port from hPanel> lightvala_lighthouse_deploy_v0.2.1-rc2.zip <user>@<host>:~/
```
```bash
# [HOSTINGER SSH] check the target folder (it should be empty)
ls -la ~/domains/staging.lightvala.com/public_html/
```
```bash
# [HOSTINGER SSH] extract and remove the archive
cd ~/domains/staging.lightvala.com/public_html && unzip -q ~/lightvala_lighthouse_deploy_v0.2.1-rc2.zip && rm ~/lightvala_lighthouse_deploy_v0.2.1-rc2.zip
```
```bash
# [HOSTINGER SSH] check the PHP binaries the cron jobs will use
which php; php -v; ls /opt/alt/php83/usr/bin/php 2>/dev/null
```
Paths differ per account: use the ones `ls` shows, never the `u123456789` examples.

## After any route: send these to Claude (no secrets)
- Installer step 3 result (PASS/FAIL table) and the Admin → Security check result.
- The cron output lines from hPanel (Cron Jobs → View output), next day.
- Nothing from `config.php`. Never paste `APP_KEY`, passwords or API keys into chat.
