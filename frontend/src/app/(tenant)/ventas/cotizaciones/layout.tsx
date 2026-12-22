import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/ventas/cotizaciones");

export default function VentasCotizacionesLayout({ children }: LayoutProps<"/ventas/cotizaciones">) {
  return children;
}
