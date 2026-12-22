import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/cuentas");

export default function CuentasLayout({ children }: LayoutProps<"/cuentas">) {
  return children;
}
