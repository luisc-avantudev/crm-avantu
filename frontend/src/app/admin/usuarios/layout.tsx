import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin/usuarios");

export default function AdminUsuariosLayout({ children }: LayoutProps<"/admin/usuarios">) {
  return children;
}
