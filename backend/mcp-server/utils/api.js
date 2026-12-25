export async function cmsRequest(endpoint, options = {}, context) {
  const url = `${context.backendUrl}/${endpoint}`;
  
  const headers = {
    'Authorization': context.token,
    'Content-Type': options.contentType || 'application/x-www-form-urlencoded',
    ...options.headers
  };
  
  const fetchOptions = {
    method: options.method || 'POST',
    headers
  };
  
  if (options.body) {
    if (options.contentType === 'application/json') {
      fetchOptions.body = JSON.stringify(options.body);
    } else if (options.body instanceof URLSearchParams) {
      fetchOptions.body = options.body;
    } else {
      fetchOptions.body = new URLSearchParams(options.body);
    }
  }
  
  try {
    const response = await fetch(url, fetchOptions);
    const text = await response.text();

    if (!response.ok) {
      let detail;
      try {
        const parsed = JSON.parse(text);
        detail = parsed.error || parsed.message;
      } catch {
        detail = text.slice(0, 300);
      }
      throw new Error(typeof detail === 'string' && detail ? detail : `HTTP ${response.status}`);
    }
    if (options.expectJson === false) {
      return text;
    }
    try {
      return JSON.parse(text);
    } catch {
      return text;
    }
  } catch (error) {
    throw new Error(`CMS API Error: ${error.message}`);
  }
}

export function formatResponse(data, isError = false) {
  return {
    content: [{
      type: 'text',
      text: typeof data === 'string' ? data : JSON.stringify(data, null, 2)
    }],
    isError
  };
}

export function formatError(message) {
  return formatResponse(`Error: ${message}`, true);
}
