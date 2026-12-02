import { TenantShell } from "@/components/TenantShell";

export default function TenantLayout({ children }: LayoutProps<"/">) {
  return <TenantShell>{children}</TenantShell>;
}
