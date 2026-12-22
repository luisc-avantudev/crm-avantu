import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/seguridad");

export default function SeguridadLayout({ children }: LayoutProps<"/seguridad">) {
  return children;
}
