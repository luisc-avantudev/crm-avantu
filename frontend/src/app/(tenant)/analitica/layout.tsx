import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/analitica");

export default function AnaliticaLayout({ children }: LayoutProps<"/analitica">) {
  return children;
}
