const http = require('http');
const https = require('https');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const mysql = require('mysql2/promise');

const PORT = parseInt(process.env.GW_PORT || '8790', 10);
const PORT_BASE = parseInt(process.env.DEPLOY_PORT_BASE || '21000', 10);
const APPS_DOMAIN = process.env.APPS_DOMAIN || 'apps.fringelo.com';
const SECRETS_DIR = process.env.GW_SECRETS_DIR || '/app/secrets';

const pool = mysql.createPool({
  host: process.env.DB_HOST || '127.0.0.1',
  user: process.env.DB_USER,
  password: process.env.DB_PASS,
  database: process.env.DB_NAME,
  connectionLimit: 10,
  waitForConnections: true,
});

// Provider auth (which header/query param carries the central key, plus any fixed extra
// headers) lives in cms_apis per row, not here — registering a new external provider is a
// DB write (via the gateway-providers API/MCP tool), never a change to this file.
const CLIENT_KEY_PARAMS = ['key', 'apiKey', 'appid', 'access_token'];

const rate = new Map();

function sha256(s) {
  return crypto.createHash('sha256').update(s).digest('hex');
}

// The one secret that can't live in the DB, since it's the DB-encryption key itself.
let _encKey = null;
function encKey() {
  if (_encKey) return _encKey;
  const hex = fs.readFileSync(path.join(SECRETS_DIR, 'GW_ENC_KEY'), 'utf8').trim();
  _encKey = Buffer.from(hex, 'hex');
  return _encKey;
}

// Mirrors PHP's deploy_decrypt() (helpers/deploy.php): aes-256-gcm, base64(iv[12] + tag[16] + cipher).
function gwDecrypt(stored) {
  try {
    const raw = Buffer.from(stored, 'base64');
    if (raw.length < 28) return '';
    const iv = raw.subarray(0, 12);
    const tag = raw.subarray(12, 28);
    const cipher = raw.subarray(28);
    const decipher = crypto.createDecipheriv('aes-256-gcm', encKey(), iv);
    decipher.setAuthTag(tag);
    return Buffer.concat([decipher.update(cipher), decipher.final()]).toString('utf8');
  } catch (e) {
    return '';
  }
}

function extractKey(req, url) {
  const authHeader = req.headers['authorization'] || '';
  const m = authHeader.match(/^\s*(?:Bearer|token|Bot)\s+(.+)$/i);
  if (m) return m[1].trim();
  if (req.headers['x-api-key']) return String(req.headers['x-api-key']).trim();
  for (const p of CLIENT_KEY_PARAMS) {
    const v = url.searchParams.get(p);
    if (v) return v.trim();
  }
  return '';
}

async function authenticate(key) {
  const prefix = key.slice(0, 16);
  const [rows] = await pool.query(
    `SELECT pas.id, pas.projectID, pas.rate_limit, pas.key_hash,
            ca.slug, ca.source_type, ca.endpoint_base, ca.upstream, ca.codespace_id,
            ca.auth_type, ca.auth_header_name, ca.auth_scheme, ca.extra_headers, ca.central_key_enc
     FROM project_api_subscriptions pas
     JOIN cms_apis ca ON pas.api_id = ca.id
     WHERE pas.key_prefix = ? AND pas.is_enabled = 1`,
    [prefix]
  );
  const h = sha256(key);
  for (const r of rows) {
    if (r.key_hash && r.key_hash.length === h.length &&
        crypto.timingSafeEqual(Buffer.from(r.key_hash), Buffer.from(h))) {
      return r;
    }
  }
  return null;
}

function checkRate(sub) {
  const now = Date.now();
  const limit = parseInt(sub.rate_limit, 10) || 60;
  let e = rate.get(sub.id);
  if (!e || now - e.ts >= 60000) {
    e = { ts: now, count: 0 };
    rate.set(sub.id, e);
  }
  e.count++;
  return e.count <= limit;
}

async function logCall(sub, method, path, status, ms, ip) {
  try {
    await pool.query(
      `INSERT INTO cms_api_usage_logs (subscription_id, activation_id, method, path, status_code, response_time, ip_address, timestamp)
       VALUES (?, NULL, ?, ?, ?, ?, ?, NOW())`,
      [sub.id, method, path.slice(0, 500), status, ms, ip]
    );
    await pool.query(
      `UPDATE project_api_subscriptions SET usage_count = usage_count + 1, last_used = NOW() WHERE id = ?`,
      [sub.id]
    );
  } catch (e) {
    console.error('log error', e.message);
  }
}

function upstreamFor(sub) {
  if (sub.source_type === 'codespace' && sub.codespace_id) {
    return { host: '127.0.0.1', port: PORT_BASE + sub.codespace_id, hostHeader: `cs-${sub.codespace_id}.${APPS_DOMAIN}`, basePath: '', tls: false };
  }
  if (sub.source_type === 'internal') {
    return { host: '127.0.0.1', port: 8088, hostHeader: 'internal', basePath: sub.upstream || sub.endpoint_base || '', tls: false };
  }
  if (sub.source_type === 'external' && sub.upstream) {
    const u = new URL(sub.upstream);
    return {
      external: true,
      host: u.hostname,
      port: u.port ? parseInt(u.port, 10) : (u.protocol === 'https:' ? 443 : 80),
      hostHeader: u.host,
      basePath: u.pathname.replace(/\/$/, ''),
      tls: u.protocol === 'https:',
    };
  }
  return null;
}

function end(res, code, obj) {
  res.writeHead(code, { 'content-type': 'application/json' });
  res.end(JSON.stringify(obj));
}

const server = http.createServer(async (req, res) => {
  const start = Date.now();
  const ip = (req.headers['x-forwarded-for'] || '').split(',')[0].trim() || req.socket.remoteAddress || '';
  const url = new URL(req.url, 'http://x');
  const parts = url.pathname.replace(/^\/+/, '').split('/');
  const slug = parts.shift() || '';
  const rest = parts.join('/');

  if (slug === 'health') {
    return end(res, 200, { ok: true });
  }

  const key = extractKey(req, url);
  if (!key) {
    return end(res, 401, { error: 'missing api key' });
  }

  let sub;
  try {
    sub = await authenticate(key);
  } catch (e) {
    return end(res, 500, { error: 'auth error' });
  }
  if (!sub) {
    return end(res, 401, { error: 'invalid api key' });
  }
  if (sub.slug !== slug) {
    return end(res, 403, { error: 'key not valid for this api' });
  }

  if (!checkRate(sub)) {
    logCall(sub, req.method, url.pathname, 429, Date.now() - start, ip);
    return end(res, 429, { error: 'rate limit exceeded' });
  }

  const up = upstreamFor(sub);
  if (!up) {
    return end(res, 400, { error: 'this api has no upstream configured' });
  }

  const query = new URLSearchParams(url.search);
  const headers = { ...req.headers, host: up.hostHeader, 'x-fringelo-project': String(sub.projectID), 'x-forwarded-for': ip };
  delete headers['content-length'];

  if (up.external) {
    for (const p of CLIENT_KEY_PARAMS) query.delete(p);
    delete headers['authorization'];
    delete headers['x-api-key'];

    const centralKey = sub.central_key_enc ? gwDecrypt(sub.central_key_enc) : '';
    if (!centralKey) {
      logCall(sub, req.method, url.pathname, 503, Date.now() - start, ip);
      return end(res, 503, { error: `central key not configured for ${sub.slug}` });
    }

    if (sub.auth_type === 'header' && sub.auth_header_name) {
      headers[sub.auth_header_name] = sub.auth_scheme ? `${sub.auth_scheme} ${centralKey}` : centralKey;
    } else if (sub.auth_type === 'query' && sub.auth_header_name) {
      query.set(sub.auth_header_name, centralKey);
    }
    if (sub.extra_headers) {
      try {
        for (const [k, v] of Object.entries(JSON.parse(sub.extra_headers))) headers[k] = v;
      } catch (e) { /* malformed extra_headers for this provider: skip, don't fail the request */ }
    }
  }

  const qs = query.toString();
  const targetPath = (up.basePath || '') + (rest ? '/' + rest : '') + (qs ? '?' + qs : '') || '/';

  // Buffered, not piped: Node's http client silently drops a piped/chunked
  // body on outgoing DELETE requests (verified — PUT/POST are unaffected),
  // so the body is collected here and sent with an explicit Content-Length.
  const client = up.tls ? https : http;
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    const body = Buffer.concat(chunks);
    if (body.length) headers['content-length'] = String(body.length);
    else delete headers['content-length'];

    const preq = client.request({ host: up.host, port: up.port, method: req.method, path: targetPath, headers }, (pres) => {
      res.writeHead(pres.statusCode, pres.headers);
      pres.pipe(res);
      pres.on('end', () => logCall(sub, req.method, url.pathname, pres.statusCode, Date.now() - start, ip));
    });
    preq.setTimeout(30000, () => { preq.destroy(); });
    preq.on('error', () => {
      logCall(sub, req.method, url.pathname, 502, Date.now() - start, ip);
      if (!res.headersSent) end(res, 502, { error: 'upstream unavailable' });
    });
    preq.end(body);
  });
});

server.listen(PORT, '127.0.0.1', () => console.log('fringelo gateway listening on 127.0.0.1:' + PORT));
