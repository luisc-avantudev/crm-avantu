"use client";

import { useAdminSession } from "@/components/admin/data";
import { PasswordSettings } from "@/components/PasswordSettings";
import { TwoFactorSettings } from "@/components/TwoFactorSettings";
import { PageHeader } from "@/components/ui/PageHeader";

export default function AdminSecurityPage() {
  const { me, reload } = useAdminSession();

  return (
    <div className="space-y-6">
      <PageHeader title="Mi seguridad" description={me.email} />
      <TwoFactorSettings enabled={me.two_factor_enabled} onChange={reload} />
      <PasswordSettings />
    </div>
  );
}
