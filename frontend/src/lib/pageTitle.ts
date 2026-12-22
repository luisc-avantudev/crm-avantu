import type { Metadata } from "next";

import { ADMIN_NAV, TENANT_NAV } from "./navigation";
import { PRODUCT_NAME } from "./product";

/** Puts the screen first, so it stays readable when the browser tab is narrow: "Cuentas · Rayo CRM". */
export const TITLE_TEMPLATE = `%s · ${PRODUCT_NAME}`;

/**
 * Metadata of a menu screen: the browser tab shows the same label as the menu.
 * Screens are client components, which can't export metadata, so each route's layout.tsx does it.
 */
export function moduleMetadata(href: string): Metadata {
  const item = [...TENANT_NAV, ...ADMIN_NAV].find((candidate) => candidate.href === href);
  if (!item) {
    throw new Error(`No menu entry for ${href}`);
  }

  // The template is repeated because a nested title without one drops the parent's for its children.
  return { title: { default: item.label, template: TITLE_TEMPLATE } };
}
