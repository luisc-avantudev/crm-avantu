/** An entry of a `Select`: the submitted value, what the user reads and an optional hint on the right. */
export type Option = { value: string; label: string; hint?: string };

function normalize(text: string): string {
  return text
    .normalize("NFD")
    .replace(/[̀-ͯ]/g, "")
    .replace(/[_/·().,-]/g, " ")
    .toLowerCase();
}

/**
 * Options whose label, value or hint contain every word of `query`
 * (accents, case and punctuation ignored). An empty query keeps them all.
 */
export function filterOptions(options: Option[], query: string): Option[] {
  const words = normalize(query).split(/\s+/).filter(Boolean);
  if (words.length === 0) return options;
  return options.filter((option) => {
    const text = normalize(`${option.label} ${option.value} ${option.hint ?? ""}`);
    return words.every((word) => text.includes(word));
  });
}

/**
 * The options plus `current` when it isn't one of them, so a value saved
 * before the list existed still shows instead of silently changing.
 */
export function withCurrent(options: Option[], current: string | undefined): Option[] {
  if (!current || options.some((option) => option.value === current)) return options;
  return [{ value: current, label: current }, ...options];
}
