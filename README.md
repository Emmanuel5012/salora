# Salora

Multi-tenant Hospital Management System, Healthcare Discovery Marketplace and Provider Network.

**Status: Phases 0-9 and 11 (partial) done on the Laravel backend; Phase 10 (offline sync) is design-only (platform, patients, scheduling, clinical records, laboratory, radiology, pharmacy, inventory, billing, ledger, insurance, admissions, emergency, theatre, HR, public marketplace). No Flutter or web UI yet. See documentation/IMPLEMENTATION_ROADMAP.md.**

## Layout

```
backend/          Laravel API (modular monolith)            [Phases 1-5 built]
frontend/         Flutter monorepo: apps/ and packages/      [Phase 1+]
marketplace-web/  Next.js public discovery site (SEO/SSR)    [built; see its README]
infrastructure/   Docker, CI/CD, deployment                  [Phase 1+]
documentation/    Architecture, requirements, DB, API docs
tests/            Cross-cutting tests (E2E, load, security)
```

## Read first

1. [documentation/SYSTEM_ARCHITECTURE.md](documentation/SYSTEM_ARCHITECTURE.md)
2. [documentation/DECISIONS.md](documentation/DECISIONS.md): open decisions needing approval
3. [documentation/IMPLEMENTATION_ROADMAP.md](documentation/IMPLEMENTATION_ROADMAP.md)
4. [documentation/SOFTWARE_REQUIREMENTS_SPECIFICATION.md](documentation/SOFTWARE_REQUIREMENTS_SPECIFICATION.md)
5. [documentation/DATABASE_DESIGN.md](documentation/DATABASE_DESIGN.md) and [DATABASE_ERD.md](documentation/DATABASE_ERD.md)
6. [documentation/API_DOCUMENTATION.md](documentation/API_DOCUMENTATION.md)
7. [documentation/DESIGN_SYSTEM.md](documentation/DESIGN_SYSTEM.md): colours, type, spacing and components for every screen

## Compliance note

The software provides controls intended to support data-protection and clinical-governance obligations. It does not by itself make any hospital compliant with the Nigeria Data Protection Act 2023 or any other law; policies must be reviewed by qualified professionals.
