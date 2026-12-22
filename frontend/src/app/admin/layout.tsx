import { AdminShell } from "@/components/AdminShell";
import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin");

export default function AdminLayout({ children }: LayoutProps<"/admin">) {
  return <AdminShell>{children}</AdminShell>;
}
