import { describe, it, expect, vi, afterEach } from 'vitest';
import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Image from '@tiptap/extension-image';
import { ApexFinder } from '../src/integrations/tiptap.js';

const make = () => new Editor({
  element: document.createElement('div'),
  extensions: [StarterKit, Image, ApexFinder.configure({ url: '/apexfinder', uploadUrl: '/apexfinder/api/quick-upload', csrf: 'tok' })],
  content: '<p>hi</p>',
});
const until = async (fn) => { for (let i = 0; i < 50 && !fn(); i++) await new Promise((r) => setTimeout(r, 5)); };

afterEach(() => { vi.restoreAllMocks(); vi.unstubAllGlobals(); });

describe('Tiptap ApexFinder', () => {
  it('openApexFinder inserts the picked images', async () => {
    const win = { focus() {} };
    const open = vi.spyOn(window, 'open').mockReturnValue(win);
    const editor = make();
    expect(editor.commands.openApexFinder()).toBe(true);
    expect(new URL(open.mock.calls[0][0]).searchParams.get('picker')).toBe('1');
    window.dispatchEvent(new MessageEvent('message', {
      origin: location.origin, source: win,
      data: { source: 'apexfinder', files: [{ url: '/storage/images/a.png', name: 'a.png' }, { url: '/storage/images/b.png', name: 'b.png' }] },
    }));
    expect(editor.getHTML()).toContain('src="/storage/images/a.png"');
    expect(editor.getHTML()).toContain('src="/storage/images/b.png"');
    editor.destroy();
  });

  it('uploads a pasted image and inserts its URL', async () => {
    const fetch = vi.fn(async () => new Response(JSON.stringify({ uploaded: 1, fileName: 'p.png', url: '/storage/images/p.png' }), { status: 200 }));
    vi.stubGlobal('fetch', fetch);
    const editor = make();
    const file = new File([new Uint8Array([137, 80, 78, 71])], 'p.png', { type: 'image/png' });
    const handled = editor.view.someProp('handlePaste', (f) => f(editor.view, { clipboardData: { getData: () => '', files: [file] } }));
    expect(handled).toBe(true);
    await until(() => editor.getHTML().includes('p.png'));
    const [url, init] = fetch.mock.calls[0];
    expect(url).toBe('/apexfinder/api/quick-upload');
    expect(init.headers['X-CSRF-TOKEN']).toBe('tok');
    expect(init.body.get('upload')).toBeInstanceOf(File);
    expect(editor.getHTML()).toContain('src="/storage/images/p.png"');
    editor.destroy();
  });

  it('leaves non-image pastes to the editor and reports upload errors', async () => {
    const onError = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ uploaded: 0, error: { message: 'Quá lớn' } }), { status: 422 })));
    const editor = new Editor({ element: document.createElement('div'), extensions: [StarterKit, Image, ApexFinder.configure({ onError })] });
    expect(editor.view.someProp('handlePaste', (f) => f(editor.view, { clipboardData: { getData: () => '', files: [new File(['x'], 'a.txt', { type: 'text/plain' })] } }))).toBeFalsy();
    editor.view.someProp('handlePaste', (f) => f(editor.view, { clipboardData: { getData: () => '', files: [new File(['x'], 'a.png', { type: 'image/png' })] } }));
    await until(() => onError.mock.calls.length);
    expect(onError.mock.calls[0][0].message).toBe('Quá lớn');
    editor.destroy();
  });
});
