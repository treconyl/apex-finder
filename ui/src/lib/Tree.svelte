<script>
  import Icon from './Icon.svelte';
  import Tree from './Tree.svelte';

  // ctx: { kids, open, isCurrent(res, path), select(res, path), toggle(res, path), drop(res, path, e), canDrop(res) }
  let { ctx, resource, path, name, depth = 1, hasChildren = true } = $props();

  const key = $derived(`${resource}|${path}`);
  const expanded = $derived(!!ctx.open[key]);
  const children = $derived(ctx.kids[key]);
  let over = $state(false);

  function onKey(e) {
    if (e.key === 'ArrowRight' && !expanded && hasChildren) { ctx.toggle(resource, path); e.preventDefault(); }
    else if (e.key === 'ArrowLeft' && expanded) { ctx.toggle(resource, path); e.preventDefault(); }
  }
</script>

<li role="treeitem" aria-level={depth} aria-expanded={hasChildren ? expanded : undefined} aria-selected={ctx.isCurrent(resource, path)}>
  <!-- svelte-ignore a11y_no_static_element_interactions (drop target; "Move to" in the menu is the keyboard path) -->
  <div class="af-node" class:is-current={ctx.isCurrent(resource, path)} class:is-over={over} style="--depth:{depth}"
    ondragover={(e) => { if (ctx.canDrop(resource, e)) { e.preventDefault(); over = true; } }}
    ondragleave={() => (over = false)}
    ondrop={(e) => { over = false; ctx.drop(resource, path, e); }}>
    <button type="button" class="af-twisty" class:is-open={expanded} tabindex="-1" aria-hidden="true"
      style:visibility={hasChildren ? 'visible' : 'hidden'} onclick={() => ctx.toggle(resource, path)}>
      <Icon name="chevron" size={14} />
    </button>
    <button type="button" class="af-node-label" onclick={() => ctx.select(resource, path)} onkeydown={onKey}>
      <Icon name="folder" size={16} />
      <span>{name}</span>
    </button>
  </div>
  {#if expanded && children}
    <ul role="group">
      {#each children as c (c.path)}
        <Tree {ctx} {resource} path={c.path} name={c.name} depth={depth + 1} hasChildren={c.has_children} />
      {/each}
    </ul>
  {/if}
</li>
