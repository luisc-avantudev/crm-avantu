export type CatalogVariable = { key: string; alias: string | null };

/**
 * The template text with catalog variables written as campaign columns
 * ({{ contact.first_name }} → {{nombre}}), so the editor shows the names it checks.
 * Variables without a column stay as they are and the form flags them.
 */
export function toCampaignVariables(text: string, catalog: CatalogVariable[]): string {
  const aliases = new Map(catalog.filter((item) => item.alias).map((item) => [item.key, item.alias as string]));
  return text.replace(/{{\s*([a-z0-9_.]+)\s*}}/g, (match, name: string) => {
    const alias = aliases.get(name);
    return alias ? `{{${alias}}}` : match.replace(/\s+/g, "");
  });
}
