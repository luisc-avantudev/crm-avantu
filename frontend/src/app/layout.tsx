import type { Metadata } from "next";

import { Toaster } from "@/components/ui/feedback";

import { PRODUCT_NAME } from "@/lib/product";

import "./globals.css";

export const metadata: Metadata = {
  title: PRODUCT_NAME,
  description: `${PRODUCT_NAME}: CRM multi-tenant B2B + B2C`,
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
