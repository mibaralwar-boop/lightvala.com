#!/usr/bin/env python3
"""Upload an extracted deploy tree to a Hostinger website via the official API (TUS 1.0.0), file by file.

    python3 -I tools/hostinger_upload.py <local_dir> <username> <domain> <remote_prefix> [--dry-run]

- remote_prefix is relative to the website's public_html ("" = public_html itself, "staging-lightvala" = sub-folder).
- Only the files present in <local_dir> are written (override=true for exactly those paths). Nothing is deleted, so
  files that already exist on the server and are not in the package (e.g. a host-managed .env) are left untouched.
- The Hostinger API token is injected by the session's network proxy; upload keys are kept in memory and never printed.
- Afterwards the remote listing is compared path-by-path and size-by-size with the local tree.
"""
import json
import os
import subprocess
import sys
import time
from urllib.parse import quote

API = "https://developers.hostinger.com/api/hosting/v1"


_AUTH_FILE = None


def _auth_args():
    """CI (GitHub Actions): token from the HOSTINGER_API_TOKEN secret, passed to curl via a 0600 header file (never on the
    command line, never printed). Interactive session: nothing — the session proxy injects the token."""
    global _AUTH_FILE
    tok = os.environ.get("HOSTINGER_API_TOKEN")
    if not tok:
        return []
    if _AUTH_FILE is None:
        import atexit
        import tempfile
        fd, _AUTH_FILE = tempfile.mkstemp(prefix="hapi_", text=True)
        os.chmod(_AUTH_FILE, 0o600)
        with os.fdopen(fd, "w") as f:
            f.write("Authorization: Bearer " + tok + "\n")
        atexit.register(lambda: os.path.exists(_AUTH_FILE) and os.unlink(_AUTH_FILE))
    return ["-H", "@" + _AUTH_FILE]


def curl(args, data=None):
    auth = _auth_args() if any(str(a).startswith(API) for a in args) else []
    cmd = ["curl", "-sS", "--max-time", "120", "-w", "\n%{http_code}"] + auth + args
    p = subprocess.run(cmd, input=data, capture_output=True)
    out = p.stdout.decode("utf-8", "replace")
    body, _, code = out.rpartition("\n")
    return int(code or 0), body, p.stderr.decode()


def upload_keys(username, domain):
    code, body, err = curl(["-X", "POST", "-H", "Content-Type: application/json", "-d", json.dumps({"username": username, "domain": domain}), f"{API}/files/upload-urls"])
    if code != 200:
        raise SystemExit(f"upload-urls failed: HTTP {code} {body[:200]} {err[:200]}")
    d = json.loads(body)
    d = d.get("data", d)
    return d["url"], d["auth_key"], d["rest_auth_key"]


def upload(url, ak, rak, local, remote):
    size = os.path.getsize(local)
    target = f"{url}/{quote(remote)}?override=true"
    hdr = ["-H", f"X-Auth: {ak}", "-H", f"X-Auth-Rest: {rak}", "-H", "Tus-Resumable: 1.0.0"]
    code, body, err = curl(["-X", "POST"] + hdr + ["-H", f"Upload-Length: {size}", "-H", "Upload-Offset: 0", "-o", "/dev/null", target])
    if code not in (200, 201, 204):
        return f"create HTTP {code} {err[:120]}"
    if size == 0:
        return None
    with open(local, "rb") as f:
        data = f.read()
    code, body, err = curl(["-X", "PATCH"] + hdr + ["-H", "Content-Type: application/offset+octet-stream", "-H", "Upload-Offset: 0", "--data-binary", "@-", "-o", "/dev/null", target], data=data)
    if code not in (200, 204):
        return f"patch HTTP {code} {err[:120]}"
    return None


def remote_listing(username, domain, prefix):
    items, offset = {}, 0
    while True:
        q = f"directory={quote(prefix)}&max_depth=10&max_items=500&offset={offset}" if prefix else f"max_depth=10&max_items=500&offset={offset}"
        code, body, err = curl([f"{API}/accounts/{username}/domains/{domain}/files?{q}"])
        if code != 200:
            raise SystemExit(f"listing failed: HTTP {code} {body[:200]}")
        d = json.loads(body)
        for it in d.get("items", []):
            if it.get("type") == "file":
                items[it["path"]] = it.get("size_bytes")
        offset += d.get("total_items_current_page", 0)
        if offset >= d.get("total_items", 0) or not d.get("total_items_current_page"):
            break
    return items


def main():
    if len(sys.argv) < 5:
        raise SystemExit(__doc__)
    local, username, domain, prefix = sys.argv[1:5]
    dry = "--dry-run" in sys.argv
    prefix = prefix.strip("/")
    files = []
    for root, _, names in os.walk(local):
        for n in names:
            p = os.path.join(root, n)
            if os.path.islink(p):
                raise SystemExit(f"refusing symlink {p}")
            files.append(os.path.relpath(p, local))
    files.sort()
    print(f"{len(files)} files -> {domain}:public_html/{prefix or ''}  (dry-run={dry})")
    if not dry:
        url, ak, rak = upload_keys(username, domain)
        fails = []
        for i, rel in enumerate(files, 1):
            remote = f"{prefix}/{rel}" if prefix else rel
            err = upload(url, ak, rak, os.path.join(local, rel), remote)
            if err:
                time.sleep(2)
                err = upload(url, ak, rak, os.path.join(local, rel), remote)
            if err:
                fails.append((rel, err))
            if i % 20 == 0:
                print(f"  {i}/{len(files)}")
        if fails:
            print("FAILED:", fails)
            sys.exit(1)
    remote = remote_listing(username, domain, prefix)
    strip = len(prefix) + 1 if prefix else 0
    rel_remote = {k[strip:] if prefix and k.startswith(prefix + "/") else k: v for k, v in remote.items()}
    mism = [(f, os.path.getsize(os.path.join(local, f)), rel_remote.get(f)) for f in files if rel_remote.get(f) != os.path.getsize(os.path.join(local, f))]
    extra = sorted(set(rel_remote) - set(files))
    print(f"verify: {len(files) - len(mism)}/{len(files)} paths+sizes match; mismatches={mism[:10]}; remote-only files={extra[:20]}")
    sys.exit(1 if mism else 0)


if __name__ == "__main__":
    main()
