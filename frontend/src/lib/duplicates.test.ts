import { describe, expect, it } from "vitest";

import { documentKey, type DuplicateAccount, duplicatesLabel, mergeable } from "./duplicates";

const account = (id: number, type: DuplicateAccount["type"] = "person"): DuplicateAccount => ({
  id,
  type,
  name: `Cuenta ${id}`,
  email: null,
  phone: null,
  document_type: "cc",
  document_number: "1020300",
  orders_count: 0,
  last_order_at: null,
  created_at: "2026-12-01T00:00:00Z",
});

describe("duplicate accounts", () => {
  it("compares documents without punctuation", () => {
    expect(documentKey(" 1.020.300 ")).toBe(documentKey("1020300"));
    expect(documentKey("ab-12")).toBe("AB12");
    expect(documentKey("--")).toBe("");
  });

  it("merges only accounts of the same type into the one that stays", () => {
    const group = { document_number: "1020300", accounts: [account(1), account(2), account(3, "organization")] };
    expect(mergeable(group, 1).map(({ id }) => id)).toEqual([2]);
    expect(mergeable(group, 3)).toEqual([]);
    expect(mergeable(group, 99)).toEqual([]);
  });

  it("counts documents in singular and plural", () => {
    expect(duplicatesLabel(1)).toBe("1 documento está en más de una cuenta.");
    expect(duplicatesLabel(4)).toBe("4 documentos están en más de una cuenta.");
  });
});
