import axios from "axios";
export const api = axios.create({
  baseURL: "/api/v1",
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: "application/json" },
});
export async function csrf() {
  await axios.get("/sanctum/csrf-cookie", { withCredentials: true });
}
export function errorText(e: unknown): string {
  if (axios.isAxiosError(e)) {
    const errors = e.response?.data?.errors;
    return errors
      ? Object.values(errors).flat().join(" ")
      : e.response?.data?.message ||
          "Connection interrupted. Retry the same request to check its result.";
  }
  return e instanceof Error ? e.message : "Something went wrong.";
}
export type User = {
  id: number;
  name: string;
  email: string;
  role: "admin" | "technician";
  active: boolean;
  avatar_url?: string | null;
};
export type Named = { id: number; name: string };
export type Phone = Named & { brand: string };
export type Item = {
  id: number;
  sku: string;
  barcode: string | null;
  serial_tracking: boolean;
  name: string;
  category_id: number;
  // Admin only: the API leaves supplier fields out for technicians.
  supplier_id?: number | null;
  category: Named;
  supplier?: Named | null;
  phone_models: Phone[];
  brand: string | null;
  part_number: string | null;
  colour: string | null;
  grade: string | null;
  capacity: string | null;
  unit: string;
  cost?: number;
  stock_value?: number;
  price: number | null;
  warranty_days: number | null;
  minimum_stock: number;
  stock: number;
  available_stock?: number;
  frozen_stock?: number;
  active: boolean;
  notes: string | null;
};
export type BranchStockEntry = {
  stock: number;
  available_stock: number;
  unit: string;
  active: boolean;
};
/** Another branch's stock, keyed by this branch's item ID; items missing there are absent. */
export type BranchStock = {
  name: string;
  host: string;
  reachable: boolean;
  items: Record<string, BranchStockEntry>;
};
/** An item in another branch's catalogue; `here` is this branch's item with the same SKU. */
export type BranchItem = {
  sku: string;
  barcode: string | null;
  name: string;
  category: string | null;
  unit: string;
  available_stock: number;
  here: { name: string; deleted: boolean } | null;
};
export type BranchItems = {
  name: string;
  reachable: boolean;
  items: BranchItem[];
};
/** What a sync adds, or added, between this branch and another one. */
export type BranchSync = {
  name: string;
  reachable: boolean;
  here: { sku: string; name: string }[];
  there: { sku: string; name: string }[];
  check: { sku: string; name: string; reason: string }[];
  remaining: number;
  error: string | null;
};
export type ItemUnit = {
  id: number;
  item_id: number;
  serial_number: string;
  in_stock: boolean;
  brand: string | null;
};
export type SupplierStockEntry = {
  brand: string | null;
  quantity: number;
  edit_token?: string;
  latest_unit_cost?: number;
};
export type ItemDetail = Item & {
  supplier_stock: {
    supplier_id?: number | null;
    supplier_name?: string | null;
    quantity: number;
    available_quantity?: number;
    frozen_quantity?: number;
    brands: SupplierStockEntry[];
  }[];
};
export type Movement = {
  brand?: string | null;
  serials?: string | null;
  id: number;
  item: { id: number; sku: string; name: string };
  type: string;
  delta: number;
  balance_before: number;
  balance_after: number;
  source: string;
  reference: string | null;
  actor: Named | null;
  actor_reference: string | null;
  reason: string;
  occurred_at: string;
  reversal: { id: number } | null;
  reverses_id: number | null;
  unit_cost?: number | null;
  total_cost?: number;
  supplier?: Named | null;
};
export type Page<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
};
export type SupplierReturnStatus = "process" | "delivered" | "rejected";
export type SupplierReturn = {
  id: number;
  item: Pick<Item, "id" | "sku" | "name" | "unit">;
  supplier: Named;
  quantity: number;
  status: SupplierReturnStatus;
  reference: string | null;
  reason: string;
  serials: string | null;
  creator: Named;
  created_at: string;
  updated_at: string;
};
export type TransferLine = {
  position: number;
  sku: string;
  name: string;
  unit: string;
  serial_tracking: boolean;
  quantity: number;
  batches: {
    quantity: number;
    unit_cost: number;
    brand: string | null;
    supplier: string | null;
    serials: string[];
  }[];
};
export type StockTransfer = {
  id: number;
  direction: "in" | "out";
  status: "in_transit" | "receiving" | "received" | "rejected" | "cancelled";
  reference: string;
  branch_name: string;
  note: string | null;
  close_reason: string | null;
  sent_by: string | null;
  closed_by: string | null;
  sent_at: string;
  closed_at: string | null;
  lines: TransferLine[];
};
/** Sent here by another branch and not yet received or rejected. */
export type IncomingTransfer = {
  uuid: string;
  reference: string;
  branch: string;
  branch_name: string;
  note: string | null;
  sent_by: string | null;
  sent_at: string;
  lines: (TransferLine & {
    match: { id: number; sku: string; name: string; active: boolean } | null;
  })[];
};
export type IncomingTransfers = {
  branches: { host: string; name: string; reachable: boolean }[];
  transfers: IncomingTransfer[];
};
export type Metadata = {
  categories: Named[];
  suppliers: Named[];
  phone_models: Phone[];
  timezone: string;
  valuation_method: string;
};
export const money = (n: number | null | undefined) =>
  n == null
    ? "—"
    : new Intl.NumberFormat("en-MY", {
        style: "currency",
        currency: "MYR",
      }).format(n / 100);
export const label = (s: string) =>
  s.replaceAll("_", " ").replace(/^./, (c) => c.toUpperCase());
