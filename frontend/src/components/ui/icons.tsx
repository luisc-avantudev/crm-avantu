import {
  Building2,
  ChartColumn,
  BriefcaseBusiness,
  House,
  type LucideIcon,
  ScrollText,
  Settings,
  ShieldCheck,
  ShoppingBag,
  Users,
} from "lucide-react";

import type { NavIcon } from "@/lib/navigation";

export const NAV_ICONS: Record<NavIcon, LucideIcon> = {
  home: House,
  users: Users,
  audit: ScrollText,
  settings: Settings,
  retail: ShoppingBag,
  sales: BriefcaseBusiness,
  analytics: ChartColumn,
  security: ShieldCheck,
  companies: Building2,
};
