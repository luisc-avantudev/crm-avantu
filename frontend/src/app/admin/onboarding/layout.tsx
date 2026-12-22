import { moduleMetadata } from "@/lib/pageTitle";

export const metadata = moduleMetadata("/admin/onboarding");

export default function AdminOnboardingLayout({ children }: LayoutProps<"/admin/onboarding">) {
  return children;
}
