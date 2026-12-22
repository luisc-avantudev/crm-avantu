import { TenantShell } from "@/components/TenantShell";
import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/");

export default function TenantLayout({ children }: LayoutProps<"/">) {
  return <TenantShell>{children}</TenantShell>;
}
