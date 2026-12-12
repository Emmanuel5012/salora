# Database ERD (initial, Phase 0)

Mermaid diagrams, rendered by GitHub and most Markdown viewers. Diagrams show the core of each domain; full column lists live in [DATABASE_DESIGN.md](DATABASE_DESIGN.md). Conventions: `id` is ULID for tenant-owned tables; all tenant tables carry `organization_id`.

## Platform, identity, tenancy

```mermaid
erDiagram
  organizations ||--o{ facilities : has
  organizations ||--o{ organization_memberships : has
  organizations ||--o{ subscriptions : has
  organizations ||--o{ organization_modules : enables
  organizations ||--o{ organization_domains : has
  organizations ||--o{ organization_settings : configures
  subscription_plans ||--o{ subscriptions : defines
  subscriptions ||--o{ subscription_items : contains
  subscriptions ||--o{ subscription_invoices : bills
  modules ||--o{ organization_modules : "enabled as"
  users ||--o{ organization_memberships : "member via"
  users ||--o{ user_mfa_methods : secures
  users ||--o{ user_sessions : has
  users ||--o{ access_grants : "granted/receives"
  organization_memberships ||--o{ user_facilities : "scoped to"
  facilities ||--o{ departments : has
  facilities ||--o{ wards : has
  wards ||--o{ rooms : has
  rooms ||--o{ beds : has
  facilities ||--o{ facility_services : offers
  services ||--o{ facility_services : "offered as"
  facilities ||--o{ operating_hours : opens
```

## Patients and clinical

```mermaid
erDiagram
  patients ||--o{ patient_identifiers : has
  patients ||--o{ patient_contacts : has
  patients ||--o{ patient_addresses : has
  patients ||--o{ patient_consents : gives
  patients ||--o{ patient_allergies : has
  patients ||--o{ patient_conditions : has
  patients ||--o{ patient_insurances : covered_by
  patients ||--o{ patient_merge_history : merged
  patients ||--o{ encounters : has
  facilities ||--o{ encounters : hosts
  encounters ||--o{ encounter_diagnoses : records
  diagnosis_catalogue ||--o{ encounter_diagnoses : codes
  encounters ||--o{ clinical_notes : contains
  clinical_notes ||--o{ clinical_note_versions : versions
  clinical_notes ||--o{ clinical_amendments : amended_by
  encounters ||--o{ vital_signs : measures
  encounters ||--o{ clinical_orders : places
  clinical_orders ||--o{ clinical_order_items : contains
  encounters ||--o{ prescriptions : issues
  prescriptions ||--o{ prescription_items : contains
  encounters ||--o{ referrals : creates
```

## Scheduling and booking

```mermaid
erDiagram
  doctor_schedules ||--o{ schedule_slots : generates
  schedule_slots ||--o| appointments : "occupied by"
  appointments ||--o{ appointment_history : logs
  patients ||--o{ appointments : books
  queues ||--o{ queue_entries : holds
  marketplace_bookings ||--o{ booking_status_history : logs
  marketplace_bookings ||--o{ booking_payments : paid_by
  schedule_slots ||--o{ appointment_holds : "temporarily held"
  marketplace_bookings }o--|| healthcare_providers : "for provider"
  marketplace_bookings }o--o| appointments : "materializes as (HMS tenants)"
```

## Finance (double-entry)

```mermaid
erDiagram
  invoices ||--o{ invoice_items : contains
  invoices ||--o{ payment_allocations : settled_by
  payments ||--o{ payment_allocations : allocates
  payments ||--o{ refunds : refunded_by
  invoices ||--o{ credit_notes : adjusted_by
  financial_accounts ||--o{ financial_transaction_lines : posts
  financial_transactions ||--o{ financial_transaction_lines : balances
  invoices ||--o| financial_transactions : "posts as"
  payments ||--o| financial_transactions : "posts as"
```

Rule: `SUM(debit) = SUM(credit)` per `financial_transactions` row, enforced in the service layer and verified by a database integrity test. Rows are never updated or deleted; corrections are reversing transactions.

## Inventory ledger

```mermaid
erDiagram
  inventory_items ||--o{ inventory_batches : stocked_as
  stock_locations ||--o{ stock_movements : "from/to"
  inventory_batches ||--o{ stock_movements : moved
  stock_movements }o--|| stock_balances : "derives (materialized)"
  purchase_orders ||--o{ purchase_order_items : contains
  purchase_orders ||--o{ goods_received_notes : received_by
```

## Marketplace

```mermaid
erDiagram
  provider_types ||--o{ healthcare_providers : classifies
  healthcare_providers ||--o{ provider_locations : located_at
  healthcare_providers ||--o{ provider_service_areas : serves
  healthcare_providers ||--o{ provider_verifications : verified_by
  healthcare_providers ||--o{ provider_reviews : reviewed_in
  provider_reviews ||--o| provider_review_responses : answered_by
  healthcare_providers ||--o| hospital_listings : "is hospital"
  healthcare_providers ||--o| pharmacy_profiles : "is pharmacy"
  healthcare_providers ||--o| laboratory_profiles : "is lab"
  healthcare_providers ||--o| diagnostic_profiles : "is diagnostic centre"
  healthcare_providers ||--o| ambulance_providers : "is ambulance"
  healthcare_providers ||--o| home_care_profiles : "is home care"
  healthcare_providers ||--o| telemedicine_profiles : "is telemedicine"
  healthcare_providers ||--o{ health_packages : publishes
  health_packages ||--o{ health_package_items : includes
  doctor_profiles ||--o{ doctor_facilities : affiliated
  doctor_profiles ||--o{ doctor_specialties : has
  medical_specialties ||--o{ doctor_specialties : names
  insurance_providers ||--o{ insurance_provider_networks : network
  insurance_providers ||--o{ insurance_coverage_rules : rules
  healthcare_providers ||--o{ insurance_provider_networks : accepted_by
```

`healthcare_providers` is the single supertype for everything discoverable; type-specific profile tables hang off it 1:1. Hospitals using the HMS link `healthcare_providers.facility_id` to `facilities.id`; independent providers have `facility_id = NULL` and `owner_organization_id` instead.

## Offline sync

```mermaid
erDiagram
  sync_devices ||--o{ sync_events : emits
  sync_devices ||--o{ sync_checkpoints : tracks
  sync_events ||--o{ sync_outbox : queued
  sync_events ||--o{ sync_inbox : received
  sync_events ||--o{ sync_conflicts : "may conflict"
  sync_events ||--o{ sync_errors : "may fail"
```
