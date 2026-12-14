/** The scopes a connection can be granted. Mirrors the platform's list; the API rejects anything else. */
export const SCOPES = ['profile:write', 'catalogue:write', 'availability:write', 'events:read', 'bookings:read', 'bookings:write', 'payments:write', 'notifications:write', 'health:write', 'credentials:rotate'] as const;
export const TRANSPORTS = ['pull_connector', 'push_webhook', 'in_process'] as const;
export const CONNECTION_STATUSES = ['pending', 'active', 'degraded', 'offline', 'suspended', 'revoked'] as const;
export const PROFILE_STATUSES = ['pending_review', 'published', 'rejected', 'suspended', 'withdrawn'] as const;
export const DOMAIN_STATUSES = ['pending_verification', 'ownership_verified', 'certificate_pending', 'active', 'suspended', 'failed'] as const;

/** Accepts a filter value from the address bar only if it is one of the known values. */
export function pick<T extends string>(allowed: readonly T[], value: string | string[] | undefined): T | undefined {
  return typeof value === 'string' && (allowed as readonly string[]).includes(value) ? (value as T) : undefined;
}
