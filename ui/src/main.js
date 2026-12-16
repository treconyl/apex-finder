import { mount } from 'svelte';
import App from './App.svelte';
import './app.css';

const target = document.getElementById('apexfinder');
const el = document.getElementById('apexfinder-config');
if (target && el) {
  const cfg = { chunkBytes: 5 * 1024 * 1024, locale: 'vi', picker: false, multiple: false, ...JSON.parse(el.textContent) };
  cfg.resource ??= cfg.resources[0]?.key;
  mount(App, { target, props: { cfg } });
}
