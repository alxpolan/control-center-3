class FilesAPI {
  constructor() {
    this.baseUrl = (process.env.FRINGELO_API_URL || 'https://gw.fringelo.com') + '/files';
    this.apiKey = process.env['[{[apiKey]}]'] || '';
  }

  async upload(file, folder = '') {
    const formData = new FormData();
    formData.append('file', file);
    if (folder) formData.append('folder', folder);

    const response = await fetch(`${this.baseUrl}/upload`, {
      method: 'POST',
      headers: { 'Authorization': `Bearer ${this.apiKey}` },
      body: formData
    });
    return this.handleResponse(response);
  }

  async list(folder = '') {
    const queryString = folder ? `?folder=${encodeURIComponent(folder)}` : '';
    const response = await fetch(`${this.baseUrl}${queryString}`, {
      headers: this.getHeaders()
    });
    return this.handleResponse(response);
  }

  async delete(fileId) {
    const response = await fetch(`${this.baseUrl}/${fileId}`, {
      method: 'DELETE',
      headers: this.getHeaders()
    });
    return this.handleResponse(response);
  }

  async getDownloadUrl(fileId) {
    const response = await fetch(`${this.baseUrl}/${fileId}/download-url`, {
      headers: this.getHeaders()
    });
    const data = await this.handleResponse(response);
    return data.data.downloadUrl;
  }

  // Zips everything physically in a folder — simple, but includes any
  // orphaned files your own app no longer considers "active" (e.g. after
  // deleting a database row without also deleting its file). Prefer
  // getZipUrlForFiles() if you track your own set of active file ids.
  async getZipUrl(folder) {
    const response = await fetch(`${this.baseUrl}/zip?folder=${encodeURIComponent(folder)}`, {
      headers: this.getHeaders()
    });
    const data = await this.handleResponse(response);
    return data.data.url;
  }

  // Zips exactly the given file ids (e.g. the file_path values of rows you
  // still have in your own table) — nothing else, regardless of what else
  // physically sits in the same folder.
  async getZipUrlForFiles(fileIds) {
    const response = await fetch(`${this.baseUrl}/zip`, {
      method: 'POST',
      headers: this.getHeaders(),
      body: JSON.stringify({ files: fileIds })
    });
    const data = await this.handleResponse(response);
    return data.data.url;
  }

  getHeaders() {
    const headers = { 'Content-Type': 'application/json' };
    if (this.apiKey) headers['Authorization'] = `Bearer ${this.apiKey}`;
    return headers;
  }

  async handleResponse(response) {
    if (!response.ok) {
      let message = `${response.status} ${response.statusText}`;
      try {
        const data = await response.json();
        if (data && data.message) message = data.message;
      } catch (e) { /* non-JSON error body: keep the status line */ }
      throw new Error(`Files API Error: ${message}`);
    }
    return response.json();
  }
}

export default new FilesAPI();
