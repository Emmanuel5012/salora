export interface Membership {
  organization_id: string;
  organization_name: string | null;
  status: string;
  roles: string[];
  permissions: string[];
}

export interface Me {
  id: string;
  name: string;
  email: string;
  is_platform_staff: boolean;
  platform_role: string | null;
  mfa_enabled: boolean;
  memberships: Membership[];
}

export interface Credential { key_id: string; kind: string; status: string; last_used_at?: string; expires_at?: string }

export interface Connection {
  id: string;
  client_id: string;
  organization_id?: string;
  transport: string;
  status: string;
  scopes: string[];
  mtls_required?: boolean;
  suspended_reason?: string;
  software_version?: string;
  queue_depth?: number;
  last_heartbeat_at?: string;
  last_success_at?: string;
  open_events: number;
  open_conflicts: number;
  webhook?: { url: string; event_types: string[] | null; status: string; last_delivery_at?: string };
  credentials: Credential[];
}

export interface EventRow {
  id: string;
  event_id: string;
  type: string;
  sequence: number;
  status: string;
  attempts: number;
  last_error: string | null;
  next_attempt_at?: string;
  occurred_at: string;
  acknowledged_at?: string;
}

export interface Conflict {
  id: string;
  connection_id: string;
  kind: string;
  local_summary: string | null;
  remote_summary: string | null;
  status: string;
  resolution_note: string | null;
  created_at: string;
}

export interface Domain {
  id: string;
  hostname: string;
  purpose: string;
  is_primary: boolean;
  status: string;
  ownership_verified_at?: string;
  routing_verified_at?: string;
  certificate_mode?: string;
  certificate_status?: string;
  certificate_expires_at?: string;
  certificate_checked_at?: string;
  suspended_reason?: string;
  failed_reason?: string;
  organization_id?: string;
  organization_name?: string | null;
  dns_instructions?: unknown;
}

export interface Entitlement {
  plan: string | null;
  status: string | null;
  values: { max_domains: number | null; deployment_models: string[]; webhooks: boolean; advanced_auth: boolean; branding: string };
  overridden: string[];
  usage: { domains: number };
}

export interface Plan { code: string; name: string; price_minor?: number; billing_interval?: string; included_modules: string[]; entitlements: (Entitlement['values'] & { max_facilities?: number | null; max_users?: number | null }) | null }

export interface SubscriptionInvoice { id: string; organization_id: string; number: string; plan_code: string; period_start: string; period_end: string; amount_minor: number; currency: string; status: string; overdue: boolean; due_date: string; paid_at: string | null; payment_reference: string | null }

export interface Deployment {
  model: string;
  roles: string[];
  instance: { name: string; region: string | null; software_version: string | null; last_seen_at: string | null; status: string } | null;
  environments: { kind: string; base_url: string; version: string | null; status: string }[];
  domains: number;
}

export interface PlatformDeployment {
  id: string;
  name: string;
  model: string;
  region: string | null;
  status: string;
  software_version: string | null;
  last_seen_at: string | null;
  organizations: number;
  active_domains: number;
  environments: { id: string; kind: string; base_url: string; version: string | null; status: string }[];
}

export interface ProviderProfile {
  id: string;
  connection_id: string;
  organization_id: string;
  display_name: string;
  facility_type: string | null;
  state: string | null;
  city: string | null;
  status: string;
  verified: boolean;
  version: number;
  review_note: string | null;
  published_at: string | null;
}

/** A hospital or provider on the platform. demo_expires_at is set only for a demo organization. */
export interface DemoLoad { organization: PlatformOrganization; created: boolean; added: Record<string, number> | []; not_loaded: { part: string; reason: string }[]; accounts: { role: string; email: string }[]; password: string | null }
export interface PlatformOrganization { id: string; name: string; type: string; status: string; verified_at: string | null; demo_expires_at: string | null }
