import { redirect } from "next/navigation";

/** The B2B sales module starts at the opportunities board. */
export default function Page() {
  redirect("/ventas/oportunidades");
}
