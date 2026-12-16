import { popup } from './popup.js';

/** CKEditor 5 upload adapter: XHR POST of the pasted/dropped file as field `upload` to the quick-upload route. */
class Adapter {
  constructor(loader, opts) { this.loader = loader; this.opts = opts; }
  upload() {
    return this.loader.file.then((file) => new Promise((resolve, reject) => {
      const xhr = (this.xhr = new XMLHttpRequest());
      xhr.open('POST', this.opts.uploadUrl, true);
      xhr.responseType = 'json';
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      if (this.opts.csrf) xhr.setRequestHeader('X-CSRF-TOKEN', this.opts.csrf);
      xhr.upload.onprogress = (e) => {
        if (e.lengthComputable) { this.loader.uploadTotal = e.total; this.loader.uploaded = e.loaded; }
      };
      xhr.onerror = () => reject(`Upload failed: ${file.name}`);
      xhr.onabort = () => reject();
      xhr.onload = () => {
        const r = xhr.response;
        if (xhr.status >= 200 && xhr.status < 300 && r?.url) resolve({ default: r.url });
        else reject(r?.error?.message || r?.message || `Upload failed (${xhr.status})`);
      };
      const data = new FormData();
      data.append('upload', file);
      xhr.send(data);
    }));
  }
  abort() { this.xhr?.abort(); }
}

/** Returns a CKEditor 5 function-plugin: upload adapter + toolbar button 'apexFinder'. Use in extraPlugins. */
function ApexFinderCK5(opts = {}) {
  const o = { url: '/apexfinder', uploadUrl: '/apexfinder/api/quick-upload?resource=images', ...opts };
  return function ApexFinderPlugin(editor) {
    if (editor.plugins.has('FileRepository')) {
      editor.plugins.get('FileRepository').createUploadAdapter = (loader) => new Adapter(loader, o);
    }
    const ButtonView = o.ButtonView || window.CKEDITOR?.ButtonView;
    if (!ButtonView) return;
    editor.ui.componentFactory.add('apexFinder', (locale) => {
      const view = new ButtonView(locale);
      view.set({
        label: o.label || 'Thư viện ảnh',
        tooltip: true,
        icon: '<svg viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg"><path fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" d="M2.5 5.5a1 1 0 0 1 1-1h4l1.5 2h7.5a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1z"/><circle cx="7.5" cy="10" r="1.25" fill="currentColor"/><path fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" d="m4.5 14.5 4-3.5 3 2.5 2-1.5 2.5 2.5"/></svg>',
      });
      view.on('execute', () => popup({
        url: o.url, multiple: true, resource: o.resource || 'images',
        onSelect: (files) => {
          const urls = files.filter((f) => f.width || /\.(jpe?g|png|gif|webp|avif|svg)$/i.test(f.url)).map((f) => f.url);
          if (urls.length) editor.execute('insertImage', { source: urls });
          else files.forEach((f) => editor.execute('link', f.url));
        },
      }));
      return view;
    });
  };
}

window.ApexFinderCK5 = ApexFinderCK5;
