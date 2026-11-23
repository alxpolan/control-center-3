// Claude API SDK — 1:1 counterpart of openaiSDK.js / geminiSDK.js.
//
// Talks to the Fringelo gateway (baseUrl + '/claude'), which forwards to
// https://api.anthropic.com (v1). Paths below are provider paths WITHOUT the
// /v1 prefix, same convention as the other provider SDKs:
//   GET  /models                  -> GET  /v1/models
//   POST /messages                -> POST /v1/messages
//   POST /messages/count_tokens   -> POST /v1/messages/count_tokens
// The gateway authenticates the injected CLAUDE_API_KEY subscription key and
// adds the upstream x-api-key / anthropic-version headers.
class ClaudeAPI {
  constructor() {
    this.baseUrl = (process.env.FRINGELO_API_URL || 'https://gw.fringelo.com') + '/claude';
    this.apiKey = process.env['[{[apiKey]}]'] || '';
    this.defaultModel = 'claude-haiku-5-5';
    this.defaultMaxTokens = 1024;
  }

  async models(options = {}) {
    const params = new URLSearchParams();
    if (options.limit != null) params.set('limit', options.limit);
    if (options.after_id) params.set('after_id', options.after_id);
    if (options.before_id) params.set('before_id', options.before_id);
    const query = params.toString();
    return this._get(`/models${query ? `?${query}` : ''}`);
  }

  async generate(prompt, options = {}) {
    return this._post('/messages', this._body(prompt, options));
  }

  async chat(messages, options = {}) {
    return this._post('/messages', this._body(messages, options));
  }

  async countTokens(prompt, options = {}) {
    const body = this._body(prompt, options);
    delete body.max_tokens;
    delete body.stream;
    delete body.stop_sequences;
    return this._post('/messages/count_tokens', body);
  }

  // Turns free text into a typed object: describe the shape in plain English
  // (e.g. "{provider: string, date: YYYY-MM-DD, amount: number}") and get back
  // a parsed JS value. Throws if the model doesn't return valid JSON.
  async extractJSON(text, schemaDescription, options = {}) {
    const prompt = `Extract structured data from the text below and return ONLY a single JSON value matching this shape — no markdown, no code fences, no commentary, just the JSON:\n\n${schemaDescription}\n\nText:\n"""\n${text}\n"""`;
    const response = await this.generate(prompt, { max_tokens: 1024, ...options });
    const raw = (response.content || []).map((b) => b.text || '').join('').trim();
    const cleaned = raw.replace(/^```(?:json)?\s*/i, '').replace(/```\s*$/, '').trim();
    try {
      return JSON.parse(cleaned);
    } catch (e) {
      throw new Error(`Claude extractJSON: model did not return valid JSON: ${cleaned.slice(0, 200)}`);
    }
  }

  _messages(input) {
    if (typeof input === 'string') {
      return [{ role: 'user', content: input }];
    }
    return (input || []).map((m) => {
      if (typeof m === 'string') return { role: 'user', content: m };
      return {
        role: m.role === 'assistant' ? 'assistant' : 'user',
        content: m.content != null ? m.content : (m.text || '')
      };
    });
  }

  _body(input, options) {
    const body = {
      model: options.model || this.defaultModel,
      max_tokens: options.max_tokens != null ? options.max_tokens : this.defaultMaxTokens,
      messages: this._messages(input)
    };
    this._applyConfig(body, options);
    return body;
  }

  _applyConfig(body, options) {
    if (options.system != null) {
      body.system = options.system;
    }
    if (options.stream != null) {
      body.stream = options.stream;
    }
    if (options.stop_sequences) {
      body.stop_sequences = options.stop_sequences;
    }
    if (options.tools) {
      body.tools = options.tools;
    }
    if (options.tool_choice) {
      body.tool_choice = options.tool_choice;
    }
    if (options.thinking) {
      body.thinking = options.thinking;
    }
    if (options.temperature != null) {
      body.temperature = options.temperature;
    }
    if (options.top_p != null) {
      body.top_p = options.top_p;
    }
    if (options.top_k != null) {
      body.top_k = options.top_k;
    }
    if (options.service_tier) {
      body.service_tier = options.service_tier;
    }
    if (options.output_config) {
      body.output_config = options.output_config;
    }
    if (options.metadata) {
      body.metadata = options.metadata;
    }
  }

  _headers() {
    return { 'Content-Type': 'application/json', 'Authorization': `Bearer ${this.apiKey}` };
  }

  async _get(path) {
    return this._handle(await fetch(`${this.baseUrl}${path}`, { headers: this._headers() }));
  }

  async _post(path, body) {
    return this._handle(await fetch(`${this.baseUrl}${path}`, { method: 'POST', headers: this._headers(), body: JSON.stringify(body) }));
  }

  async _handle(res) {
    let data;
    try {
      data = await res.json();
    } catch (e) {
      throw new Error(`Claude: invalid response (HTTP ${res.status})`);
    }
    if (!res.ok) {
      throw new Error((data.error && data.error.message) || `Claude error (HTTP ${res.status})`);
    }
    return data;
  }
}

export default new ClaudeAPI();
