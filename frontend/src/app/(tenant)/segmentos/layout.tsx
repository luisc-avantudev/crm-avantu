import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/segmentos");

export default function SegmentosLayout({ children }: LayoutProps<"/segmentos">) {
  return children;
}
