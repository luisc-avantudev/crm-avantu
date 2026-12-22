import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin/planes");

export default function AdminPlanesLayout({ children }: LayoutProps<"/admin/planes">) {
  return children;
}
