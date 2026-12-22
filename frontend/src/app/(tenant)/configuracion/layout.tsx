import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/configuracion");

export default function ConfiguracionLayout({ children }: LayoutProps<"/configuracion">) {
  return children;
}
