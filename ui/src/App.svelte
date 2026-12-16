<script>
  import { tick } from 'svelte';
  import { SvelteSet } from 'svelte/reactivity';
  import Icon from './lib/Icon.svelte';
  import Tree from './lib/Tree.svelte';
  import Editor from './lib/Editor.svelte';
  import { createApi } from './lib/api.js';
  import { makeT, formatBytes, formatDate } from './lib/i18n.js';
  import { returnPick } from './lib/pick.js';

  // cfg is static for the page's life.
  let { cfg } = $props();
  // svelte-ignore state_referenced_locally
  const t = makeT(cfg.locale);
  // svelte-ignore state_referenced_locally
  const api = createApi(cfg, t);
  const fmt = (n) => formatBytes(n, cfg.locale);
  const date = (iso) => formatDate(iso, cfg.locale);
  const RES_ICON = { images: 'image', videos: 'video', files: 'doc' };
  const VIDEO = ['mp4', 'webm', 'mov'];
  const DT = 'application/x-apexfinder';
  const lsGet = (k) => { try { return localStorage.getItem(k); } catch { return null; } };
  const lsSet = (k, v) => { try { localStorage.setItem(k, v); } catch { /* private mode */ } };
  const parentOf = (p) => (p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '');

  // ---- state ---------------------------------------------------------------------------------------------
  // svelte-ignore state_referenced_locally
  let resource = $state(cfg.resource);
  let folder = $state('');
  let q = $state('');
  let qInput = $state('');
  let sort = $state(lsGet('apexfinder.sort') || 'date');
  let order = $state(lsGet('apexfinder.order') || 'desc');
  let view = $state(lsGet('apexfinder.view') || 'grid');
  let dark = $state(document.documentElement.classList.contains('af-dark'));
  let folders = $state([]);
  let files = $state([]);
  let meta = $state(null);
  let can = $state({});
  let types = $state([]);
  let loading = $state(true);
  let loadingMore = $state(false);
  let loadError = $state('');
  let drawer = $state(false);
  let sheetHidden = $state(false);
  let dropping = $state(false);
  let dragDepth = 0;
  let menu = $state(null);
  let dialog = $state(null);
  let toasts = $state([]);
  let uploads = $state([]);
  let uploadsOpen = $state(false);
  let focusIdx = $state(0);
  let anchor = -1;
  let gridEl = $state();
  let menuEl = $state();
  let fileInput = $state();
  let sentinel = $state();

  const items = $derived([...folders, ...files]);
  const selected = new SvelteSet();
  const selItems = $derived(items.filter((i) => selected.has(i.path)));
  const one = $derived(selItems.length === 1 ? selItems[0] : null);
  const pickable = $derived(selItems.filter((i) => i.type === 'file'));
  const resCfg = $derived(cfg.resources.find((r) => r.key === resource) ?? cfg.resources[0]);
  const crumbs = $derived(folder ? folder.split('/').map((name, i, a) => ({ name, path: a.slice(0, i + 1).join('/') })) : []);
  const isVideo = (f) => VIDEO.includes(f.ext);

  // ---- tree ----------------------------------------------------------------------------------------------
  let kids = $state({});
  let open = $state({});
  let open2 = $state({});

  async function loadKids(res, path) {
    try {
      kids[`${res}|${path}`] = (await api.folders(res, path)).folders;
    } catch (e) {
      toastErr(e);
    }
  }
  function refreshKids(path) {
    const k = `${resource}|${path}`;
    if (path === '' || kids[k]) loadKids(resource, path);
  }
  const canDrop = (res, e) => res === resource && (isInternal(e) || hasFiles(e));
  const ctx = {
    get kids() { return kids; },
    get open() { return open; },
    isCurrent: (res, path) => res === resource && path === folder,
    select: (res, path) => go(res, path),
    toggle: (res, path) => { const k = `${res}|${path}`; open[k] = !open[k]; if (open[k] && !kids[k]) loadKids(res, path); },
    canDrop,
    drop: (res, path, e) => dropOn(res, path, e),
  };
  // Folder picker for "move to / copy to": same folder cache, its own expanded state.
  const ctx2 = {
    get kids() { return kids; },
    get open() { return open2; },
    isCurrent: (res, path) => dialog?.target === path,
    select: (res, path) => { if (dialog) dialog.target = path; },
    toggle: (res, path) => { const k = `${res}|${path}`; open2[k] = !open2[k]; if (open2[k] && !kids[k]) loadKids(res, path); },
    canDrop: () => false,
    drop: () => {},
  };

  // ---- loading -------------------------------------------------------------------------------------------
  let reqId = 0;
  async function load(more = false) {
    const id = ++reqId;
    if (more) loadingMore = true;
    else loading = true;
    loadError = '';
    try {
      const r = await api.list(resource, { folder, q, sort, order, page: more ? meta.page + 1 : 1, per_page: 100 });
      if (id !== reqId) return;
      if (more) files = [...files, ...r.files];
      else {
        folders = r.folders;
        files = r.files;
        selected.clear();
        focusIdx = 0;
        anchor = -1;
      }
      meta = r.meta;
      can = r.can;
      types = r.types;
    } catch (e) {
      if (id === reqId) loadError = e.message;
    } finally {
      if (id === reqId) loading = loadingMore = false;
    }
  }

  function go(res, path) {
    if (res !== resource) {
      resource = res;
      if (!kids[`${res}|`]) loadKids(res, '');
    }
    folder = path;
    q = qInput = '';
    drawer = false;
    // Keep the tree in step with where we are.
    const parts = path ? path.split('/') : [];
    parts.forEach((_, i) => {
      const p = parts.slice(0, i + 1).join('/');
      const k = `${res}|${parentOf(p)}`;
      if (i > 0 || parentOf(p) !== '') open[k] = true;
      if (!kids[k]) loadKids(res, parentOf(p));
    });
    load();
  }

  let searchTimer;
  function onSearch(v) {
    qInput = v;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => { q = qInput.trim(); load(); }, 300);
  }

  function setSort(s, o = order) {
    sort = s;
    order = o;
    lsSet('apexfinder.sort', s);
    lsSet('apexfinder.order', o);
    load();
  }
  function setView(v) {
    view = v;
    lsSet('apexfinder.view', v);
  }
  function toggleTheme() {
    dark = !dark;
    document.documentElement.classList.toggle('af-dark', dark);
    lsSet('apexfinder.theme', dark ? 'dark' : 'light');
  }

  $effect(() => {
    if (!sentinel) return;
    const io = new IntersectionObserver((es) => {
      if (es[0].isIntersecting && meta && meta.page < meta.last_page && !loadingMore && !loading) load(true);
    }, { rootMargin: '400px' });
    io.observe(sentinel);
    return () => io.disconnect();
  });

  // svelte-ignore state_referenced_locally
  loadKids(resource, '');
  load();

  // ---- selection & keyboard ------------------------------------------------------------------------------
  function selectOnly(i) {
    selected.clear();
    selected.add(items[i].path);
    anchor = i;
  }
  function selectRange(a, b, keep) {
    if (!keep) selected.clear();
    for (let k = Math.min(a, b); k <= Math.max(a, b); k++) selected.add(items[k].path);
  }
  function clickItem(e, i) {
    focusIdx = i;
    sheetHidden = false;
    if (e.shiftKey && anchor >= 0) selectRange(anchor, i, e.ctrlKey || e.metaKey);
    else if (e.ctrlKey || e.metaKey) {
      const p = items[i].path;
      if (selected.has(p)) selected.delete(p);
      else selected.add(p);
      anchor = i;
    } else selectOnly(i);
  }
  function activate(item) {
    if (item.type === 'folder') go(resource, item.path);
    else if (cfg.picker) choose([item]);
    else window.open(item.url, '_blank', 'noopener');
  }
  const itemEl = (i) => gridEl?.querySelector(`#af-item-${i}`);
  function focusItem(i) {
    tick().then(() => { itemEl(i)?.focus(); itemEl(i)?.scrollIntoView({ block: 'nearest' }); });
  }
  function columns() {
    const els = gridEl?.querySelectorAll('.af-item') ?? [];
    if (els.length < 2) return 1;
    let c = 0;
    for (const el of els) { if (el.offsetTop !== els[0].offsetTop) break; c++; }
    return c || 1;
  }
  function onGridKey(e) {
    if (e.target.closest('input, textarea, select')) return;
    const n = items.length;
    if (!n) return;
    const mod = e.ctrlKey || e.metaKey;
    const cols = view === 'grid' ? columns() : 1;
    const moves = { ArrowDown: cols, ArrowUp: -cols, Home: -n, End: n, ...(view === 'grid' ? { ArrowRight: 1, ArrowLeft: -1 } : {}) };
    if (e.key in moves) {
      e.preventDefault();
      const i = Math.max(0, Math.min(n - 1, focusIdx + moves[e.key]));
      if (e.shiftKey) { if (anchor < 0) anchor = focusIdx; selectRange(anchor, i, false); }
      else if (!mod) selectOnly(i);
      focusIdx = i;
      focusItem(i);
    } else if (e.key === ' ') {
      e.preventDefault();
      const p = items[focusIdx].path;
      if (selected.has(p)) selected.delete(p);
      else selected.add(p);
      anchor = focusIdx;
    } else if (e.key === 'Enter') {
      e.preventDefault();
      activate(items[focusIdx]);
    } else if (e.key === 'Delete' && selected.size && can.delete) askDelete();
    else if (e.key === 'F2' && one && can.rename) askRename(one);
    else if (mod && e.key.toLowerCase() === 'a') {
      e.preventDefault();
      items.forEach((i) => selected.add(i.path));
    } else if (e.key === 'Escape' && !menu) selected.clear();
    else if (e.key === 'Backspace' && folder) go(resource, parentOf(folder));
    else if (e.key === 'ContextMenu' || (e.shiftKey && e.key === 'F10')) {
      e.preventDefault();
      const r = itemEl(focusIdx)?.getBoundingClientRect();
      if (r) openMenu(r.left + 24, r.top + 24, focusIdx);
    }
  }

  // ---- picker --------------------------------------------------------------------------------------------
  function choose(list = pickable) {
    const out = (cfg.multiple ? list : list.slice(0, 1)).filter((f) => f.type === 'file')
      .map((f) => ({ url: f.url, name: f.name, path: f.path, width: f.width, height: f.height, size: f.size, resource }));
    if (!out.length) return;
    if (!returnPick(cfg, out)) copy(out[0].url, t('noOpener'));
  }

  // ---- context menu --------------------------------------------------------------------------------------
  function actionsFor(it) {
    const list = [];
    if (!selected.size) {
      if (can.create_folder) list.push(['newFolder', 'folderPlus', askFolder]);
      if (can.upload) list.push(['upload', 'upload', () => fileInput.click()]);
      return list;
    }
    if (it?.type === 'folder') list.push(['open', 'folder', () => go(resource, it.path)]);
    if (cfg.picker && pickable.length) list.push(['choose', 'check', () => choose()]);
    if (it?.type === 'file') {
      list.push(['copyUrl', 'link', () => copy(it.url)]);
      list.push(['openNew', 'external', () => window.open(it.url, '_blank', 'noopener')]);
    }
    if (it && can.rename) list.push(['rename', 'pencil', () => askRename(it)]);
    if (it?.image && can.edit) list.push(['edit', 'crop', () => (dialog = { kind: 'editor', file: it })]);
    if (can.move) list.push(['moveTo', 'move', () => askTarget('move')]);
    if (can.copy) list.push(['copyTo', 'copy', () => askTarget('copy')]);
    if (can.delete) list.push(['delete', 'trash', askDelete, true]);
    return list;
  }
  function openMenu(x, y, i) {
    if (i == null) selected.clear();
    else if (!selected.has(items[i].path)) selectOnly(i);
    if (i != null) focusIdx = i;
    // Single-item actions (rename, copy URL, edit) only when exactly one item is selected.
    const list = actionsFor(i == null || selected.size > 1 ? null : items[i]);
    if (!list.length) return;
    menu = { x: Math.max(8, Math.min(x, innerWidth - 236)), y: Math.max(8, Math.min(y, innerHeight - list.length * 36 - 16)), list };
    tick().then(() => menuEl?.querySelector('button')?.focus());
  }
  function closeMenu(refocus = true) {
    menu = null;
    if (refocus) focusItem(focusIdx);
  }
  function menuKey(e) {
    const btns = [...menuEl.querySelectorAll('button')];
    const i = btns.indexOf(document.activeElement);
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      btns[(i + (e.key === 'ArrowDown' ? 1 : -1) + btns.length) % btns.length].focus();
    } else if (e.key === 'Escape' || e.key === 'Tab') {
      e.preventDefault();
      closeMenu();
    }
  }
  function winDown(e) {
    if (menu && menuEl && !menuEl.contains(e.target)) closeMenu(false);
  }

  // ---- dialogs -------------------------------------------------------------------------------------------
  const askFolder = () => (dialog = { kind: 'folder', value: '' });
  const askRename = (it) => (dialog = { kind: 'rename', item: it, value: it.type === 'file' ? it.name.replace(/\.[^.]+$/, '') : it.name });
  const askDelete = () => (dialog = { kind: 'delete', items: [...selItems] });
  function askTarget(op) {
    open2 = {};
    dialog = { kind: 'target', op, paths: selItems.map((i) => i.path), target: folder };
  }
  function closeDialog() {
    dialog = null;
    focusItem(focusIdx);
  }

  async function submitDialog(e) {
    e.preventDefault();
    const d = dialog;
    d.busy = true;
    d.error = '';
    try {
      if (d.kind === 'folder') {
        await api.createFolder(resource, folder, d.value);
        toast(t('created'));
        refreshKids(folder);
      } else if (d.kind === 'rename') {
        await api.rename(resource, d.item.path, d.value);
        toast(t('renamed'));
        if (d.item.type === 'folder') refreshKids(parentOf(d.item.path));
      } else if (d.kind === 'delete') {
        await api.remove(resource, d.items.map((i) => i.path));
        toast(t('deleted', { n: d.items.length }));
        if (d.items.some((i) => i.type === 'folder')) refreshKids(folder);
      } else if (d.kind === 'target') {
        await transfer(d.op, d.paths, d.target);
      }
      dialog = null;
      load();
      focusItem(0);
    } catch (err) {
      d.error = err.message;
      d.busy = false;
    }
  }

  async function transfer(op, paths, to) {
    const r = await api[op](resource, paths, to);
    toast(t(op === 'move' ? 'moved' : 'copiedItems', { n: (r.moved ?? r.copied).length }));
    refreshKids(folder);
    refreshKids(to);
  }

  /** Focus stays inside an open dialog; Esc closes it; focus returns where it was. */
  function trap(node) {
    const prev = document.activeElement;
    const focusables = () => [...node.querySelectorAll('button, input, select, textarea, [tabindex]:not([tabindex="-1"])')].filter((el) => !el.disabled && el.offsetParent !== null);
    tick().then(() => (node.querySelector('[data-autofocus]') ?? focusables()[0])?.focus());
    function key(e) {
      if (e.key === 'Escape') { e.stopPropagation(); closeDialog(); }
      if (e.key !== 'Tab') return;
      const f = focusables();
      if (!f.length) return;
      if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    }
    node.addEventListener('keydown', key);
    return { destroy() { node.removeEventListener('keydown', key); if (prev instanceof HTMLElement && document.contains(prev)) prev.focus(); } };
  }

  // ---- drag and drop -------------------------------------------------------------------------------------
  const isInternal = (e) => [...(e.dataTransfer?.types ?? [])].includes(DT);
  const hasFiles = (e) => [...(e.dataTransfer?.types ?? [])].includes('Files');

  function dragStart(e, i) {
    if (!can.move) { e.preventDefault(); return; }
    if (!selected.has(items[i].path)) selectOnly(i);
    e.dataTransfer.setData(DT, JSON.stringify({ resource, paths: [...selected] }));
    e.dataTransfer.effectAllowed = 'move';
  }
  async function dropOn(res, path, e) {
    e.preventDefault();
    e.stopPropagation();
    dropping = false;
    dragDepth = 0;
    if (isInternal(e)) {
      const d = JSON.parse(e.dataTransfer.getData(DT) || '{}');
      // Dropping onto itself or its current parent is a no-op.
      const paths = (d.paths ?? []).filter((p) => p !== path && parentOf(p) !== path);
      if (d.resource !== res || !paths.length) return;
      try {
        await transfer('move', paths, path);
        load();
      } catch (err) {
        toastErr(err);
      }
    } else if (hasFiles(e) && res === resource) uploadFiles([...e.dataTransfer.files], path);
  }
  function areaEnter(e) {
    if (!hasFiles(e) || !can.upload) return;
    dragDepth++;
    dropping = true;
  }
  function areaLeave(e) {
    if (!hasFiles(e)) return;
    if (--dragDepth <= 0) { dragDepth = 0; dropping = false; }
  }

  // ---- uploads -------------------------------------------------------------------------------------------
  let pumping = $state(false);
  function uploadFiles(list, target = folder) {
    for (const f of list) {
      const ext = f.name.includes('.') ? f.name.split('.').pop().toLowerCase() : '';
      const error = !types.includes(ext) ? t('typeNotAllowed', { ext: ext || '?' }) : f.size > resCfg.maxBytes ? t('tooBig', { max: fmt(resCfg.maxBytes) }) : '';
      uploads.push({ id: `${Date.now()}-${Math.random()}`, file: f, name: f.name, folder: target, res: resource, progress: 0, status: error ? 'error' : 'wait', error });
    }
    uploadsOpen = true;
    pump();
  }
  async function pump() {
    if (pumping) return;
    pumping = true;
    let u;
    let touched = false;
    while ((u = uploads.find((x) => x.status === 'wait'))) {
      u.status = 'run';
      try {
        await api.upload(u.res, u.folder, u.file, (p) => (u.progress = Math.min(1, p)));
        u.status = 'done';
        u.progress = 1;
        touched ||= u.res === resource && u.folder === folder;
      } catch (e) {
        u.status = 'error';
        u.error = e.message;
      }
    }
    pumping = false;
    const done = uploads.filter((x) => x.status === 'done').length;
    if (done) toast(t('uploadsDone', { n: done }));
    if (touched) load();
  }
  const upDone = $derived(uploads.filter((u) => u.status === 'done' || u.status === 'error').length);
  function clearUploads() {
    uploads = uploads.filter((u) => u.status === 'wait' || u.status === 'run');
    uploadsOpen = uploads.length > 0;
  }

  // ---- toasts & clipboard --------------------------------------------------------------------------------
  function toast(msg, kind = 'ok') {
    const id = Math.random();
    toasts.push({ id, msg, kind });
    setTimeout(() => (toasts = toasts.filter((x) => x.id !== id)), kind === 'err' ? 6000 : 3500);
  }
  const toastErr = (e) => toast(e.message, 'err');
  async function copy(text, msg = t('copied')) {
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      const ta = Object.assign(document.createElement('textarea'), { value: text });
      document.body.append(ta);
      ta.select();
      document.execCommand('copy');
      ta.remove();
    }
    toast(msg);
  }

  const label = (key) => t(key);
  const totalSize = $derived(selItems.reduce((s, i) => s + (i.size ?? 0), 0));
  const hint = $derived(t('uploadHint', { types: types.map((x) => x.toUpperCase()).join(', '), max: fmt(resCfg.maxBytes) }));
</script>

<svelte:window onpointerdown={winDown} onkeydown={(e) => { if (e.key === 'Escape' && drawer) drawer = false; }} />

<div class="af" class:is-picker={cfg.picker}>
  {#if drawer}<div class="af-scrim" onclick={() => (drawer = false)} aria-hidden="true"></div>{/if}
  <aside class="af-side" class:is-open={drawer} aria-label={t('sections')}>
    <div class="af-brand">
      <span class="af-mark" aria-hidden="true"></span>
      <span>ApexFinder</span>
      <button type="button" class="af-btn af-btn-icon af-btn-ghost af-only-mobile" onclick={() => (drawer = false)} aria-label={t('closeMenu')}><Icon name="x" /></button>
    </div>
    <nav class="af-sections">
      {#each cfg.resources as r (r.key)}
        <div class="af-section">
          <button type="button" class="af-section-btn" class:is-active={r.key === resource} aria-current={r.key === resource && !folder ? 'page' : undefined}
            onclick={() => go(r.key, '')}
            ondragover={(e) => { if (canDrop(r.key, e)) e.preventDefault(); }}
            ondrop={(e) => dropOn(r.key, '', e)}>
            <Icon name={RES_ICON[r.key] ?? 'folder'} size={17} />
            <span>{label(r.key)}</span>
          </button>
          {#if r.key === resource && kids[`${r.key}|`]?.length}
            <ul class="af-tree" role="tree" aria-label={label(r.key)}>
              {#each kids[`${r.key}|`] as c (c.path)}
                <Tree {ctx} resource={r.key} path={c.path} name={c.name} hasChildren={c.has_children} />
              {/each}
            </ul>
          {/if}
        </div>
      {/each}
    </nav>
  </aside>

  <main class="af-main">
    <header class="af-top">
      <button type="button" class="af-btn af-btn-icon af-btn-ghost af-only-mobile" onclick={() => (drawer = true)} aria-label={t('openMenu')}><Icon name="menu" /></button>
      <nav class="af-crumbs" aria-label={t('location')}>
        <ol>
          <li>
            <button type="button" class="af-crumb" aria-current={!folder ? 'page' : undefined} onclick={() => go(resource, '')}
              ondragover={(e) => { if (canDrop(resource, e)) e.preventDefault(); }} ondrop={(e) => dropOn(resource, '', e)}>
              <Icon name={RES_ICON[resource] ?? 'folder'} />{label(resource)}
            </button>
          </li>
          {#each crumbs as c, i (c.path)}
            <li>
              <Icon name="chevron" size={14} class="af-crumb-sep" />
              <button type="button" class="af-crumb" aria-current={i === crumbs.length - 1 ? 'page' : undefined} onclick={() => go(resource, c.path)}
                ondragover={(e) => { if (canDrop(resource, e)) e.preventDefault(); }} ondrop={(e) => dropOn(resource, c.path, e)}>{c.name}</button>
            </li>
          {/each}
        </ol>
      </nav>
      <div class="af-top-actions">
        <button type="button" class="af-btn af-btn-icon af-btn-ghost" onclick={toggleTheme} aria-label={dark ? t('themeLight') : t('themeDark')} title={dark ? t('themeLight') : t('themeDark')}>
          <Icon name={dark ? 'sun' : 'moon'} />
        </button>
        {#if can.create_folder}
          <button type="button" class="af-btn" onclick={askFolder}><Icon name="folderPlus" /><span class="af-hide-sm">{t('newFolder')}</span></button>
        {/if}
        {#if can.upload}
          <button type="button" class="af-btn af-btn-primary" onclick={() => fileInput.click()}><Icon name="upload" /><span class="af-hide-sm">{t('upload')}</span></button>
        {/if}
        <input bind:this={fileInput} type="file" multiple hidden accept={types.map((x) => '.' + x).join(',')}
          onchange={(e) => { uploadFiles([...e.currentTarget.files]); e.currentTarget.value = ''; }} />
      </div>
    </header>

    <div class="af-tools">
      <label class="af-search">
        <Icon name="search" />
        <input type="search" placeholder={t('search')} aria-label={t('search')} value={qInput} oninput={(e) => onSearch(e.currentTarget.value)} />
        {#if qInput}<button type="button" class="af-btn af-btn-icon af-btn-ghost af-btn-xs" onclick={() => onSearch('')} aria-label={t('clearSearch')}><Icon name="x" size={14} /></button>{/if}
      </label>
      <div class="af-tools-right">
        <select class="af-select" aria-label={t('sort')} value={sort} onchange={(e) => setSort(e.currentTarget.value)}>
          <option value="date">{t('sortDate')}</option>
          <option value="name">{t('sortName')}</option>
          <option value="size">{t('sortSize')}</option>
        </select>
        <button type="button" class="af-btn af-btn-icon" onclick={() => setSort(sort, order === 'asc' ? 'desc' : 'asc')}
          aria-label={order === 'asc' ? t('asc') : t('desc')} title={order === 'asc' ? t('asc') : t('desc')}>
          <Icon name={order === 'asc' ? 'sortAsc' : 'sortDesc'} />
        </button>
        <div class="af-seg" role="group" aria-label={t('grid') + ' / ' + t('list')}>
          <button type="button" class:is-on={view === 'grid'} aria-pressed={view === 'grid'} onclick={() => setView('grid')} aria-label={t('grid')} title={t('grid')}><Icon name="grid" /></button>
          <button type="button" class:is-on={view === 'list'} aria-pressed={view === 'list'} onclick={() => setView('list')} aria-label={t('list')} title={t('list')}><Icon name="list" /></button>
        </div>
      </div>
    </div>

    {#if selected.size > 0}
      <div class="af-selbar" role="toolbar" aria-label={t('selectedN', { n: selected.size })}>
        <span class="af-selbar-count">{t('selectedN', { n: selected.size })}</span>
        <button type="button" class="af-link" onclick={() => selected.clear()}>{t('clearSelection')}</button>
        <span class="af-spacer"></span>
        {#if can.move}<button type="button" class="af-btn af-btn-sm af-btn-ghost" onclick={() => askTarget('move')}><Icon name="move" />{t('moveTo')}</button>{/if}
        {#if can.copy}<button type="button" class="af-btn af-btn-sm af-btn-ghost" onclick={() => askTarget('copy')}><Icon name="copy" />{t('copyTo')}</button>{/if}
        {#if can.delete}<button type="button" class="af-btn af-btn-sm af-btn-ghost af-danger" onclick={askDelete}><Icon name="trash" />{t('delete')}</button>{/if}
      </div>
    {/if}

    <section class="af-content" aria-label={t('title')} class:is-dropping={dropping}
      ondragenter={areaEnter} ondragleave={areaLeave}
      ondragover={(e) => { if (hasFiles(e) && can.upload) e.preventDefault(); }}
      ondrop={(e) => { if (hasFiles(e)) dropOn(resource, folder, e); }}
      oncontextmenu={(e) => { if (e.target === e.currentTarget || e.target.classList.contains('af-items')) { e.preventDefault(); openMenu(e.clientX, e.clientY, null); } }}>
      {#if q}<p class="af-searchnote">{t('searchIn', { folder: folder || label(resource) })}{meta ? ` · ${meta.total}` : ''}</p>{/if}

      {#if loading}
        <div class="af-items af-{view}" aria-busy="true">
          {#each Array(12) as _, i (i)}<div class="af-item af-skel-item"><div class="af-skeleton af-thumb"></div><div class="af-skeleton af-skel-line"></div></div>{/each}
        </div>
      {:else if loadError}
        <div class="af-empty" role="alert">
          <Icon name="alert" size={28} />
          <p class="af-empty-title">{t('loadError')}</p>
          <p class="af-muted">{loadError}</p>
          <button type="button" class="af-btn" onclick={() => load()}>{t('retry')}</button>
        </div>
      {:else if !items.length}
        <div class="af-empty">
          <div class="af-empty-icon"><Icon name={q ? 'search' : RES_ICON[resource] ?? 'folder'} size={26} /></div>
          <p class="af-empty-title">{q ? t('noResults', { q }) : t('emptyFolder')}</p>
          {#if !q && can.upload}
            <p class="af-muted">{t('emptyFolderHint')}</p>
            <button type="button" class="af-btn af-btn-primary" onclick={() => fileInput.click()}><Icon name="upload" />{t('upload')}</button>
          {/if}
        </div>
      {:else}
        {#if view === 'list'}
          <div class="af-list-head" aria-hidden="true"><span>{t('sortName')}</span><span>{t('size')}</span><span>{t('modified')}</span></div>
        {/if}
        <div bind:this={gridEl} class="af-items af-{view}" role="listbox" tabindex="-1" aria-multiselectable="true" aria-label={folder || label(resource)} onkeydown={onGridKey}>
          {#each items as item, i (item.path)}
            {@const sel = selected.has(item.path)}
            <!-- svelte-ignore a11y_click_events_have_key_events (keys handled by the listbox) -->
            <div id="af-item-{i}" class="af-item" class:is-folder={item.type === 'folder'} class:is-selected={sel}
              role="option" aria-selected={sel} tabindex={i === focusIdx ? 0 : -1} title={item.name}
              draggable={can.move ? 'true' : 'false'}
              ondragstart={(e) => dragStart(e, i)}
              ondragover={item.type === 'folder' ? (e) => { if (canDrop(resource, e) && !selected.has(item.path)) { e.preventDefault(); e.currentTarget.classList.add('is-over'); } } : undefined}
              ondragleave={(e) => e.currentTarget.classList.remove('is-over')}
              ondrop={item.type === 'folder' ? (e) => { e.currentTarget.classList.remove('is-over'); dropOn(resource, item.path, e); } : undefined}
              onclick={(e) => clickItem(e, i)}
              ondblclick={() => activate(item)}
              oncontextmenu={(e) => { e.preventDefault(); openMenu(e.clientX, e.clientY, i); }}>
              <div class="af-thumb">
                {#if item.type === 'folder'}
                  <Icon name="folder" size={view === 'grid' ? 44 : 18} class="af-folder-icon" />
                {:else if item.image}
                  <img src={api.thumbUrl(resource, item)} alt="" loading="lazy" draggable="false" />
                {:else}
                  <Icon name={isVideo(item) ? 'video' : 'doc'} size={view === 'grid' ? 34 : 18} />
                  {#if view === 'grid'}<span class="af-ext">{item.ext}</span>{/if}
                {/if}
                {#if sel && view === 'grid'}<span class="af-check" aria-hidden="true"><Icon name="check" size={12} /></span>{/if}
              </div>
              <div class="af-meta">
                <span class="af-name">{item.name}</span>
                {#if view === 'grid'}
                  <span class="af-sub">{item.type === 'folder' ? t('folder') : q && item.folder ? item.folder : item.width ? `${item.width} × ${item.height}` : fmt(item.size)}</span>
                {/if}
              </div>
              {#if view === 'list'}
                <span class="af-col">{item.type === 'file' ? fmt(item.size) : '—'}</span>
                <span class="af-col">{date(item.modified_at)}</span>
              {/if}
            </div>
          {/each}
        </div>
        {#if meta && meta.page < meta.last_page}
          <div bind:this={sentinel} class="af-more">
            <button type="button" class="af-btn" disabled={loadingMore} onclick={() => load(true)}>{t('loadMore')}</button>
          </div>
        {/if}
      {/if}

      {#if dropping}
        <div class="af-dropzone" aria-hidden="true">
          <Icon name="upload" size={28} />
          <p>{t('dropHere', { folder: folder || label(resource) })}</p>
          <p class="af-muted">{hint}</p>
        </div>
      {/if}
    </section>

    <footer class="af-status">
      {#if cfg.picker}
        <span class="af-muted af-hide-sm">{t('pickHint')}</span>
        <span class="af-spacer"></span>
        <button type="button" class="af-btn" onclick={() => window.close()}>{t('cancel')}</button>
        <button type="button" class="af-btn af-btn-primary" disabled={!pickable.length} onclick={() => choose()}>
          <Icon name="check" />{t('chooseN', { n: cfg.multiple ? pickable.length : Math.min(1, pickable.length) })}
        </button>
      {:else}
        <span class="af-muted">{meta ? t('counts', { folders: folders.length, files: meta.total }) : ''}</span>
        <span class="af-spacer"></span>
        {#if can.upload}<span class="af-muted af-hide-sm af-ellipsis">{hint}</span>{/if}
      {/if}
    </footer>
  </main>

  <aside class="af-preview" class:is-sheet={one && !sheetHidden} aria-label={t('info')}>
    {#if one}
      <div class="af-preview-head">
        <h2 class="af-preview-title">{t('info')}</h2>
        <button type="button" class="af-btn af-btn-icon af-btn-ghost af-only-mobile" onclick={() => (sheetHidden = true)} aria-label={t('close')}><Icon name="x" /></button>
      </div>
      <div class="af-preview-media" class:is-checker={one.image}>
        {#if one.type === 'folder'}
          <Icon name="folder" size={64} class="af-folder-icon" />
        {:else if one.image}
          <img src={api.thumbUrl(resource, one, 'm')} alt={one.name} />
        {:else if isVideo(one)}
          <!-- svelte-ignore a11y_media_has_caption -->
          <video src={one.url} controls preload="metadata"></video>
        {:else}
          <Icon name="doc" size={56} /><span class="af-ext">{one.ext}</span>
        {/if}
      </div>
      <p class="af-preview-name">{one.name}</p>
      <dl class="af-props">
        <dt>{t('type')}</dt><dd>{one.type === 'folder' ? t('folder') : one.ext.toUpperCase()}</dd>
        {#if one.type === 'file'}<dt>{t('size')}</dt><dd>{fmt(one.size)}</dd>{/if}
        {#if one.width}<dt>{t('dimensions')}</dt><dd>{one.width} × {one.height} px</dd>{/if}
        <dt>{t('modified')}</dt><dd>{date(one.modified_at)}</dd>
        <dt>{t('location')}</dt><dd class="af-break">{label(resource)}{one.path.includes('/') ? ' / ' + parentOf(one.path).replaceAll('/', ' / ') : ''}</dd>
      </dl>
      {#if one.type === 'file'}
        <div class="af-urlbox">
          <input class="af-input" readonly value={one.url} aria-label="URL" onfocus={(e) => e.currentTarget.select()} />
          <button type="button" class="af-btn af-btn-icon" onclick={() => copy(one.url)} aria-label={t('copyUrl')} title={t('copyUrl')}><Icon name="link" /></button>
        </div>
        <div class="af-preview-actions">
          {#if cfg.picker}<button type="button" class="af-btn af-btn-primary" onclick={() => choose([one])}><Icon name="check" />{t('choose')}</button>{/if}
          {#if one.image && can.edit}<button type="button" class="af-btn" onclick={() => (dialog = { kind: 'editor', file: one })}><Icon name="crop" />{t('edit')}</button>{/if}
          <a class="af-btn" href={one.url} target="_blank" rel="noopener"><Icon name="external" />{t('openNew')}</a>
        </div>
      {:else}
        <div class="af-preview-actions"><button type="button" class="af-btn" onclick={() => go(resource, one.path)}><Icon name="folder" />{t('open')}</button></div>
      {/if}
    {:else if selItems.length > 1}
      <div class="af-preview-empty">
        <Icon name="copy" size={28} />
        <p>{t('multiSelected', { n: selItems.length, size: fmt(totalSize) })}</p>
      </div>
    {:else}
      <div class="af-preview-empty">
        <Icon name="info" size={28} />
        <p>{t('nothingSelected')}</p>
      </div>
    {/if}
  </aside>
</div>

{#if menu}
  <div bind:this={menuEl} class="af-menu" role="menu" tabindex="-1" style:left="{menu.x}px" style:top="{menu.y}px" onkeydown={menuKey}>
    {#each menu.list as [key, icon, run, danger] (key)}
      <button type="button" role="menuitem" class:af-danger={danger} onclick={() => { closeMenu(false); run(); }}>
        <Icon name={icon} />{t(key)}
      </button>
    {/each}
  </div>
{/if}

{#if dialog}
  <div class="af-backdrop" onpointerdown={closeDialog} aria-hidden="true"></div>
  <div class="af-dialog" class:is-wide={dialog.kind === 'editor'} role="dialog" aria-modal="true" aria-labelledby="af-dialog-title" use:trap>
    {#if dialog.kind === 'editor'}
      <Editor file={dialog.file} {api} {resource} {t} onClose={closeDialog}
        onDone={(f) => { dialog = null; toast(t('saved')); load(); }} />
    {:else}
      <form onsubmit={submitDialog}>
        <div class="af-dialog-head">
          <h2 id="af-dialog-title">
            {#if dialog.kind === 'folder'}{t('newFolderTitle')}
            {:else if dialog.kind === 'rename'}{t('renameTitle')}
            {:else if dialog.kind === 'delete'}{t('deleteTitle', { n: dialog.items.length })}
            {:else}{t(dialog.op === 'move' ? 'moveTitle' : 'copyTitle', { n: dialog.paths.length })}{/if}
          </h2>
          <button type="button" class="af-btn af-btn-icon af-btn-ghost" onclick={closeDialog} aria-label={t('close')}><Icon name="x" /></button>
        </div>
        <div class="af-dialog-body">
          {#if dialog.kind === 'folder' || dialog.kind === 'rename'}
            <label class="af-field">
              <span class="af-label">{dialog.kind === 'folder' ? t('folderName') : t('newName')}</span>
              <input class="af-input" data-autofocus required maxlength="120" bind:value={dialog.value} />
            </label>
            <p class="af-hint">{t('nameHint')}</p>
          {:else if dialog.kind === 'delete'}
            <p>{t('deleteBody')}</p>
            {#if dialog.items.some((i) => i.type === 'folder')}<p class="af-warn">{t('deleteFolderNote')}</p>{/if}
            <ul class="af-dellist">
              {#each dialog.items.slice(0, 6) as it (it.path)}<li><Icon name={it.type === 'folder' ? 'folder' : 'file'} size={14} />{it.path}</li>{/each}
              {#if dialog.items.length > 6}<li class="af-muted">+{dialog.items.length - 6}</li>{/if}
            </ul>
          {:else}
            <div class="af-target">
              <button type="button" class="af-section-btn" class:is-active={dialog.target === ''} onclick={() => (dialog.target = '')}>
                <Icon name={RES_ICON[resource] ?? 'folder'} />{label(resource)}
              </button>
              {#if kids[`${resource}|`]?.length}
                <ul class="af-tree" role="tree" aria-label={label(resource)}>
                  {#each kids[`${resource}|`] as c (c.path)}
                    <Tree ctx={ctx2} {resource} path={c.path} name={c.name} hasChildren={c.has_children} />
                  {/each}
                </ul>
              {/if}
            </div>
            <p class="af-hint">{t('target', { folder: dialog.target || label(resource) })}</p>
          {/if}
          {#if dialog.error}<p class="af-error" role="alert">{dialog.error}</p>{/if}
        </div>
        <div class="af-dialog-foot">
          <button type="button" class="af-btn" onclick={closeDialog}>{t('cancel')}</button>
          <button type="submit" class="af-btn {dialog.kind === 'delete' ? 'af-btn-danger' : 'af-btn-primary'}" disabled={dialog.busy} data-autofocus={dialog.kind === 'delete' || dialog.kind === 'target' ? true : undefined}>
            {#if dialog.kind === 'folder'}{t('create')}
            {:else if dialog.kind === 'rename'}{t('save')}
            {:else if dialog.kind === 'delete'}{t('delete')}
            {:else}{t(dialog.op === 'move' ? 'moveHere' : 'copyHere')}{/if}
          </button>
        </div>
      </form>
    {/if}
  </div>
{/if}

{#if uploadsOpen && uploads.length}
  <div class="af-uploads" role="region" aria-label={t('uploadsTitle')}>
    <div class="af-uploads-head">
      <strong>{pumping || upDone < uploads.length ? t('uploading', { done: upDone, total: uploads.length }) : t('uploadsTitle')}</strong>
      <button type="button" class="af-btn af-btn-icon af-btn-ghost af-btn-xs" onclick={clearUploads} aria-label={t('close')}><Icon name="x" size={14} /></button>
    </div>
    <ul>
      {#each uploads as u (u.id)}
        <li class="af-up is-{u.status}">
          <div class="af-up-row">
            <span class="af-name">{u.name}</span>
            <span class="af-up-state">
              {#if u.status === 'done'}<Icon name="check" size={14} />{:else if u.status === 'error'}{t('failed')}{:else if u.status === 'wait'}{t('waiting')}{:else}{Math.round(u.progress * 100)}%{/if}
            </span>
          </div>
          {#if u.status === 'error'}<p class="af-up-error">{u.error}</p>
          {:else}<div class="af-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={Math.round(u.progress * 100)}><span style:width="{u.progress * 100}%"></span></div>{/if}
        </li>
      {/each}
    </ul>
  </div>
{/if}

<div class="af-toasts" role="status" aria-live="polite">
  {#each toasts as x (x.id)}
    <div class="af-toast is-{x.kind}"><Icon name={x.kind === 'err' ? 'alert' : 'check'} />{x.msg}</div>
  {/each}
</div>
