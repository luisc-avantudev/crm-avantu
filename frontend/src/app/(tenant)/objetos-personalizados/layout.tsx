import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/objetos-personalizados");

export default function ObjetosPersonalizadosLayout({ children }: LayoutProps<"/objetos-personalizados">) {
  return children;
}
