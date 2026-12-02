"use client";

import { TwoFactorSettings } from "@/components/TwoFactorSettings";
import { useTenantSession } from "@/components/session";
import { PageHeader } from "@/components/ui/PageHeader";

export default function SecurityPage() {
  const { me, reload } = useTenantSession();

  return (
    <>
      <PageHeader title="Mi seguridad" description={me.email} />
      <TwoFactorSettings enabled={me.two_factor_enabled} onChange={reload} />
    </>
  );
}
