import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/formularios");

export default function FormulariosLayout({ children }: LayoutProps<"/formularios">) {
  return children;
}
