import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/puntos");

export default function FormulariosLayout({ children }: LayoutProps<"/puntos">) {
  return children;
}
