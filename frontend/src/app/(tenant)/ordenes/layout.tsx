import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/ordenes");

export default function OrdenesLayout({ children }: LayoutProps<"/ordenes">) {
  return children;
}
