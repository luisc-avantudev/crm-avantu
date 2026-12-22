import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/ventas/reportes");

export default function VentasReportesLayout({ children }: LayoutProps<"/ventas/reportes">) {
  return children;
}
