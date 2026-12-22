import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/primeros-pasos");

export default function PrimerosPasosLayout({ children }: LayoutProps<"/primeros-pasos">) {
  return children;
}
