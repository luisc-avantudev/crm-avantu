import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/bandeja-comercial");

export default function BandejaComercialLayout({ children }: LayoutProps<"/bandeja-comercial">) {
  return children;
}
