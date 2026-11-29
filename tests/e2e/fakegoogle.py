"""A stand-in for Google's sign-in, so the Sign in with Google checks can run without Google. POST /control sets who "signs in" next
(sub, email, email_verified, name) and a mode: approve (default), deny (the person cancels), or a fault in the ID token: wrongaud,
wrongnonce, expired, noemail, badsecret. /auth approves at once and sends the browser back with a code; /token checks the client secret, the
redirect address and the PKCE verifier like Google does, and answers with an ID token. GET /log shows what each request carried."""
import base64, hashlib, json, os, time, urllib.parse, http.server, secrets
PORT = int(os.environ.get('FAKEGOOGLE_PORT', '8098'))
CLIENT_ID, CLIENT_SECRET = 'test-client.apps.googleusercontent.com', 'test-secret'
state = {'drive_scope': True, 'no_refresh': False, 'drive_fail': False, 'refresh': {}, 'folders': {}, 'n': 0, 'revoked': [], 'redirect_ok': True, 'identity': {'sub': 'g-1', 'email': 'someone@example.com', 'email_verified': True, 'name': 'Some One'}, 'mode': 'approve', 'codes': {}, 'log': []}
b64 = lambda b: base64.urlsafe_b64encode(b).rstrip(b'=').decode()
class H(http.server.BaseHTTPRequestHandler):
    def _send(self, code, obj, headers=None):
        b = json.dumps(obj).encode(); self.send_response(code); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b)))
        for k, v in (headers or {}).items(): self.send_header(k, v)
        self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        u = urllib.parse.urlparse(self.path); q = {k: v[0] for k, v in urllib.parse.parse_qs(u.query).items()}
        if u.path == '/log': return self._send(200, state['log'])
        if u.path.startswith('/drive/v3/files'): return self._drive('GET', u, q, b'')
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
        n = int(self.headers.get('Content-Length', 0)); body = self.rfile.read(n).decode()
        if self.path == '/control':
            j = json.loads(body or '{}'); state['identity'] = j.get('identity', state['identity']); state['mode'] = j.get('mode', 'approve'); state['redirect_ok'] = j.get('redirect_ok', True); state['drive_scope'] = j.get('drive_scope', True); state['no_refresh'] = j.get('no_refresh', False); state['drive_fail'] = j.get('drive_fail', False); state['log'] = [] if j.get('reset') else state['log']; state['folders'] = {} if j.get('reset') else state['folders']; state['refresh'] = {} if j.get('reset') else state['refresh']
            return self._send(200, {'ok': True})
        if self.path.startswith('/drive/v3/files'): return self._drive('POST', urllib.parse.urlparse(self.path), {}, body.encode())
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
        if state['drive_fail']: return self._send(403, {'error': {'code': 403, 'message': 'Google Drive API has not been used in project before or it is disabled.', 'errors': [{'reason': 'accessNotConfigured'}]}})
        state['log'].append({'drive': method + ' ' + u.path})
        rest = u.path[len('/drive/v3/files'):].strip('/')
        if method == 'GET' and not rest:
            want = urllib.parse.parse_qs(u.query).get('q', [''])[0]
            hits = [{'id': k, 'name': v['name']} for k, v in state['folders'].items() if ("name = '%s'" % v['name']) in want and not v['trashed']]
            return self._send(200, {'files': hits[:1]})
        if method == 'POST' and not rest:
            j = json.loads(body or b'{}'); state['n'] += 1; fid = 'folder-%d' % state['n']; state['folders'][fid] = {'name': j.get('name'), 'trashed': False}; return self._send(200, {'id': fid})
        if method == 'GET' and rest in state['folders']: return self._send(200, {'id': rest, 'name': state['folders'][rest]['name'], 'trashed': state['folders'][rest]['trashed']})
        return self._send(404, {'error': {'code': 404, 'message': 'File not found'}})
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', PORT), H).serve_forever()
