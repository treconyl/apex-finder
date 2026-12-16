import vi from '../locales/vi.json';
import en from '../locales/en.json';

/** t('key', {var}) with {var} placeholders; falls back to the key so a missing string is visible, not blank. */
export function makeT(locale) {
  const dict = locale === 'en' ? en : vi;
  return (key, vars = {}) => (dict[key] ?? key).replace(/\{(\w+)\}/g, (_, k) => vars[k] ?? '');
}

export function formatBytes(n, locale) {
  if (n == null) return '';
  const units = ['B', 'KB', 'MB', 'GB'];
  let i = 0;
  while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
  return `${n.toLocaleString(locale === 'en' ? 'en' : 'vi', { maximumFractionDigits: i ? 1 : 0 })} ${units[i]}`;
}

export function formatDate(iso, locale) {
  return new Date(iso).toLocaleString(locale === 'en' ? 'en-GB' : 'vi-VN', { dateStyle: 'medium', timeStyle: 'short' });
}
