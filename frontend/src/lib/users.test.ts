import { describe, expect, it } from "vitest";

import { assignableRoles, canManageMember } from "./users";

const owner = { roles: ["owner"], superadmin: false };
const admin = { roles: ["admin"], superadmin: false };
const support = { roles: [], superadmin: true };

describe("canManageMember", () => {
  it("lets only owners and support manage an owner", () => {
    expect(canManageMember(owner, { roles: ["owner"] })).toBe(true);
    expect(canManageMember(support, { roles: ["owner"] })).toBe(true);
    expect(canManageMember(admin, { roles: ["owner"] })).toBe(false);
  });

  it("lets an administrator manage everyone else", () => {
    expect(canManageMember(admin, { roles: ["member"] })).toBe(true);
    expect(canManageMember(admin, {})).toBe(true);
  });
});

describe("assignableRoles", () => {
  it("offers the owner role only to owners and support", () => {
    const roles = ["admin", "member", "owner"];
    expect(assignableRoles(admin, roles)).toEqual(["admin", "member"]);
    expect(assignableRoles(owner, roles)).toEqual(roles);
    expect(assignableRoles(support, roles)).toEqual(roles);
  });
});
