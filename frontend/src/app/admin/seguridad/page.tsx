"use client";

import { useAdminSession } from "@/components/admin/data";
import { TwoFactorSettings } from "@/components/TwoFactorSettings";
import { PageHeader } from "@/components/ui/PageHeader";

export default function AdminSecurityPage() {
  const { me, reload } = useAdminSession();

  return (
    <>
      <PageHeader title="Mi seguridad" description={me.email} />
      <TwoFactorSettings enabled={me.two_factor_enabled} onChange={reload} />
    </>
  );
}
