import type { Metadata } from "next";

import { CustomDomainGate } from "@/components/CustomDomainGate";
import { Toaster } from "@/components/ui/feedback";

import { TITLE_TEMPLATE } from "@/lib/pageTitle";
import { PRODUCT_NAME } from "@/lib/product";

import "./globals.css";

export const metadata: Metadata = {
  title: { default: PRODUCT_NAME, template: TITLE_TEMPLATE },
  description: `${PRODUCT_NAME}: CRM multi-tenant B2B + B2C`,
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="es">
      <body>
        <CustomDomainGate>{children}</CustomDomainGate>
        <Toaster />
      </body>
    </html>
  );
}
