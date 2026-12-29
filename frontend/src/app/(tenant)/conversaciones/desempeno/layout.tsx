import type { Metadata } from "next";

export const metadata: Metadata = { title: "Desempeño del equipo" };

export default function AgentPerformanceLayout({ children }: LayoutProps<"/conversaciones/desempeno">) {
  return children;
}
