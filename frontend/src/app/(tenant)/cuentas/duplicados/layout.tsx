import type { Metadata } from "next";
import type { ReactNode } from "react";

export const metadata: Metadata = { title: "Clientes duplicados" };

export default function DuplicadosLayout({ children }: { children: ReactNode }) {
  return children;
}
