import type { Metadata } from "next";

import { Toaster } from "@/components/ui/feedback";

import "./globals.css";

export const metadata: Metadata = {
  title: "CRM",
  description: "CRM multi-tenant B2B + B2C",
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="es">
      <body>
        {children}
        <Toaster />
      </body>
    </html>
  );
}
