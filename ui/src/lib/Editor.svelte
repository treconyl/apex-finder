<script>
  import Icon from './Icon.svelte';

  let { file, api, resource, t, onDone, onClose } = $props();

  let img = $state(null);
  let canvas = $state();
  let rotate = $state(0); // clockwise degrees, as the API expects
  let crop = $state(null); // {x, y, w, h} in pixels of the rotated image
  let aspect = $state(0); // 0 = free
  let outW = $state(0);
  let outH = $state(0);
  let lock = $state(true);
  let overwrite = $state(false);
  // svelte-ignore state_referenced_locally
  let name = $state(file.name.replace(/\.[^.]+$/, '') + '-edited');
  let saving = $state(false);
  let error = $state('');

  const rotW = $derived(img ? (rotate % 180 ? img.naturalHeight : img.naturalWidth) : 0);
  const rotH = $derived(img ? (rotate % 180 ? img.naturalWidth : img.naturalHeight) : 0);
  const baseW = $derived(Math.round(crop ? crop.w : rotW));
  const baseH = $derived(Math.round(crop ? crop.h : rotH));
  const ASPECTS = [[0, 'cropFree'], [1, '1:1'], [4 / 3, '4:3'], [16 / 9, '16:9']];

  $effect(() => {
    const im = new Image();
    im.onload = () => (img = im);
    im.onerror = () => (error = t('loadError'));
    im.src = `${file.url}${file.url.includes('?') ? '&' : '?'}v=${file.version ?? ''}`;
  });

  // Draw the rotated image at full resolution; CSS scales it to fit.
  $effect(() => {
    if (!img || !canvas) return;
    canvas.width = rotW;
    canvas.height = rotH;
    const c = canvas.getContext('2d');
    c.save();
    c.translate(rotW / 2, rotH / 2);
    c.rotate((rotate * Math.PI) / 180);
    c.drawImage(img, -img.naturalWidth / 2, -img.naturalHeight / 2);
    c.restore();
  });

  // Resize fields follow the crop until the user types their own size.
  $effect(() => { outW = baseW; outH = baseH; });

  function turn(deg) {
    rotate = (rotate + deg + 360) % 360;
    crop = null;
  }

  function point(e) {
    const r = canvas.getBoundingClientRect();
    return { x: Math.min(rotW, Math.max(0, ((e.clientX - r.left) / r.width) * rotW)), y: Math.min(rotH, Math.max(0, ((e.clientY - r.top) / r.height) * rotH)) };
  }

  /** Rectangle from a fixed anchor corner to point p, kept inside the image and to the aspect ratio. */
  function span(a, p) {
    const dx = p.x - a.x, dy = p.y - a.y;
    const maxW = dx >= 0 ? rotW - a.x : a.x, maxH = dy >= 0 ? rotH - a.y : a.y;
    let w = Math.abs(dx), h = aspect ? w / aspect : Math.abs(dy);
    if (aspect) {
      if (w > maxW) { w = maxW; h = w / aspect; }
      if (h > maxH) { h = maxH; w = h * aspect; }
    } else { w = Math.min(w, maxW); h = Math.min(h, maxH); }
    return { x: dx >= 0 ? a.x : a.x - w, y: dy >= 0 ? a.y : a.y - h, w, h };
  }

  let drag = null;
  function down(e) {
    if (!img || e.button !== 0) return;
    const p = point(e);
    const handle = e.target.dataset.handle;
    if (handle && crop) {
      // Anchor at the corner opposite the handle.
      drag = { mode: 'span', a: { x: handle.includes('w') ? crop.x + crop.w : crop.x, y: handle.includes('n') ? crop.y + crop.h : crop.y } };
    } else if (crop && e.target.dataset.rect !== undefined) {
      drag = { mode: 'move', off: { x: p.x - crop.x, y: p.y - crop.y } };
    } else {
      drag = { mode: 'span', a: p };
      crop = { x: p.x, y: p.y, w: 0, h: 0 };
    }
    e.currentTarget.setPointerCapture(e.pointerId);
    e.preventDefault();
  }
  function moveP(e) {
    if (!drag) return;
    const p = point(e);
    if (drag.mode === 'move') crop = { ...crop, x: Math.min(rotW - crop.w, Math.max(0, p.x - drag.off.x)), y: Math.min(rotH - crop.h, Math.max(0, p.y - drag.off.y)) };
    else crop = span(drag.a, p);
  }
  function up() {
    drag = null;
    if (crop && (crop.w < 4 || crop.h < 4)) crop = null;
  }

  function setAspect(r) {
    aspect = r;
    if (!r || !img) return;
    // Largest centred crop of that ratio, or the current crop reshaped from its top-left corner.
    if (crop) crop = span({ x: crop.x, y: crop.y }, { x: crop.x + crop.w, y: crop.y + crop.w / r });
    else {
      const w = Math.min(rotW, rotH * r), h = w / r;
      crop = { x: (rotW - w) / 2, y: (rotH - h) / 2, w, h };
    }
  }

  function setW(v) { outW = Math.max(1, Math.round(+v || 1)); if (lock && baseW) outH = Math.max(1, Math.round((outW * baseH) / baseW)); }
  function setH(v) { outH = Math.max(1, Math.round(+v || 1)); if (lock && baseH) outW = Math.max(1, Math.round((outH * baseW) / baseH)); }

  async function save() {
    saving = true;
    error = '';
    const data = { path: file.path, rotate };
    if (crop) data.crop = { x: Math.round(crop.x), y: Math.round(crop.y), width: Math.max(1, Math.round(crop.w)), height: Math.max(1, Math.round(crop.h)) };
    if (outW !== baseW || outH !== baseH) Object.assign(data, { width: outW, height: outH });
    if (overwrite) data.overwrite = true;
    else data.name = name;
    try {
      onDone(await api.edit(resource, data));
    } catch (e) {
      error = e.message;
    } finally {
      saving = false;
    }
  }

  const pct = (v, of) => `${(v / of) * 100}%`;
</script>

<div class="af-dialog-head">
  <h2 id="af-dialog-title">{t('editorTitle')} <span class="af-muted">· {file.name}</span></h2>
  <button type="button" class="af-btn af-btn-icon af-btn-ghost" onclick={onClose} aria-label={t('close')}><Icon name="x" /></button>
</div>
<div class="af-editor">
  <div class="af-editor-stage">
    {#if img}
      <!-- svelte-ignore a11y_no_static_element_interactions -->
      <div class="af-editor-canvas" onpointerdown={down} onpointermove={moveP} onpointerup={up} onpointercancel={up}>
        <canvas bind:this={canvas}></canvas>
        {#if crop}
          <div class="af-crop-shade"></div>
          <div class="af-crop" data-rect style:left={pct(crop.x, rotW)} style:top={pct(crop.y, rotH)} style:width={pct(crop.w, rotW)} style:height={pct(crop.h, rotH)}>
            {#each ['nw', 'ne', 'sw', 'se'] as h (h)}<span class="af-handle af-handle-{h}" data-handle={h}></span>{/each}
          </div>
        {/if}
      </div>
    {:else if !error}
      <div class="af-skeleton af-editor-skel"></div>
    {/if}
  </div>
  <div class="af-editor-side">
    <div class="af-field">
      <div class="af-row">
        <button type="button" class="af-btn" onclick={() => turn(-90)}><Icon name="rotateL" />{t('rotateLeft')}</button>
        <button type="button" class="af-btn" onclick={() => turn(90)}><Icon name="rotateR" />{t('rotateRight')}</button>
      </div>
    </div>
    <div class="af-field">
      <span class="af-label">{t('crop')}</span>
      <div class="af-seg" role="group" aria-label={t('crop')}>
        {#each ASPECTS as [r, label] (label)}
          <button type="button" class:is-on={aspect === r} aria-pressed={aspect === r} onclick={() => setAspect(r)}>{r ? label : t(label)}</button>
        {/each}
      </div>
      <p class="af-hint">{crop ? `${Math.round(crop.w)} × ${Math.round(crop.h)} px` : t('cropHint')}</p>
      {#if crop}<button type="button" class="af-link" onclick={() => (crop = null)}>{t('cropReset')}</button>{/if}
    </div>
    <div class="af-field">
      <span class="af-label">{t('resize')}</span>
      <div class="af-row af-row-tight">
        <label class="af-mini"><span>{t('width')}</span><input class="af-input" type="number" min="1" value={outW} onchange={(e) => setW(e.currentTarget.value)} /></label>
        <button type="button" class="af-btn af-btn-icon af-btn-ghost" aria-pressed={lock} aria-label={t('lockRatio')} title={t('lockRatio')} onclick={() => (lock = !lock)}><Icon name={lock ? 'lock' : 'unlock'} /></button>
        <label class="af-mini"><span>{t('height')}</span><input class="af-input" type="number" min="1" value={outH} onchange={(e) => setH(e.currentTarget.value)} /></label>
      </div>
    </div>
    <div class="af-field">
      <label class="af-radio"><input type="radio" name="af-save" checked={!overwrite} onchange={() => (overwrite = false)} />{t('saveAsNew')}</label>
      {#if !overwrite}<input class="af-input" aria-label={t('newFileName')} bind:value={name} />{/if}
      <label class="af-radio"><input type="radio" name="af-save" checked={overwrite} onchange={() => (overwrite = true)} />{t('overwrite')}</label>
      {#if overwrite}<p class="af-hint af-warn">{t('overwriteWarn')}</p>{/if}
    </div>
    {#if error}<p class="af-error" role="alert">{error}</p>{/if}
  </div>
</div>
<div class="af-dialog-foot">
  <button type="button" class="af-btn" onclick={onClose}>{t('cancel')}</button>
  <button type="button" class="af-btn af-btn-primary" disabled={!img || saving} onclick={save}>{t('save')}</button>
</div>
