/** True only for a pick message from our own popup on our own origin. */
export function isPickMessage(e, popup, origin = location.origin) {
  return !!popup && e.origin === origin && e.source === popup && e.data?.source === 'apexfinder' && Array.isArray(e.data.files);
}

/** Open the finder centred over this window in picker mode; onSelect(files) gets [{url, name, path, width, height, size, resource}]. */
export function popup({ url = '/apexfinder', multiple = false, resource, onSelect = () => {}, width = 1100, height = 720 } = {}) {
  const u = new URL(url, location.href);
  u.searchParams.set('picker', '1');
  u.searchParams.set('multiple', multiple ? '1' : '0');
  if (resource) u.searchParams.set('resource', resource);
  const w = Math.min(width, screen.availWidth - 40), h = Math.min(height, screen.availHeight - 60);
  const left = (window.screenX ?? 0) + Math.max(0, (window.outerWidth - w) / 2);
  const top = (window.screenY ?? 0) + Math.max(0, (window.outerHeight - h) / 2);
  const win = window.open(u.toString(), 'apexfinder', `width=${w},height=${h},left=${left},top=${top},resizable=yes,scrollbars=yes`);
  if (!win) return null;
  function onMessage(e) {
    if (!isPickMessage(e, win)) return;
    window.removeEventListener('message', onMessage);
    onSelect(e.data.files);
  }
  window.addEventListener('message', onMessage);
  win.focus?.();
  return win;
}

/** Fill an input with the picked URL(s) (comma-joined when multiple) and fire input/change so frameworks notice. */
export function bindInput(input, opts = {}) {
  return popup({
    ...opts,
    onSelect(files) {
      input.value = files.map((f) => f.url).join(',');
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      opts.onSelect?.(files);
    },
  });
}
