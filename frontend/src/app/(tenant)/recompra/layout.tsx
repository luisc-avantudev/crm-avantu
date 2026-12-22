import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/recompra");

export default function RecompraLayout({ children }: LayoutProps<"/recompra">) {
  return children;
}
