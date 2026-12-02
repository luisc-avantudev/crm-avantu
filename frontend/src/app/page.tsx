import { headers } from "next/headers";

import { tenantSlugFromHost } from "@/lib/tenant";

import styles from "./page.module.css";

export default async function Home() {
  const host = (await headers()).get("host");
  const rootDomain = process.env.NEXT_PUBLIC_ROOT_DOMAIN ?? "localhost";
  const tenant = tenantSlugFromHost(host, rootDomain);

  return (
    <main className={styles.main}>
      <h1>CRM</h1>
      <p>{tenant ? `Empresa: ${tenant}` : "Abre el CRM desde el subdominio de tu empresa."}</p>
    </main>
  );
}
