/** Segment key from its name: lowercase, no accents, starting with a letter (backend rule). */
export function segmentKey(name: string): string {
  const slug = name
    .toLocaleLowerCase()
    .normalize("NFD")
    .replace(/[̀-ͯ]/g, "")
    .replace(/[^a-z0-9]+/g, "-")
    .slice(0, 70)
    .replace(/^-+|-+$/g, "");
  return /^[a-z]/.test(slug) ? slug : `segmento-${slug || Date.now()}`;
}
