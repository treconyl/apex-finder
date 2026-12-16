import { chunkPlan, uploadId } from './chunk.js';

/** Thin client for the ApexFinder JSON API. Every call carries the resource key and the CSRF token. */
export function createApi(cfg, t) {
  const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-Requested-With': 'XMLHttpRequest' };

  async function fail(res) {
    if (res.status === 419) return new Error(t('sessionExpired'));
    const body = await res.json().catch(() => ({}));
    return new Error(body.message || body.errors?.[0]?.message || body.error?.message || `${res.status} ${res.statusText}`);
  }

  async function call(method, path, resource, data = {}) {
    let res;
    try {
      if (method === 'GET') {
        const qs = new URLSearchParams({ resource, ...Object.fromEntries(Object.entries(data).filter(([, v]) => v !== undefined && v !== null && v !== '')) });
        res = await fetch(`${cfg.api}/${path}?${qs}`, { headers, credentials: 'same-origin' });
      } else {
        res = await fetch(`${cfg.api}/${path}`, {
          method, credentials: 'same-origin',
          headers: { ...headers, 'Content-Type': 'application/json' },
          body: JSON.stringify({ resource, ...data }),
        });
      }
    } catch {
      throw new Error(t('networkError'));
    }
    if (!res.ok) throw await fail(res);
    return res.json();
  }

  /** XHR (fetch has no upload progress). Resolves the parsed JSON, rejects with a readable message. */
  function send(path, form, onProgress) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      xhr.open('POST', `${cfg.api}/${path}`);
      for (const [k, v] of Object.entries(headers)) xhr.setRequestHeader(k, v);
      xhr.upload.onprogress = (e) => e.lengthComputable && onProgress?.(e.loaded);
      xhr.onload = () => {
        let body = {};
        try { body = JSON.parse(xhr.responseText); } catch { /* non-JSON error page */ }
        if (xhr.status >= 200 && xhr.status < 300) return resolve(body);
        reject(new Error(xhr.status === 419 ? t('sessionExpired') : body.errors?.[0]?.message || body.message || `${xhr.status}`));
      };
      xhr.onerror = () => reject(new Error(t('networkError')));
      xhr.send(form);
    });
  }

  return {
    list: (resource, params) => call('GET', 'list', resource, params),
    folders: (resource, folder) => call('GET', 'folders', resource, { folder }),
    createFolder: (resource, folder, name) => call('POST', 'folder', resource, { folder, name }),
    rename: (resource, path, name) => call('POST', 'rename', resource, { path, name }),
    move: (resource, paths, to) => call('POST', 'move', resource, { paths, to }),
    copy: (resource, paths, to) => call('POST', 'copy', resource, { paths, to }),
    remove: (resource, paths) => call('POST', 'delete', resource, { paths }),
    edit: (resource, data) => call('POST', 'edit', resource, data),
    thumbUrl: (resource, file, size = 's') => `${cfg.api}/thumb?${new URLSearchParams({ resource, path: file.path, size, v: file.version ?? '' })}`,

    /** One file: a single request when it fits, else sequential chunks. onProgress gets a 0..1 fraction. Resolves the stored file. */
    async upload(resource, folder, file, onProgress) {
      if (file.size <= cfg.chunkBytes) {
        const form = new FormData();
        form.append('resource', resource);
        form.append('folder', folder);
        form.append('file', file);
        const body = await send('upload', form, (n) => onProgress?.(n / file.size));
        if (!body.files?.length) throw new Error(body.errors?.[0]?.message || 'Upload failed');
        return body.files[0];
      }
      const id = uploadId();
      const plan = chunkPlan(file.size, cfg.chunkBytes);
      let body;
      for (const [i, [start, end]] of plan.entries()) {
        const form = new FormData();
        for (const [k, v] of Object.entries({ resource, folder, upload_id: id, index: i, total: plan.length, size: file.size, name: file.name })) form.append(k, String(v));
        form.append('chunk', file.slice(start, end), 'blob');
        body = await send('chunk', form, (n) => onProgress?.((start + n) / file.size));
      }
      return body;
    },
  };
}
