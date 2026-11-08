"""Local UI-only fixture. Synthetic records; rejects every write request.

Run from the repository root: python3 tests/http/usability_fixture.py
Open http://127.0.0.1:8765/ or /mobile.html. Never deploy this fixture.
"""
from http.server import ThreadingHTTPServer, SimpleHTTPRequestHandler
from pathlib import Path
import json

ROOT = Path(__file__).resolve().parents[2] / 'public_html'
STAFF = [
    dict(id='fixture-a', display_name='Demo Electrician', name_hi='Demo Electrician', code='DEMO-01', phone_type='SMARTPHONE', today='ON_DUTY', login=dict(role='LABOUR'), skills=['Wiring']),
    dict(id='fixture-b', display_name='Demo Helper', name_hi='Demo Helper', code='DEMO-02', phone_type='NONE', today='PRESENT', login=None, skills=[]),
    dict(id='fixture-c', display_name='Demo Manager', name_hi='Demo Manager', code='DEMO-03', phone_type='FEATURE', today='PENDING', login=dict(role='MANAGER'), skills=[]),
]

class Handler(SimpleHTTPRequestHandler):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=str(ROOT), **kwargs)

    def reply(self, body, content_type='application/json'):
        raw = body.encode() if isinstance(body, str) else json.dumps(body).encode()
        self.send_response(200)
        self.send_header('Content-Type', content_type)
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(raw)

    def do_POST(self):
        self.send_error(405, 'Read-only fixture: writes forbidden')

    do_PATCH = do_PUT = do_DELETE = do_POST

    def do_GET(self):
        path = self.path.split('?')[0]
        if path == '/mobile.html':
            return self.reply('<!doctype html><title>320px mobile QA</title><iframe title="320px phone" src="/" style="width:320px;height:900px;border:0"></iframe>', 'text/html')
        if path == '/fixture.js':
            return self.reply("sessionStorage.setItem('lh_token',location.search.includes('manager')?'fixture-manager':'fixture-admin');", 'text/javascript')
        if path == '/':
            html = (ROOT / 'index.html').read_text().replace('<script src="/app.js">', '<script src="/fixture.js"></script><script src="/app.js">')
            return self.reply(html, 'text/html')
        if path.startswith('/api/v1/'):
            role = 'MANAGER' if self.headers.get('Authorization') == 'Bearer fixture-manager' else 'ADMIN'
            endpoint = path[len('/api/v1'):]
            if endpoint == '/health': return self.reply(dict(ok=True))
            data = {}
            if endpoint == '/me': data = dict(user=dict(role=role, name='Synthetic QA account', capabilities=[], firm=dict(name_hi='डेमो फर्म', name_en='Demo firm')))
            elif endpoint == '/me/notifications': data = dict(notifications=[])
            elif endpoint == '/admin/overview': data = dict(date='2026-11-08', sites=[], on_duty=dict(workers=1, drivers=0), to_approve=dict(suggestion_groups=0, attendance=1, advance_requests=0, expenses=0, device_changes=0))
            elif endpoint == '/staff': data = dict(staff=STAFF, summary=dict(on_duty=1, present=1, pending=1, not_reported=0, no_phone=1, device_pending=0), logins_without_profile=[])
            elif endpoint in ('/sites', '/calendar'): data = dict(sites=[])
            return self.reply(dict(ok=True, data=data))
        super().do_GET()

if __name__ == '__main__':
    print('Synthetic UI fixture on http://127.0.0.1:8765', flush=True)
    ThreadingHTTPServer(('0.0.0.0', 8765), Handler).serve_forever()
