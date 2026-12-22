import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin/empresas");

export default function AdminEmpresasLayout({ children }: LayoutProps<"/admin/empresas">) {
  return children;
}
