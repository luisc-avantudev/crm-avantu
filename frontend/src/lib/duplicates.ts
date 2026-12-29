/** Accounts that share a document number: shapes of the API and small rules shared by the screens. */
export type DuplicateAccount = {
  id: number;
  type: "person" | "organization";
  name: string;
  email: string | null;
  phone: string | null;
  document_type: string | null;
  document_number: string | null;
  orders_count: number;
  last_order_at: string | null;
  created_at: string;
};

export type DuplicateGroup = { document_number: string; accounts: DuplicateAccount[] };

export type DuplicatePage = {
  data: DuplicateGroup[];
  meta: { total: number; per_page: number; current_page: number; last_page: number };
};

/** Same rule as the server: "1.020.300" and "1020300" are the same document. */
export function documentKey(document: string): string {
  return document.toUpperCase().replace(/[^A-Z0-9]/g, "");
}

/** The accounts that would be merged into `keepId`. A person and a company cannot be merged. */
export function mergeable(group: DuplicateGroup, keepId: number): DuplicateAccount[] {
  const keep = group.accounts.find((account) => account.id === keepId);
  return keep ? group.accounts.filter((account) => account.id !== keepId && account.type === keep.type) : [];
}

export function duplicatesLabel(total: number): string {
  return total === 1 ? "1 documento está en más de una cuenta." : `${total} documentos están en más de una cuenta.`;
}
