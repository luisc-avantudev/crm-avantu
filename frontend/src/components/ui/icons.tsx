import {
  Building2,
  ContactRound,
  Database,
  ChartColumn,
  BriefcaseBusiness,
  House,
  type LucideIcon,
  ScrollText,
  Settings,
  ShieldCheck,
  ShoppingBag,
  Users,
  Upload,
  Box,
  ReceiptText,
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
  accounts: ContactRound,
  objects: Database,
  upload: Upload,
  catalog: Box,
  orders: ReceiptText,
};
