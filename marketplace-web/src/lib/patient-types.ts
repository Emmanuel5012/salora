// What the API returns to a signed-in patient (documentation/API_DOCUMENTATION.md, "Patient accounts").

export interface Account {
  id: string;
  first_name: string;
  last_name: string;
  email: string;
  phone: string;
  date_of_birth: string;
  sex: 'female' | 'male';
}

export interface Slot {
  id: string;
  starts_at: string;
  ends_at: string;
  doctor: string | null;
  specialty: string | null;
}

export type PaymentStatus = 'at_hospital' | 'unpaid' | 'paid' | 'refund_due' | 'refunded' | 'checking';

export interface Visit {
  kind: 'booking' | 'appointment';
  reference: string | null;
  status: string;
  starts_at: string | null;
  ends_at: string | null;
  hospital: { name: string | null; slug: string | null; phone: string | null; address: string };
  service: string | null;
  doctor: string | null;
  message: string | null;
  can_cancel: boolean;
  payment: { amount_minor: number | null; currency: 'NGN'; pay_before: string | null; status: PaymentStatus } | null;
  created_at: string;
}

export interface Prescription {
  number: string;
  status: string;
  hospital: string | null;
  prescribed_by: string | null;
  date: string;
  valid_until: string | null;
  items: { medicine: string; dose: string | null; route: string | null; frequency: string | null; duration_days: number | null; quantity: number | string | null; instructions: string | null; stopped_at?: string | null }[];
}

export interface Bill {
  number: string;
  hospital: string | null;
  date: string;
  currency: 'NGN';
  total_minor: number;
  credited_minor: number;
  insurer_minor: number;
  paid_minor: number;
  balance_minor: number;
  items: { description: string; quantity: number; total_minor: number }[];
  payments: { receipt: string; method: string; amount_minor: number; date: string | null }[];
}

export interface LabResult {
  number: string;
  test: string;
  hospital: string | null;
  requested_at: string;
  released_at: string;
  message: string | null;
  results: { name: string; value: string; unit: string | null; usual_range: string | null; outside_range: boolean | null }[];
  culture: { growth: string; organisms: string[] } | null;
}

export interface Records<T> {
  data: T[];
  meta: { hospitals: { name: string; connected_at: string }[]; limit: number };
}
