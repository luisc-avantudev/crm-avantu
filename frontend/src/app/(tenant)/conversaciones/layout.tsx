import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/conversaciones");

export default function ConversacionesLayout({ children }: LayoutProps<"/conversaciones">) {
  return children;
}
