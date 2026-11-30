"""A stand-in for Google's sign-in, so the Sign in with Google checks can run without Google. POST /control sets who "signs in" next
(sub, email, email_verified, name) and a mode: approve (default), deny (the person cancels), or a fault in the ID token: wrongaud,
wrongnonce, expired, noemail, badsecret. /auth approves at once and sends the browser back with a code; /token checks the client secret, the
redirect address and the PKCE verifier like Google does, and answers with an ID token. GET /log shows what each request carried."""
import base64, hashlib, json, os, re, time, urllib.parse, http.server, secrets
PORT = int(os.environ.get('FAKEGOOGLE_PORT', '8098'))
CLIENT_ID, CLIENT_SECRET = 'test-client.apps.googleusercontent.com', 'test-secret'
state = {'files': {}, 'sheets_fail': False, 'drive_scope': True, 'no_refresh': False, 'drive_fail': False, 'refresh': {}, 'folders': {}, 'n': 0, 'revoked': [], 'redirect_ok': True, 'identity': {'sub': 'g-1', 'email': 'someone@example.com', 'email_verified': True, 'name': 'Some One'}, 'mode': 'approve', 'codes': {}, 'log': []}
b64 = lambda b: base64.urlsafe_b64encode(b).rstrip(b'=').decode()
class H(http.server.BaseHTTPRequestHandler):
    def _send(self, code, obj, headers=None):
        b = json.dumps(obj).encode(); self.send_response(code); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b)))
        for k, v in (headers or {}).items(): self.send_header(k, v)
        self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        u = urllib.parse.urlparse(self.path); q = {k: v[0] for k, v in urllib.parse.parse_qs(u.query).items()}
        if u.path == '/log': return self._send(200, state['log'])
        if u.path.startswith('/drive/v3/files') or u.path.startswith('/v4/spreadsheets'): return self._drive('GET', u, q, b'')
        if u.path != '/auth': return self._send(404, {})
        state['log'].append({'auth': q})
        if q.get('client_id') != CLIENT_ID or q.get('response_type') != 'code' or q.get('code_challenge_method') != 'S256': return self._send(400, {'error': 'invalid_request'})
        if state['mode'] == 'deny': dest = q['redirect_uri'] + '?' + urllib.parse.urlencode({'error': 'access_denied', 'state': q.get('state', '')})
        else:
            code = secrets.token_urlsafe(16)
            state['codes'][code] = {'scope': q.get('scope', ''), 'offline': q.get('access_type') == 'offline', 'challenge': q['code_challenge'], 'nonce': q.get('nonce', ''), 'redirect_uri': q['redirect_uri'], 'identity': dict(state['identity']), 'mode': state['mode']}
            dest = q['redirect_uri'] + '?' + urllib.parse.urlencode({'code': code, 'state': q.get('state', '')})
        self.send_response(302); self.send_header('Location', dest); self.send_header('Content-Length', '0'); self.end_headers()
    def do_POST(self):
        n = int(self.headers.get('Content-Length', 0)); raw = self.rfile.read(n); body = raw.decode('utf-8', 'replace')
        if self.path == '/control':
            j = json.loads(body or '{}'); state['identity'] = j.get('identity', state['identity']); state['mode'] = j.get('mode', 'approve'); state['redirect_ok'] = j.get('redirect_ok', True); state['drive_scope'] = j.get('drive_scope', True); state['no_refresh'] = j.get('no_refresh', False); state['drive_fail'] = j.get('drive_fail', False); state['sheets_fail'] = j.get('sheets_fail', False); state['log'] = [] if j.get('reset') else state['log']; state['folders'] = {} if j.get('reset') else state['folders']; state['files'] = {} if j.get('reset') else state['files']; state['refresh'] = {} if j.get('reset') else state['refresh']
            return self._send(200, {'ok': True})
        if self.path.startswith('/drive/v3/files') or self.path.startswith('/upload/drive/v3/files') or self.path.startswith('/v4/spreadsheets'): return self._drive('POST', urllib.parse.urlparse(self.path), {}, raw)
        if self.path == '/revoke':
            tok = urllib.parse.parse_qs(body).get('token', [''])[0]; state['log'].append({'revoke': tok[:12]}); state['revoked'].append(tok); state['refresh'].pop(tok, None); return self._send(200, {})
        if self.path != '/token': return self._send(404, {})
        f = {k: v[0] for k, v in urllib.parse.parse_qs(body).items()}
        state['log'].append({'token': {k: (v if k not in ('client_secret', 'code') else '***') for k, v in f.items()}, 'secret_ok': f.get('client_secret') == CLIENT_SECRET})
        if f.get('client_id') != CLIENT_ID or f.get('client_secret') != CLIENT_SECRET: return self._send(401, {'error': 'invalid_client', 'error_description': 'Unauthorized'})
        if f.get('grant_type') != 'refresh_token' and (not state['redirect_ok'] or not f.get('redirect_uri', '').endswith('/google/callback/')): return self._send(400, {'error': 'redirect_uri_mismatch'})
        if f.get('grant_type') == 'refresh_token':
            rt = f.get('refresh_token', '')
            if rt not in state['refresh']: return self._send(400, {'error': 'invalid_grant'})
            state['n'] += 1; return self._send(200, {'access_token': 'ya29.drive-%d' % state['n'], 'expires_in': 3599, 'token_type': 'Bearer', 'scope': state['refresh'][rt]})
        c = state['codes'].pop(f.get('code', ''), None)
        ok = c and f.get('client_id') == CLIENT_ID and f.get('client_secret') == CLIENT_SECRET and f.get('grant_type') == 'authorization_code' and f.get('redirect_uri') == c['redirect_uri'] and b64(hashlib.sha256(f.get('code_verifier', '').encode()).digest()) == c['challenge']
        if not ok or c['mode'] == 'badsecret': return self._send(400, {'error': 'invalid_grant'})
        i, now = c['identity'], int(time.time())
        claims = {'iss': 'https://accounts.google.com', 'aud': CLIENT_ID, 'azp': CLIENT_ID, 'sub': i['sub'], 'email': i.get('email'), 'email_verified': i.get('email_verified', True), 'name': i.get('name', ''),
                  'nonce': c['nonce'], 'iat': now, 'exp': now + 3600}
        if c['mode'] == 'wrongaud': claims['aud'] = 'someone-elses-client'
        if c['mode'] == 'wrongnonce': claims['nonce'] = 'not-the-nonce'
        if c['mode'] == 'expired': claims['exp'] = now - 7200
        if c['mode'] == 'noemail': claims.pop('email')
        if c['mode'] == 'wrongiss': claims['iss'] = 'https://evil.example.com'
        tok = b64(json.dumps({'alg': 'none', 'typ': 'JWT'}).encode()) + '.' + b64(json.dumps(claims).encode()) + '.sig'
        out = {'access_token': 'ya29.fake', 'expires_in': 3599, 'token_type': 'Bearer', 'scope': c['scope'] or 'openid email profile', 'id_token': tok}
        if 'drive.file' in c['scope']:
            if not state['drive_scope']: out['scope'] = 'openid email'
            if c['offline'] and not state['no_refresh']:
                state['n'] += 1; rt = '1//refresh-%d-%s' % (state['n'], secrets.token_urlsafe(24)); state['refresh'][rt] = out['scope']; out['refresh_token'] = rt
        self._send(200, out)
    def _drive(self, method, u, q, body):
        auth = self.headers.get('Authorization', '')
        if not auth.startswith('Bearer ya29.drive-'): return self._send(401, {'error': {'code': 401, 'message': 'Invalid Credentials'}})
        path = u.path; query = urllib.parse.parse_qs(u.query)
        sheets = path.startswith('/v4/spreadsheets')
        if state['drive_fail'] and not sheets: return self._send(403, {'error': {'code': 403, 'message': 'Google Drive API has not been used in project before or it is disabled.', 'errors': [{'reason': 'accessNotConfigured'}]}})
        if state['sheets_fail'] and sheets: return self._send(403, {'error': {'code': 403, 'message': 'Sheets API disabled', 'errors': [{'reason': 'SERVICE_DISABLED'}]}})
        state['log'].append({'drive': method + ' ' + path})
        F = state['files']; now = time.strftime('%Y-%m-%dT%H:%M:%S.000Z', time.gmtime())
        def meta(fid, f):
            return {'id': fid, 'name': f['name'], 'mimeType': f['mime'], 'size': str(len(f['content'])) if f['mime'] != 'application/vnd.google-apps.folder' else None, 'sha256Checksum': hashlib.sha256(f['content']).hexdigest() if f['mime'] != 'application/vnd.google-apps.folder' else None, 'md5Checksum': hashlib.md5(f['content']).hexdigest() if f['mime'] != 'application/vnd.google-apps.folder' else None, 'modifiedTime': now, 'webViewLink': 'https://drive.google.com/file/d/%s/view' % fid, 'parents': f['parents'], 'trashed': f['trashed']}
        def new_id(): state['n'] += 1; return 'file-%d' % state['n']
        if sheets:
            m = re.match(r'^/v4/spreadsheets/([^/]+)/values/(.+)$', path)
            if not m or m.group(1) not in F: return self._send(404, {'error': {'code': 404, 'message': 'not found'}})
            f = F[m.group(1)]; rest = urllib.parse.unquote(m.group(2)); rows = f.setdefault('rows', [])
            if rest.endswith(':clear'): f['rows'] = []; return self._send(200, {'clearedRange': rest})
            j = json.loads(body or b'{}')
            if rest.endswith(':append'): rows.extend(j.get('values', [])); return self._send(200, {'updates': {'updatedRows': len(j.get('values', []))}})
            if method == 'PUT': f['rows'] = list(j.get('values', [])); return self._send(200, {'updatedRows': len(f['rows'])})
            return self._send(404, {})
        if path.startswith('/upload/drive/v3/files'):
            rest = path[len('/upload/drive/v3/files'):].strip('/')
            if method == 'PATCH' and rest in F:
                F[rest]['content'] = body; F[rest]['mime'] = self.headers.get('Content-Type', F[rest]['mime']); return self._send(200, meta(rest, F[rest]))
            if method == 'POST' and not rest:
                ct = self.headers.get('Content-Type', ''); b = re.search(r'boundary=(.+)$', ct).group(1).encode()
                parts = [x for x in body.split(b'--' + b) if x.strip() and x.strip() != b'--']
                head, _, c1 = parts[0].partition(b'\r\n\r\n'); jm = json.loads(c1.strip().decode())
                h2, _, c2 = parts[1].partition(b'\r\n\r\n'); mime = re.search(rb'Content-Type: ([^\r\n]+)', h2).group(1).decode(); content = c2[:-2] if c2.endswith(b'\r\n') else c2
                fid = new_id(); F[fid] = {'name': jm['name'], 'mime': mime, 'parents': jm.get('parents', []), 'content': content, 'trashed': False}; return self._send(200, meta(fid, F[fid]))
            return self._send(404, {})
        rest = path[len('/drive/v3/files'):].strip('/')
        if method == 'GET' and not rest:
            want = query.get('q', [''])[0]; hits = []
            nm = re.search(r"name = '((?:[^'\\]|\\.)*)'", want); par = re.search(r"'([^']+)' in parents", want); mt = re.search(r"mimeType = '([^']+)'", want)
            for fid, f in F.items():
                if f['trashed']: continue
                if nm and f['name'] != nm.group(1).replace("\\'", "'").replace('\\\\', '\\'): continue
                if par and par.group(1) not in f['parents']: continue
                if mt and f['mime'] != mt.group(1): continue
                hits.append(meta(fid, f))
            return self._send(200, {'files': hits[:int(query.get('pageSize', ['100'])[0])]})
        if method == 'POST' and not rest:
            j = json.loads(body or b'{}'); fid = new_id(); F[fid] = {'name': j.get('name'), 'mime': j.get('mimeType', 'application/octet-stream'), 'parents': j.get('parents', []), 'content': b'', 'trashed': False}
            state['folders'][fid] = {'name': j.get('name'), 'trashed': False} if F[fid]['mime'] == 'application/vnd.google-apps.folder' else state['folders'].get(fid)
            return self._send(200, meta(fid, F[fid]))
        m = re.match(r'^([^/]+)(/export)?$', rest)
        if method == 'GET' and m and m.group(1) in F:
            f = F[m.group(1)]
            if f['trashed']: return self._send(404, {'error': {'code': 404, 'message': 'File not found'}})
            if m.group(2):
                if f['mime'].endswith('spreadsheet'): out = '\n'.join(','.join(str(c) for c in r) for r in f.get('rows', [])).encode()
                else: out = f['content']
                self.send_response(200); self.send_header('Content-Type', 'text/plain'); self.send_header('Content-Length', str(len(out))); self.end_headers(); self.wfile.write(out); return
            if query.get('alt', [''])[0] == 'media':
                data = f['content']; code = 200; rng = re.match(r'^bytes=(\d+)-(\d+)$', self.headers.get('Range', ''))
                if rng: data = data[int(rng.group(1)):int(rng.group(2)) + 1]; code = 206
                self.send_response(code); self.send_header('Content-Type', f['mime']); self.send_header('Content-Length', str(len(data))); self.end_headers(); self.wfile.write(data); return
            d = meta(m.group(1), f); return self._send(200, {k: v for k, v in d.items() if v is not None})
        return self._send(404, {'error': {'code': 404, 'message': 'File not found'}})
    def _other(self, method):
        n = int(self.headers.get('Content-Length', 0)); raw = self.rfile.read(n); u = urllib.parse.urlparse(self.path)
        if u.path.startswith('/upload/drive/v3/files') or u.path.startswith('/drive/v3/files') or u.path.startswith('/v4/spreadsheets'): return self._drive(method, u, {}, raw)
        return self._send(404, {})
    def do_PATCH(self): return self._other('PATCH')
    def do_PUT(self): return self._other('PUT')
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', PORT), H).serve_forever()
