import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/suscripcion");

export default function SuscripcionLayout({ children }: LayoutProps<"/suscripcion">) {
  return children;
}
