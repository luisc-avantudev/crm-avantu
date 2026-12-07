/** Shapes of the B2B sales API (phase 8), as the screens use them. */
export type Named = { id: number; name: string };

export type Stage = { id: number; name: string; kind: "open" | "won" | "lost"; probability: number; position: number };
export type Pipeline = { id: number; name: string; is_default: boolean; stages: Stage[] };

export type Opportunity = {
  id: number;
  name: string;
  account: { id: number; name: string; type: string } | null;
  contact: { id: number; name: string; email: string | null } | null;
  pipeline_id: number;
  stage_id: number;
  stage: { id: number; name: string; kind: string; probability: number } | null;
  owner: Named | null;
  amount: number;
  weighted_amount: number;
  currency: string;
  expected_close_date: string | null;
  status: "open" | "won" | "lost";
  lost_reason: string | null;
  closed_at: string | null;
  source: string;
  lead_id: number | null;
  notes: string | null;
  position: number;
  created_at: string;
  quotes?: { id: number; number: string; status: string; total: number; issued_on: string }[];
};

export type Lead = {
  id: number;
  source: string;
  source_detail: string | null;
  status: string;
  name: string;
  company: string | null;
  job_title: string | null;
  email: string | null;
  phone: string | null;
  document_type: string | null;
  document_number: string | null;
  estimated_value: number | null;
  notes: string | null;
  owner: Named | null;
  disqualified_reason: string | null;
  account: Named | null;
  opportunity_id: number | null;
  converted_at: string | null;
  created_at: string;
};

export type QuoteItem = {
  id?: number;
  product_id: number | null;
  sku: string | null;
  description: string;
  quantity: number;
  list_price?: number;
  unit_price: number;
  discount_percent: number;
  tax_percent: number;
  total?: number;
};

export type Quote = {
  id: number;
  number: string;
  status: string;
  account: { id: number; name: string; document_number: string | null } | null;
  contact: { id: number; name: string; email: string | null } | null;
  opportunity: Named | null;
  price_list_id: number | null;
  currency: string;
  issued_on: string;
  valid_until: string | null;
  notes: string | null;
  terms: string | null;
  subtotal: number;
  discount_total: number;
  tax_total: number;
  total: number;
  sent_at: string | null;
  sent_to: string | null;
  accepted_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  order_id: number | null;
  erp_reference: string | null;
  created_by: Named | null;
  items?: QuoteItem[];
};

export type SalesSettings = {
  repurchase_opportunities: boolean;
  grace_days: number;
  max_days_overdue: number;
  close_in_days: number;
  quote_prefix: string;
  quote_validity_days: number;
  default_tax_percent: number;
  quote_terms: string | null;
  order_destination: "crm" | "erp";
  lead_form_enabled: boolean;
  lead_form_token: string | null;
  lead_form_url: string;
  erp_orders_supported: boolean;
  credit_supported: boolean;
};

export type Credit = {
  supported: boolean;
  available: boolean;
  message: string | null;
  credit: { limit: number | null; available: number | null; overdue: number | null; term_days: number | null; blocked: boolean; currency: string | null; note: string | null } | null;
};

export type Page<T> = { data: T[]; meta?: { current_page: number; last_page: number; total: number } };
