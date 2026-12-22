import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/usuarios");

export default function UsuariosLayout({ children }: LayoutProps<"/usuarios">) {
  return children;
}
