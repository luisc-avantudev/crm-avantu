import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/integraciones");

export default function IntegracionesLayout({ children }: LayoutProps<"/integraciones">) {
  return children;
}
