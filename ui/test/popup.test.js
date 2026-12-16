import { describe, it, expect, vi, afterEach } from 'vitest';
import { isPickMessage, popup, bindInput } from '../src/integrations/popup.js';
import { returnPick } from '../src/lib/pick.js';

const files = [{ url: '/storage/images/a.png', name: 'a.png', path: 'a.png', width: 1, height: 1, size: 9, resource: 'images' }];
const fakePopup = () => ({ focus() {} });

afterEach(() => vi.restoreAllMocks());

describe('isPickMessage', () => {
  const win = fakePopup();
  const ok = { origin: location.origin, source: win, data: { source: 'apexfinder', files } };
  it('accepts our popup on our origin', () => expect(isPickMessage(ok, win)).toBe(true));
  it('rejects a foreign origin', () => expect(isPickMessage({ ...ok, origin: 'https://evil.test' }, win)).toBe(false));
  it('rejects another window', () => expect(isPickMessage({ ...ok, source: fakePopup() }, win)).toBe(false));
  it('rejects other payloads', () => {
    expect(isPickMessage({ ...ok, data: { source: 'other', files } }, win)).toBe(false);
    expect(isPickMessage({ ...ok, data: { source: 'apexfinder' } }, win)).toBe(false);
    expect(isPickMessage(ok, null)).toBe(false);
  });
});

describe('popup', () => {
  it('opens picker mode and only reacts to its own popup', () => {
    const win = fakePopup();
    const open = vi.spyOn(window, 'open').mockReturnValue(win);
    const onSelect = vi.fn();
    popup({ url: '/apexfinder', multiple: true, resource: 'videos', onSelect });
    const url = new URL(open.mock.calls[0][0]);
    expect(url.pathname).toBe('/apexfinder');
    expect(Object.fromEntries(url.searchParams)).toEqual({ picker: '1', multiple: '1', resource: 'videos' });

    window.dispatchEvent(new MessageEvent('message', { origin: 'https://evil.test', source: win, data: { source: 'apexfinder', files } }));
    expect(onSelect).not.toHaveBeenCalled();
    window.dispatchEvent(new MessageEvent('message', { origin: location.origin, source: win, data: { source: 'apexfinder', files } }));
    expect(onSelect).toHaveBeenCalledWith(files);
  });

  it('bindInput fills the input and fires input + change', () => {
    const win = fakePopup();
    vi.spyOn(window, 'open').mockReturnValue(win);
    const input = document.createElement('input');
    const seen = [];
    input.addEventListener('input', () => seen.push('input'));
    input.addEventListener('change', () => seen.push('change'));
    bindInput(input, {});
    window.dispatchEvent(new MessageEvent('message', { origin: location.origin, source: win, data: { source: 'apexfinder', files } }));
    expect(input.value).toBe(files[0].url);
    expect(seen).toEqual(['input', 'change']);
  });
});

describe('returnPick', () => {
  it('posts to the opener on our own origin, then closes', () => {
    const opener = { postMessage: vi.fn() };
    const win = { opener, close: vi.fn(), location: { origin: 'https://site.test' } };
    expect(returnPick({}, files, win)).toBe(true);
    expect(opener.postMessage).toHaveBeenCalledWith({ source: 'apexfinder', files }, 'https://site.test');
    expect(win.close).toHaveBeenCalled();
  });
  it('uses the CKEditor 4 callback when ckFuncNum is set', () => {
    const callFunction = vi.fn();
    const win = { opener: { CKEDITOR: { tools: { callFunction } }, postMessage: vi.fn() }, close: vi.fn(), location: { origin: 'x' } };
    returnPick({ ckFuncNum: '7' }, files, win);
    expect(callFunction).toHaveBeenCalledWith('7', files[0].url);
    expect(win.opener.postMessage).not.toHaveBeenCalled();
  });
  it('returns false without an opener', () => expect(returnPick({}, files, { opener: null, close: vi.fn() })).toBe(false));
});
