INSERT INTO `cms_apis` (`name`, `slug`, `description`, `icon`, `category`, `endpoint_base`, `documentation_url`, `source_type`, `rate_limit_default`)
SELECT 'MCP Server API', 'mcp', 'Host an MCP server from a codespace: define tools, Fringelo provides the endpoint, OAuth discovery and member login', 'git-network-outline', 'ai', '/v2/mcp-oauth/server', '/docs/apis/mcp', 'internal', 1000
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `cms_apis` WHERE `slug` = 'mcp');

DELETE e FROM `cms_api_endpoints` e JOIN `cms_apis` a ON a.id = e.api_id WHERE a.slug = 'mcp';

INSERT INTO `cms_api_endpoints` (`api_id`, `name`, `method`, `endpoint`, `description`, `parameters`, `response_schema`, `example_request`, `example_response`)
SELECT id, 'createServer', 'SDK', 'createServer(options)',
'Creates an MCP server. With auth "members" (default) only members of this project can connect: the OAuth discovery, registration, token and revocation routes are served automatically and users sign in on a Fringelo page. With auth "none" the server is public.',
JSON_OBJECT(
  'options', JSON_OBJECT('type', 'object', 'required', TRUE, 'description', '{ name, version?, instructions?, auth?: "members" | "none", path? = "/mcp", publicUrl? }')
), '{}',
JSON_OBJECT('code', 'import { McpAPI } from ''apis'';\n\nconst mcp = McpAPI.createServer({ name: ''My Notes'', instructions: ''Search and read notes.'' });\n\nmcp.tool(''add'', {\n  description: ''Add two numbers'',\n  readOnly: true,\n  input: { a: ''number'', b: ''number'' },\n  handler: ({ a, b }) => ({ sum: a + b })\n});\n\nmcp.listen();'),
'{}'
FROM `cms_apis` WHERE slug = 'mcp';

INSERT INTO `cms_api_endpoints` (`api_id`, `name`, `method`, `endpoint`, `description`, `parameters`, `response_schema`, `example_request`, `example_response`)
SELECT id, 'tool', 'SDK', 'createServer(options).tool(name, options)',
'Adds a tool. Arguments are validated before the handler runs. The handler receives (args, { user }) where user is the signed-in member { id, email, firstName, lastName }, or null with auth "none". Return a string, any JSON value, or a full MCP result with a content array. Thrown errors are reported to the client with their message, so keep secrets out of error messages.',
JSON_OBJECT(
  'name', JSON_OBJECT('type', 'string', 'required', TRUE, 'description', 'Tool name: letters, digits, _ . - (max 64)'),
  'options', JSON_OBJECT('type', 'object', 'required', TRUE, 'description', '{ description, input?, handler, title?, readOnly?, destructive? }. input maps parameter names to a type ("string", "number", "integer", "boolean", "array", "object"; append ? for optional) or a JSON Schema property (plus optional: true or default); a full JSON Schema object also works.')
), '{}',
JSON_OBJECT('code', 'mcp.tool(''search_notes'', {\n  description: ''Search notes by text'',\n  readOnly: true,\n  input: {\n    query: ''string'',\n    limit: { type: ''integer'', minimum: 1, maximum: 50, default: 10, description: ''Max results'' }\n  },\n  handler: async ({ query, limit }, { user }) => {\n    const { records } = await DatabaseAPI.query(''notes'', { owner: user.email }, { limit: 500 });\n    return records.filter((n) => n.text.includes(query)).slice(0, limit);\n  }\n});'),
'{}'
FROM `cms_apis` WHERE slug = 'mcp';

INSERT INTO `cms_api_endpoints` (`api_id`, `name`, `method`, `endpoint`, `description`, `parameters`, `response_schema`, `example_request`, `example_response`)
SELECT id, 'listen', 'SDK', 'createServer(options).listen(port?)',
'Starts an HTTP server on the PORT env var. Use this when the codespace is only an MCP server. After the deploy, connect a client to https://cs-<id>.apps.fringelo.com/mcp or https://<custom domain>/mcp.',
JSON_OBJECT('port', JSON_OBJECT('type', 'number', 'required', FALSE, 'description', 'Defaults to process.env.PORT')),
'{}', JSON_OBJECT('code', 'mcp.listen();'), '{}'
FROM `cms_apis` WHERE slug = 'mcp';

INSERT INTO `cms_api_endpoints` (`api_id`, `name`, `method`, `endpoint`, `description`, `parameters`, `response_schema`, `example_request`, `example_response`)
SELECT id, 'handle', 'SDK', 'createServer(options).handle(req, res)',
'Adds the MCP server to an existing Node HTTP server or Express app. Resolves to true when the request was an MCP or OAuth route and has been answered. Call it before your own authentication and before any body parser, because MCP brings its own login and reads the raw body.',
JSON_OBJECT(
  'req', JSON_OBJECT('type', 'IncomingMessage', 'required', TRUE, 'description', 'Node request'),
  'res', JSON_OBJECT('type', 'ServerResponse', 'required', TRUE, 'description', 'Node response')
), '{}',
JSON_OBJECT('code', 'http.createServer(async (req, res) => {\n  if (await mcp.handle(req, res)) return;\n  res.end(''my app'');\n}).listen(process.env.PORT);\n\n// Express: app.use(async (req, res, next) => { if (!(await mcp.handle(req, res))) next(); });'),
'{}'
FROM `cms_apis` WHERE slug = 'mcp';
