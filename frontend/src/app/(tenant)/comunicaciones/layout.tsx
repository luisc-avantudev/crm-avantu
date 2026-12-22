import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/comunicaciones");

export default function ComunicacionesLayout({ children }: LayoutProps<"/comunicaciones">) {
  return children;
}
