// The shapes the public API returns (see documentation/API_DOCUMENTATION.md and MARKETPLACE_ARCHITECTURE.md).
// Internal ids never appear here: a listing is addressed by its slug.

export interface Meta {
  country: 'NG';
  currency: 'NGN';
  states: string[];
  facility_types: string[];
  service_categories: string[];
  privacy_notice_version: string;
}

export interface FacilityCard {
  slug: string;
  display_name: string;
  facility_type: string;
  summary: string | null;
  state: string;
  lga: string | null;
  city: string;
  phone: string | null;
  emergency_services: boolean;
  insurers_accepted: string[];
  verified: boolean;
  accepts_booking_requests: boolean;
  /** Signed-in patients can pick one of the hospital's free times. */
  online_booking: boolean;
}

export interface ServiceItem {
  id: string;
  name: string;
  category: string;
  description: string | null;
  price_from_minor: number | null;
  /** The exact price to pay online when booking a time; null means pay at the hospital. */
  online_price_minor?: number | null;
  currency: 'NGN';
  prep_instructions: string | null;
  turnaround_hours: number | null;
}

export interface ProviderItem {
  id: string;
  full_name: string;
  title: string | null;
  specialty: string | null;
  bio: string | null;
  languages: string[] | null;
  years_experience: number | null;
  licence_body: string | null;
}

export interface FacilityDetail extends FacilityCard {
  description: string | null;
  address_line: string | null;
  email: string | null;
  website: string | null;
  opening_hours: Record<string, string> | null;
  latitude: number | null;
  longitude: number | null;
  services: ServiceItem[];
  providers: ProviderItem[];
}

export interface PageMeta {
  total: number;
  page: number;
  per_page: number;
  notice?: string;
}

export interface Paged<T> {
  data: T[];
  meta: PageMeta;
}

export type Availability = 'in_stock' | 'low' | 'out';

export interface MedicineHit {
  medicine: string;
  requires_prescription: boolean;
  availability: Availability;
  as_of: string;
  facility: { slug: string; display_name: string; city: string; state: string; phone: string | null };
}

export interface ServiceHit {
  service: Omit<ServiceItem, 'id'> & { id: string };
  facility: { slug: string; display_name: string; city: string; state: string; accepts_booking_requests: boolean };
}

export interface BookingReceipt {
  reference: string;
  status: 'new';
  facility: string;
  message: string;
}

export type BookingStatus = 'new' | 'confirmed' | 'declined' | 'cancelled' | 'expired';

export interface BookingLookup {
  reference: string;
  status: BookingStatus;
  preferred_date: string;
  confirmed_for: string | null;
  facility: string | null;
  message: string | null;
}
