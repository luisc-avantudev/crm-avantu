import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin/facturacion");

export default function AdminFacturacionLayout({ children }: LayoutProps<"/admin/facturacion">) {
  return children;
}
