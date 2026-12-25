import http from 'node:http';
import { createHash } from 'node:crypto';

const MODERN_VERSION = '2026-07-28';
const LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const SUPPORTED_VERSIONS = [MODERN_VERSION, ...LEGACY_VERSIONS];
const META = 'io.modelcontextprotocol/';
const MAX_BODY_BYTES = 4 * 1024 * 1024;
const TOKEN_CACHE_MS = 30 * 1000;
const TYPES = ['string', 'number', 'integer', 'boolean', 'array', 'object'];

const API_URL = (process.env.FRINGELO_API_URL || 'https://gw.fringelo.com') + '/mcp';
const API_KEY = process.env['[{[apiKey]}]'] || '';
const AUTHORIZE_URL = process.env.FRINGELO_MCP_AUTHORIZE_URL || 'https://api.fringelo.com/v2/mcp-oauth/authorize';

const CORS = {
  'Access-Control-Allow-Origin': '*',
  'Access-Control-Allow-Methods': 'GET, POST, OPTIONS',
  'Access-Control-Allow-Headers': 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Mcp-Session-Id',
  'Access-Control-Expose-Headers': 'WWW-Authenticate',
};

class RpcError extends Error {
  constructor(code, message, status = 200, data) {
    super(message);
    this.code = code;
    this.status = status;
    this.data = data;
  }
}

class HttpError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);

function send(res, status, body, headers = {}) {
  const payload = body === undefined ? '' : JSON.stringify(body);
  res.writeHead(status, {
    ...CORS,
    'Cache-Control': 'no-store',
    ...(payload ? { 'Content-Type': 'application/json; charset=utf-8' } : {}),
    'Content-Length': Buffer.byteLength(payload),
    ...headers,
  });
  res.end(payload);
}

async function readBody(req) {
  const chunks = [];
  let size = 0;
  for await (const chunk of req) {
    size += chunk.length;
    if (size > MAX_BODY_BYTES) throw new HttpError(413, 'Request body too large');
    chunks.push(chunk);
  }
  return Buffer.concat(chunks).toString('utf8');
}

function parseJson(text) {
  try {
    return JSON.parse(text);
  } catch {
    throw new RpcError(-32700, 'Parse error', 400);
  }
}

function buildSchema(input = {}) {
  if (input.type === 'object' && isObject(input.properties)) return input;
  const properties = {};
  const required = [];
  for (const [name, definition] of Object.entries(input)) {
    const spec = typeof definition === 'string' ? { type: definition } : { ...definition };
    let optional = spec.optional === true || spec.default !== undefined;
    delete spec.optional;
    if (typeof spec.type === 'string' && spec.type.endsWith('?')) {
      spec.type = spec.type.slice(0, -1);
      optional = true;
    }
    if (spec.type !== undefined && !TYPES.includes(spec.type)) {
      throw new Error(`MCP SDK: input "${name}" has unknown type "${spec.type}"`);
    }
    properties[name] = spec;
    if (!optional) required.push(name);
  }
  return { type: 'object', properties, ...(required.length ? { required } : {}), additionalProperties: false };
}

function matchesType(value, type) {
  switch (type) {
    case 'array': return Array.isArray(value);
    case 'object': return isObject(value);
    case 'integer': return Number.isInteger(value);
    case 'number': return typeof value === 'number' && Number.isFinite(value);
    case 'null': return value === null;
    default: return typeof value === type;
  }
}

function validate(value, schema, path = '') {
  if (!isObject(schema)) return [];
  const label = path || 'arguments';
  const types = schema.type === undefined ? [] : [].concat(schema.type);
  if (types.length && !types.some((type) => matchesType(value, type))) return [`${label} must be ${types.join(' or ')}`];
  if (schema.enum && !schema.enum.includes(value)) return [`${label} must be one of: ${schema.enum.join(', ')}`];

  const errors = [];
  if (typeof value === 'string') {
    if (schema.minLength !== undefined && value.length < schema.minLength) errors.push(`${label} is too short`);
    if (schema.maxLength !== undefined && value.length > schema.maxLength) errors.push(`${label} is too long`);
    if (schema.pattern && !new RegExp(schema.pattern, 'u').test(value)) errors.push(`${label} must match ${schema.pattern}`);
  }
  if (typeof value === 'number') {
    if (schema.minimum !== undefined && value < schema.minimum) errors.push(`${label} must be at least ${schema.minimum}`);
    if (schema.maximum !== undefined && value > schema.maximum) errors.push(`${label} must be at most ${schema.maximum}`);
  }
  if (Array.isArray(value) && schema.items) {
    value.forEach((item, index) => errors.push(...validate(item, schema.items, `${label}[${index}]`)));
  }
  if (isObject(value)) {
    const properties = schema.properties || {};
    for (const name of schema.required || []) {
      if (!Object.hasOwn(value, name)) errors.push(`${path ? `${path}.` : ''}${name} is required`);
    }
    for (const [name, item] of Object.entries(value)) {
      const itemPath = `${path ? `${path}.` : ''}${name}`;
      if (Object.hasOwn(properties, name)) errors.push(...validate(item, properties[name], itemPath));
      else if (schema.additionalProperties === false) errors.push(`${itemPath} is not a known parameter`);
    }
  }
  return errors;
}

function withDefaults(args, schema) {
  const result = { ...args };
  for (const [name, spec] of Object.entries(schema.properties || {})) {
    if (result[name] === undefined && spec.default !== undefined) result[name] = structuredClone(spec.default);
  }
  return result;
}

function toToolResult(value) {
  if (isObject(value) && Array.isArray(value.content)) return value;
  const text = typeof value === 'string' ? value : JSON.stringify(value ?? null, null, 2);
  return { content: [{ type: 'text', text }], ...(isObject(value) ? { structuredContent: value } : {}) };
}

function decodeHeader(value) {
  const match = /^=\?base64\?(.*)\?=$/.exec(value || '');
  return match ? Buffer.from(match[1], 'base64').toString('utf8') : value;
}

async function platform(action, body) {
  const response = await fetch(`${API_URL}/${action}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${API_KEY}` },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(15000),
  });
  const data = await response.json().catch(() => null);
  if (!data) throw new Error(`invalid response (HTTP ${response.status})`);
  return { status: response.status, data };
}

class McpServer {
  constructor(options = {}) {
    if (!options.name) throw new Error('MCP SDK: createServer needs a name');
    if (options.auth !== undefined && !['members', 'none'].includes(options.auth)) {
      throw new Error('MCP SDK: auth must be "members" or "none"');
    }
    this.name = options.name;
    this.version = options.version || '1.0.0';
    this.instructions = options.instructions;
    this.auth = options.auth || 'members';
    this.path = options.path || '/mcp';
    this.publicUrl = options.publicUrl ? new URL(options.publicUrl).origin : null;
    this.tools = new Map();
    this.tokens = new Map();
    if (!/^\/[^?#]*[^/?#]$/.test(this.path)) throw new Error('MCP SDK: path must look like "/mcp"');
    if (this.auth === 'members' && !API_KEY) {
      console.error('MCP SDK: MCP_API_KEY is missing. Activate the MCP API for this codespace and redeploy.');
    }
  }

  tool(name, options) {
    if (!/^[A-Za-z0-9_.-]{1,64}$/.test(name)) throw new Error(`MCP SDK: invalid tool name "${name}"`);
    if (this.tools.has(name)) throw new Error(`MCP SDK: tool "${name}" is already defined`);
    if (typeof options?.handler !== 'function') throw new Error(`MCP SDK: tool "${name}" needs a handler`);
    const readOnly = options.readOnly === true;
    this.tools.set(name, {
      handler: options.handler,
      definition: {
        name,
        ...(options.title ? { title: options.title } : {}),
        description: options.description || name,
        inputSchema: buildSchema(options.input),
        annotations: {
          readOnlyHint: readOnly,
          ...(readOnly ? {} : { destructiveHint: options.destructive !== false }),
        },
      },
    });
    return this;
  }

  listen(port = process.env.PORT || 3000) {
    const server = http.createServer(async (req, res) => {
      if (await this.handle(req, res)) return;
      if (req.url === '/' || req.url === '/health') {
        send(res, 200, { status: 'ok', name: this.name, mcp: `${this._origin(req)}${this.path}` });
        return;
      }
      send(res, 404, { error: 'not_found' });
    });
    server.listen(port, () => console.log(`[mcp] ${this.name} listening on ${port}${this.path}`));
    return server;
  }

  async handle(req, res) {
    const path = new URL(req.url, 'http://localhost').pathname.replace(/(.)\/$/, '$1');
    const route = this._route(path);
    if (!route) return false;
    try {
      if (req.method === 'OPTIONS') {
        res.writeHead(204, { ...CORS, 'Access-Control-Max-Age': '86400' });
        res.end();
        return true;
      }
      if (req.method !== route.method) {
        send(res, 405, { error: 'method_not_allowed' }, { Allow: route.method });
        return true;
      }
      await route.run(req, res);
    } catch (error) {
      if (!(error instanceof HttpError)) console.error(`[mcp] ${req.method} ${path}: ${error.message}`);
      if (res.headersSent) res.destroy();
      else if (error instanceof HttpError) send(res, error.status, { error: 'invalid_request', error_description: error.message });
      else send(res, 503, { error: 'temporarily_unavailable', error_description: 'Please try again later' });
    }
    return true;
  }

  _route(path) {
    if (path === this.path) return { method: 'POST', run: (req, res) => this._handleMcp(req, res) };
    if (this.auth === 'none') return null;
    switch (path) {
      case '/.well-known/oauth-protected-resource':
      case `/.well-known/oauth-protected-resource${this.path}`:
        return { method: 'GET', run: (req, res) => send(res, 200, this._resourceMetadata(req)) };
      case '/.well-known/oauth-authorization-server':
      case `/.well-known/oauth-authorization-server${this.path}`:
      case '/.well-known/openid-configuration':
        return { method: 'GET', run: (req, res) => send(res, 200, this._authorizationMetadata(req)) };
      case '/oauth/register':
        return { method: 'POST', run: (req, res) => this._register(req, res) };
      case '/oauth/token':
        return { method: 'POST', run: (req, res) => this._token(req, res) };
      case '/oauth/revoke':
        return { method: 'POST', run: (req, res) => this._revoke(req, res) };
      default:
        return null;
    }
  }

  _origin(req) {
    if (this.publicUrl) return this.publicUrl;
    const protocol = String(req.headers['x-forwarded-proto'] || 'http').split(',')[0].trim();
    return `${protocol}://${String(req.headers.host || 'localhost').toLowerCase()}`;
  }

  _resourceMetadata(req) {
    const origin = this._origin(req);
    return {
      resource: `${origin}${this.path}`,
      authorization_servers: [origin],
      bearer_methods_supported: ['header'],
      scopes_supported: ['mcp'],
      resource_name: this.name,
    };
  }

  _authorizationMetadata(req) {
    const origin = this._origin(req);
    return {
      issuer: origin,
      authorization_endpoint: AUTHORIZE_URL,
      token_endpoint: `${origin}/oauth/token`,
      registration_endpoint: `${origin}/oauth/register`,
      revocation_endpoint: `${origin}/oauth/revoke`,
      response_types_supported: ['code'],
      response_modes_supported: ['query'],
      grant_types_supported: ['authorization_code', 'refresh_token'],
      code_challenge_methods_supported: ['S256'],
      token_endpoint_auth_methods_supported: ['none'],
      revocation_endpoint_auth_methods_supported: ['none'],
      authorization_response_iss_parameter_supported: true,
      scopes_supported: ['mcp'],
    };
  }

  async _register(req, res) {
    let client;
    try {
      client = JSON.parse(await readBody(req));
    } catch (error) {
      if (error instanceof HttpError) throw error;
      throw new HttpError(400, 'Body must be JSON');
    }
    const result = await platform('register', { origin: this._origin(req), server_name: this.name, client });
    this._relay(res, result);
  }

  async _token(req, res) {
    const form = Object.fromEntries(new URLSearchParams(await readBody(req)));
    this._relay(res, await platform('token', { ...form, origin: this._origin(req) }));
  }

  async _revoke(req, res) {
    const token = new URLSearchParams(await readBody(req)).get('token') || '';
    this.tokens.clear();
    const result = await platform('revoke', { origin: this._origin(req), token });
    if (result.status !== 200) return this._relay(res, result);
    send(res, 200, {});
  }

  _relay(res, { status, data }) {
    if (data.error === 'invalid_server' || (status >= 400 && !data.error_description)) {
      throw new Error(`Fringelo rejected this server: ${data.error_description || data.error || `HTTP ${status}`}`);
    }
    send(res, status, data);
  }

  async _authenticate(req) {
    const match = /^Bearer\s+(mcp_at_[0-9a-f]{64})$/i.exec(req.headers.authorization || '');
    if (!match) return null;
    const origin = this._origin(req);
    const key = createHash('sha256').update(`${origin} ${match[1]}`).digest('hex');
    const now = Date.now();
    const cached = this.tokens.get(key);
    if (cached && cached.until > now) return cached.user;

    const { status, data } = await platform('introspect', { origin, token: match[1] });
    if (status !== 200) throw new Error(`token check failed: ${data.error_description || data.error || `HTTP ${status}`}`);
    if (!data.active) {
      this.tokens.delete(key);
      return null;
    }
    if (this.tokens.size >= 1000) this.tokens.clear();
    this.tokens.set(key, { user: data.user, until: Math.min(now + TOKEN_CACHE_MS, data.exp * 1000) });
    return data.user;
  }

  async _handleMcp(req, res) {
    let user = null;
    if (this.auth === 'members') {
      user = await this._authenticate(req);
      if (!user) {
        const metadata = `${this._origin(req)}/.well-known/oauth-protected-resource${this.path}`;
        const invalid = req.headers.authorization ? 'error="invalid_token", ' : '';
        send(res, 401, { error: invalid ? 'invalid_token' : 'unauthorized' }, {
          'WWW-Authenticate': `Bearer ${invalid}resource_metadata="${metadata}", scope="mcp"`,
        });
        return;
      }
    }

    let message = null;
    try {
      message = parseJson(await readBody(req));
      if (Array.isArray(message)) {
        if (!message.length || message.length > 50) throw new RpcError(-32600, 'Invalid batch', 400);
        const replies = (await Promise.all(message.map((item) => this._reply(item, req, user)))).filter(Boolean);
        if (replies.length) send(res, 200, replies.map((reply) => reply.body));
        else send(res, 202);
        return;
      }
      const reply = await this._reply(message, req, user);
      if (reply) send(res, reply.status, reply.body);
      else send(res, 202);
    } catch (error) {
      if (!(error instanceof RpcError)) throw error;
      send(res, error.status, { jsonrpc: '2.0', id: null, error: { code: error.code, message: error.message } });
    }
  }

  async _reply(message, req, user) {
    const id = isObject(message) && ['string', 'number'].includes(typeof message.id) ? message.id : null;
    try {
      if (!isObject(message) || message.jsonrpc !== '2.0') throw new RpcError(-32600, 'Invalid request', 400);
      if (typeof message.method !== 'string') {
        if ('result' in message || 'error' in message) return null;
        throw new RpcError(-32600, 'Invalid request', 400);
      }
      if (message.id === undefined) return null;
      if (id === null) throw new RpcError(-32600, 'Invalid request id', 400);
      const modern = this._checkVersion(message, req);
      const result = await this._dispatch(message, modern, user);
      return { status: 200, body: { jsonrpc: '2.0', id, result } };
    } catch (error) {
      if (!(error instanceof RpcError)) console.error(`[mcp] ${error.stack || error.message}`);
      const rpc = error instanceof RpcError ? error : new RpcError(-32603, 'Internal error');
      const { code, message: text, data } = rpc;
      return { status: rpc.status, body: { jsonrpc: '2.0', id, error: { code, message: text, ...(data ? { data } : {}) } } };
    }
  }

  _checkVersion(message, req) {
    const header = req.headers['mcp-protocol-version'];
    const meta = message.params?._meta?.[`${META}protocolVersion`];
    const requested = meta || header;
    if (message.method !== 'initialize' && requested && !SUPPORTED_VERSIONS.includes(requested)) {
      throw new RpcError(-32022, 'Unsupported protocol version', 400, { supported: SUPPORTED_VERSIONS, requested });
    }
    if (meta === undefined && header !== MODERN_VERSION) return false;

    const name = message.params?.name ?? message.params?.uri;
    const needsName = message.method === 'tools/call';
    if (header !== meta || req.headers['mcp-method'] !== message.method || (needsName && decodeHeader(req.headers['mcp-name']) !== name)) {
      throw new RpcError(-32020, 'Header mismatch: MCP-Protocol-Version, Mcp-Method and Mcp-Name must match the body', 400);
    }
    if (!isObject(message.params._meta[`${META}clientCapabilities`])) {
      throw new RpcError(-32602, `Missing _meta ${META}clientCapabilities`, 400);
    }
    return meta === MODERN_VERSION;
  }

  async _dispatch({ method, params = {} }, modern, user) {
    const serverInfo = { name: this.name, version: this.version };
    const instructions = this.instructions ? { instructions: this.instructions } : {};
    const complete = (result, cacheable = false) => modern
      ? {
        ...result,
        resultType: 'complete',
        ...(cacheable ? { ttlMs: 60000, cacheScope: 'private' } : {}),
        _meta: { ...result._meta, [`${META}serverInfo`]: serverInfo },
      }
      : result;

    switch (method) {
      case 'initialize':
        if (modern) break;
        return {
          protocolVersion: LEGACY_VERSIONS.includes(params.protocolVersion) ? params.protocolVersion : LEGACY_VERSIONS[0],
          capabilities: { tools: {} },
          serverInfo,
          ...instructions,
        };
      case 'ping':
        if (modern) break;
        return {};
      case 'server/discover':
        if (!modern) break;
        return complete({ supportedVersions: SUPPORTED_VERSIONS, capabilities: { tools: {} }, ...instructions }, true);
      case 'tools/list':
        return complete({ tools: [...this.tools.values()].map((tool) => tool.definition) }, true);
      case 'tools/call':
        return complete(await this._callTool(params, user));
    }
    throw new RpcError(-32601, `Method not found: ${method}`, modern ? 404 : 200);
  }

  async _callTool(params, user) {
    const tool = this.tools.get(params.name);
    if (!tool) throw new RpcError(-32602, `Unknown tool: ${params.name}`);
    const failed = (text) => ({ content: [{ type: 'text', text }], isError: true });
    const schema = tool.definition.inputSchema;
    const args = params.arguments ?? {};
    const errors = validate(args, schema);
    if (errors.length) return failed(`Invalid arguments: ${errors.join('; ')}`);
    try {
      return toToolResult(await tool.handler(withDefaults(args, schema), { user }));
    } catch (error) {
      console.error(`[mcp] tool ${params.name} failed: ${error.stack || error.message}`);
      return failed(`Error: ${error.message}`);
    }
  }
}

export default {
  createServer: (options) => new McpServer(options),
};
