import { Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { popup } from './popup.js';

/** POST an image to the quick-upload route; resolves its public URL or throws the server's message. */
export async function quickUpload(file, { uploadUrl, csrf }) {
  const body = new FormData();
  body.append('upload', file);
  const res = await fetch(uploadUrl, {
    method: 'POST', body, credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}) },
  });
  const r = await res.json().catch(() => ({}));
  if (!res.ok || !r.uploaded || !r.url) throw new Error(r.error?.message || r.message || `Upload failed (${res.status})`);
  return r.url;
}

const images = (list) => [...(list ?? [])].filter((f) => f.type?.startsWith('image/'));

/** Tiptap extension: `editor.commands.openApexFinder()` inserts picked images; pasted/dropped images upload first. Needs the Image extension. */
export const ApexFinder = Extension.create({
  name: 'apexFinder',

  addOptions() {
    return { url: '/apexfinder', uploadUrl: '/apexfinder/api/quick-upload?resource=images', csrf: '', multiple: true, onError: (e) => console.error(e) };
  },

  addCommands() {
    return {
      openApexFinder: () => ({ editor }) => {
        popup({
          url: this.options.url, multiple: this.options.multiple, resource: 'images',
          onSelect: (files) => editor.chain().focus().insertContent(files.map((f) => ({ type: 'image', attrs: { src: f.url, alt: f.name } }))).run(),
        });
        return true;
      },
    };
  },

  addProseMirrorPlugins() {
    const { editor, options } = this;
    const insert = (files, pos) => {
      Promise.all(files.map((f) => quickUpload(f, options).then((src) => ({ type: 'image', attrs: { src, alt: f.name } }))))
        .then((nodes) => (pos == null ? editor.chain().focus().insertContent(nodes) : editor.chain().focus().insertContentAt(pos, nodes)).run())
        .catch(options.onError);
    };
    return [new Plugin({
      key: new PluginKey('apexFinderUpload'),
      props: {
        handlePaste(view, event) {
          const files = images(event.clipboardData?.files);
          if (!files.length) return false;
          insert(files);
          return true;
        },
        handleDrop(view, event, slice, moved) {
          const files = moved ? [] : images(event.dataTransfer?.files);
          if (!files.length) return false;
          event.preventDefault();
          insert(files, view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos);
          return true;
        },
      },
    })];
  },
});

export default ApexFinder;
