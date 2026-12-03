# silokit/module-storage: Storage

> **Status: SCAFFOLD. Interfaces and implementation are not yet complete. Read the architecture and open decisions before contributing.**

| | |
| --- | --- |
| **Module ID** | `storage` (`$kit->extension('storage')`) |
| **Composer** | `silokit/module-storage` |
| **Platform** | Infrastructure Platform |
| **Scheduled** | Gate 4 ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)) |
| **Status** | SCAFFOLDED, 0.1.0-dev, not released |
| **Owner** | TBD (`silokit-storage`) |
| **Architecture** | [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §10.4; this module approved by the BDFL on 3 Dec 2026 ([D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37)) |

## 1. Purpose

Provide provider-neutral object and file storage (product images, documents, evidence files) with retention and integrity metadata.

## 2. What this module must achieve

- Object and file storage contracts
- Upload/download authorization integration
- Metadata and lifecycle
- Retention and deletion policy integration
- Adapter selection
- Integrity metadata and evidence references

## 3. Scope and ownership

Object metadata and storage adapter selection.

## 4. Non-responsibilities

- Authorizing uploads and downloads (Policy decides)
- Assuming a provider: S3-compatible is an adapter direction, not a hard-coded choice

## 5. Consumers

`module-ecommerce` (product images), `module-evidence`, `module-launch` (KYC documents), `module-backup`, `module-content-delivery`. Applications never import this module's classes: they reach it through Core
(`$kit->extension('storage')`), and `silokit module install storage` adds it to their `composer.json`.

## 6. Dependencies

- `silokit/module-core-contracts` (the only build-time dependency, D27)
- Storage adapters (S3-compatible first)

Dependencies between modules go through declared contracts, never another module's classes or
tables (SK-ARCH-13 §20). The manifest declares no module dependencies yet.

## 7. Public contracts and capabilities

| Capability | Contract | Status |
| --- | --- | --- |
| `storage.extension` | `SiloKit\Contracts\Module\Extension` (Registry entry: `StorageExtension`) | Implemented (placeholder) |
| The responsibilities in §2 | To be drafted in `Silokit/contracts`, then `module-core-contracts` | Proposed |

## 8. Events

Proposed: `storage.object_stored`, `storage.object_deleted`. Every event is versioned, carries Silo and correlation context, goes through the
Outbox and never carries secrets (SK-ARCH-13 §13).

## 9. Security and isolation

Objects are Silo-scoped and private by default. Download links are short-lived and Policy-checked.

Deny by default: every action passes Core Policy and is audited. Never Raw: no raw database, HTTP,
shell or environment access outside approved adapters; Sniffer Dog's install scan enforces this.
The manifest grants **no** database, network, secret or Policy-action permissions yet; widen it only
together with the code and tests that need it.

## 10. Persistence and lifecycle

Object metadata in the Silo database; content in the provider. Migrations only add; Core runs them (D31 C5). Every business table carries
`silo_id` and is protected with `silokit_protect_table()`.

## 11. Testing and conformance

Cross-Silo access denied; integrity hash verified; adapter conformance.

Each module needs unit, integration (PostgreSQL), contract/conformance, failure-mode and
Silo-isolation tests (SK-ARCH-13 §22.2). Adapters must pass the canonical conformance suite (§22.6).

## 12. Development status

- **Exists:** the Registry entry (`src/Storage/StorageExtension.php`), a least-privilege manifest
  (`silokit-module.json`), a unit test that the extension and manifest names match, a conformance
  test that validates the manifest against contracts 0.2.0, and CI.
- **Missing:** everything in §2. Nothing in §2 is built.
- **Verified:** `composer test` passes; Core's Registry accepts the module.

## 13. Where to start

1. Read this README, `docs/architecture.md` and SK-ARCH-13 §10.4.
2. Define the object and metadata contracts
3. Build an in-memory and an S3-compatible adapter against one conformance suite
4. Add Silo-isolation and Policy tests before any feature code.
5. Open an ADR in `docs/decisions/` before changing a boundary above.

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

## 14. Open decisions

- First provider
- Every interface below is proposed until it is approved in `Silokit/contracts`.
