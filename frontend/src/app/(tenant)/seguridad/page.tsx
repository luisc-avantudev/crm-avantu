"use client";

import { TwoFactorSettings } from "@/components/TwoFactorSettings";
import { useTenantSession } from "@/components/session";

export default function SecurityPage() {
  const { me, reload } = useTenantSession();

  return (
    <>
      <h1>Mi seguridad</h1>
      <TwoFactorSettings enabled={me.two_factor_enabled} onChange={reload} />
    </>
  );
}
