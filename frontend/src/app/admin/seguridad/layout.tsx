import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin/seguridad");

export default function AdminSeguridadLayout({ children }: LayoutProps<"/admin/seguridad">) {
  return children;
}
