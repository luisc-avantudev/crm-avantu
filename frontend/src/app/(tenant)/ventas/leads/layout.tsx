import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/ventas/leads");

export default function VentasLeadsLayout({ children }: LayoutProps<"/ventas/leads">) {
  return children;
}
