import { describe, it, expect, vi, afterEach } from 'vitest';
import { createApi } from '../src/lib/api.js';

const t = (k) => k;

class FakeXHR {
  static sent = [];
  upload = {};
  headers = {};
  open(method, url) { this.url = url; }
  setRequestHeader(k, v) { this.headers[k] = v; }
  send(form) {
    FakeXHR.sent.push({ url: this.url, form, headers: this.headers });
    const single = form.get('index') === null;
    const last = single || +form.get('index') === +form.get('total') - 1;
    const dto = { name: 'big.mp4', path: 'big.mp4' };
    this.status = last ? 201 : 200;
    this.responseText = JSON.stringify(single ? { files: [dto], errors: [] } : last ? dto : { received: +form.get('index') });
    const n = (form.get('chunk') ?? form.get('file')).size;
    this.upload.onprogress?.({ lengthComputable: true, loaded: n, total: n });
    this.onload();
  }
}

afterEach(() => { FakeXHR.sent = []; vi.unstubAllGlobals(); });

describe('api.upload', () => {
  const cfg = { api: '/af/api', csrf: 'tok', chunkBytes: 4 };

  it('sends a small file in one upload request', async () => {
    vi.stubGlobal('XMLHttpRequest', FakeXHR);
    const api = createApi(cfg, t);
    await api.upload('images', 'a', new File(['abc'], 'x.png'), () => {});
    expect(FakeXHR.sent.map((s) => s.url)).toEqual(['/af/api/upload']);
    expect(FakeXHR.sent[0].headers['X-CSRF-TOKEN']).toBe('tok');
    expect(FakeXHR.sent[0].form.get('resource')).toBe('images');
  });

  it('splits a file larger than chunkBytes into ordered chunk requests with one upload_id', async () => {
    vi.stubGlobal('XMLHttpRequest', FakeXHR);
    const api = createApi(cfg, t);
    const progress = [];
    const dto = await api.upload('videos', '', new File(['0123456789'], 'big.mp4'), (p) => progress.push(p));
    expect(dto.path).toBe('big.mp4');
    expect(FakeXHR.sent).toHaveLength(3);
    const ids = new Set(FakeXHR.sent.map((s) => s.form.get('upload_id')));
    expect(ids.size).toBe(1);
    expect(FakeXHR.sent.map((s) => [s.url, s.form.get('index'), s.form.get('total'), s.form.get('size'), s.form.get('chunk').size]))
      .toEqual([['/af/api/chunk', '0', '3', '10', 4], ['/af/api/chunk', '1', '3', '10', 4], ['/af/api/chunk', '2', '3', '10', 2]]);
    expect(progress.at(-1)).toBeCloseTo(1);
  });
});
