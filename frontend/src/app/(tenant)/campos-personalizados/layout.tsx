import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/campos-personalizados");

export default function CamposPersonalizadosLayout({ children }: LayoutProps<"/campos-personalizados">) {
  return children;
}
