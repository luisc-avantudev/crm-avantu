import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/auditoria");

export default function AuditoriaLayout({ children }: LayoutProps<"/auditoria">) {
  return children;
}
