import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/catalogo");

export default function CatalogoLayout({ children }: LayoutProps<"/catalogo">) {
  return children;
}
