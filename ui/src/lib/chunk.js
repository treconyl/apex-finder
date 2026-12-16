/** Byte ranges [start, end) for a chunked upload; an empty file still sends one (empty) chunk. */
export function chunkPlan(size, chunkBytes) {
  const step = Math.max(1, chunkBytes);
  const total = Math.max(1, Math.ceil(size / step));
  return Array.from({ length: total }, (_, i) => [i * step, Math.min(size, (i + 1) * step)]);
}

export function uploadId() {
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}
