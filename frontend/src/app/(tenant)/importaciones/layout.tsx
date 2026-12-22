import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/importaciones");

export default function ImportacionesLayout({ children }: LayoutProps<"/importaciones">) {
  return children;
}
