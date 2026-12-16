import { Extension as h } from "@tiptap/core";
import { Plugin as w, PluginKey as g } from "@tiptap/pm/state";
function x(e, n, a = location.origin) {
  return !!n && e.origin === a && e.source === n && e.data?.source === "apexfinder" && Array.isArray(e.data.files);
}
function y({ url: e = "/apexfinder", multiple: n = !1, resource: a, onSelect: i = () => {
}, width: r = 1100, height: t = 720 } = {}) {
  const s = new URL(e, location.href);
  s.searchParams.set("picker", "1"), s.searchParams.set("multiple", n ? "1" : "0"), a && s.searchParams.set("resource", a);
  const o = Math.min(r, screen.availWidth - 40), c = Math.min(t, screen.availHeight - 60), f = (window.screenX ?? 0) + Math.max(0, (window.outerWidth - o) / 2), m = (window.screenY ?? 0) + Math.max(0, (window.outerHeight - c) / 2), l = window.open(s.toString(), "apexfinder", `width=${o},height=${c},left=${f},top=${m},resizable=yes,scrollbars=yes`);
  if (!l) return null;
  function u(d) {
    x(d, l) && (window.removeEventListener("message", u), i(d.data.files));
  }
  return window.addEventListener("message", u), l.focus?.(), l;
}
async function P(e, { uploadUrl: n, csrf: a }) {
  const i = new FormData();
  i.append("upload", e);
  const r = await fetch(n, {
    method: "POST",
    body: i,
    credentials: "same-origin",
    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", ...a ? { "X-CSRF-TOKEN": a } : {} }
  }), t = await r.json().catch(() => ({}));
  if (!r.ok || !t.uploaded || !t.url) throw new Error(t.error?.message || t.message || `Upload failed (${r.status})`);
  return t.url;
}
const p = (e) => [...e ?? []].filter((n) => n.type?.startsWith("image/")), E = h.create({
  name: "apexFinder",
  addOptions() {
    return { url: "/apexfinder", uploadUrl: "/apexfinder/api/quick-upload?resource=images", csrf: "", multiple: !0, onError: (e) => console.error(e) };
  },
  addCommands() {
    return {
      openApexFinder: () => ({ editor: e }) => (y({
        url: this.options.url,
        multiple: this.options.multiple,
        resource: "images",
        onSelect: (n) => e.chain().focus().insertContent(n.map((a) => ({ type: "image", attrs: { src: a.url, alt: a.name } }))).run()
      }), !0)
    };
  },
  addProseMirrorPlugins() {
    const { editor: e, options: n } = this, a = (i, r) => {
      Promise.all(i.map((t) => P(t, n).then((s) => ({ type: "image", attrs: { src: s, alt: t.name } })))).then((t) => (r == null ? e.chain().focus().insertContent(t) : e.chain().focus().insertContentAt(r, t)).run()).catch(n.onError);
    };
    return [new w({
      key: new g("apexFinderUpload"),
      props: {
        handlePaste(i, r) {
          const t = p(r.clipboardData?.files);
          return t.length ? (a(t), !0) : !1;
        },
        handleDrop(i, r, t, s) {
          const o = s ? [] : p(r.dataTransfer?.files);
          return o.length ? (r.preventDefault(), a(o, i.posAtCoords({ left: r.clientX, top: r.clientY })?.pos), !0) : !1;
        }
      }
    })];
  }
});
export {
  E as ApexFinder,
  E as default,
  P as quickUpload
};
