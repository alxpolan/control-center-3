class AppAuthClient {
  constructor() {
    this.baseUrl = (process.env.FRINGELO_API_URL || 'https://gw.fringelo.com') + '/appauth/public';
    this.apiKey = process.env['[{[apiKey]}]'] || '';
  }

  async signUp(email, password, displayName) {
    return this._post('/signup', { email, password, display_name: displayName });
  }

  async signIn(email, password) {
    return this._post('/signin', { email, password });
  }

  async verifyToken(token) {
    return this._post('/verify', { token });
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
      throw new Error(`App Auth: invalid response (HTTP ${res.status})`);
    }
    if (!res.ok) {
      throw new Error(data.error || `App Auth error (HTTP ${res.status})`);
    }
    return data;
  }
}

export default new AppAuthClient();
