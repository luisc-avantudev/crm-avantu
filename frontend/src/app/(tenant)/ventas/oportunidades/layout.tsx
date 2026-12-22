import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/ventas/oportunidades");

export default function VentasOportunidadesLayout({ children }: LayoutProps<"/ventas/oportunidades">) {
  return children;
}
