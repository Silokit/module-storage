# silokit/module-storage: Storage

> **Status: IN DEVELOPMENT (adoption track T3.1, [D44](https://github.com/Silokit/docs/blob/main/decisions.md#d44)). The service and the local adapter are unit-tested, and the PostgreSQL migration passes its integration test; the S3 and Google Cloud Storage adapters are written but have not run yet. Not released.**

| | |
| --- | --- |
| **Module ID** | `storage` (`$kit->extension('storage')`) |
| **Composer** | `silokit/module-storage` |
| **Platform** | Infrastructure Platform |
| **Scheduled** | Gate 4 ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)); built early on the adoption track ([D38](https://github.com/Silokit/docs/blob/main/decisions.md#d38) T3.1, [D44](https://github.com/Silokit/docs/blob/main/decisions.md#d44)) |
| **Status** | IN DEVELOPMENT, 0.1.0-dev, not released |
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

Contracts: domain `storage` 0.1.0 in `Silokit/contracts` (amendment v12.1.13, rules `storage.*`), pinned in
`contracts.lock.json`; PHP interfaces in `module-core-contracts` (`SiloKit\Contracts\Storage`).

| Capability | Contract | Status |
| --- | --- | --- |
| `storage.files` | `SiloKit\Contracts\Storage\FileStorage`: store, find, object, read, delete, extendRetention, setCurrentStore, retryDeletions (`Files`) | Unit-tested with Core doubles; integration-tested on PostgreSQL |
| Adapter port | `SiloKit\Contracts\Storage\ObjectStore` | Conformance suite `tests/Conformance/ObjectStoreConformanceTestCase` |
| `local` store | `Store\LocalObjectStore` | Passes the conformance suite |
| `s3` store (any S3-compatible service) | `Store\S3ObjectStore` over `aws/aws-sdk-php` (suggested, not required) | Written, **never run**: needs a test bucket |
| `gcs` store | `Store\GcsObjectStore` over `google/cloud-storage` (suggested, not required) | Written, **never run**: needs a test bucket |

Configuration (the `storage` section of silokit.yaml): `default_store`, `stores` (storage/store documents,
credentials as `vault://storage/...` references), optional `size_limit_bytes` (default 20 MiB) and
`max_size_limit_bytes`. At runtime, from the environment or a vault and never silokit.yaml: `local_roots`
(store_id => directory) and `credentials` (reference => secret; s3: JSON `{"key", "secret"}`, gcs: the
service account key JSON). A store is built when an operation first needs it.

## 8. Events

`StorageObjectStored.v1` and `StorageObjectDeleted.v1` (reason `deleted`, `replaced`, `person_erasure`, `silo_erasure`); never content. Every event is versioned, carries Silo and correlation context, goes through the
Outbox and never carries secrets (SK-ARCH-13 §13).

## 9. Security and isolation

Objects are Silo-scoped and private by default. Download links are short-lived and Policy-checked.

Deny by default: every action passes Core Policy and is audited. Never Raw: no raw database, HTTP,
shell or environment access outside approved adapters; Sniffer Dog's install scan enforces this.
The manifest grants database access only through Core's units of work, Policy actions WRITE, READ, DELETE,
RETAIN and CONFIGURE, secrets under `vault://storage`, and network hosts for AWS and Google Cloud Storage. An
S3-compatible service on another host needs that host added. Provider calls never run inside a unit of work.

## 10. Persistence and lifecycle

Object metadata in the Silo database; content in the provider. Migrations only add; Core runs them (D31 C5). Every business table carries
`silo_id` and is protected with `silokit_protect_table()`.

## 11. Testing and conformance

Cross-Silo access denied; integrity hash verified; adapter conformance.

Each module needs unit, integration (PostgreSQL), contract/conformance, failure-mode and
Silo-isolation tests (SK-ARCH-13 §22.2). Adapters must pass the canonical conformance suite (§22.6).

## 12. Development status

- **Built and tested (unit and conformance, 33 tests):** `Files` with rules storage.key, path, write (size,
  accepted types, type sniffing both ways, server-computed SHA-256), read (integrity check, refused reads
  audited), private, store (each object read from its own store), delete (retention, `deleting` kept on a
  provider failure, `retryDeletions`), retention (only later), audit and idempotency; `LocalObjectStore`
  and the test store pass the adapter conformance suite; store configuration is checked against the
  storage/store contract and a broken store fails only the operation that needs it. Mutation-checked.
- **Integration-tested on local PostgreSQL 18 on 5 Dec 2026:** Silo migration `0001_storage_objects` and `Postgres\PgObjectRecords`
  (`tests/Integration/StoragePgTest`, 3 tests: isolation between Silos, the trigger's refusals, the unique key).
- **Written, not yet run:** the S3 and Google Cloud Storage adapters.
- **Not built:** erasure (`person_erasure`, `silo_erasure`: Core's PERSON erasure is not built, and Silo
  erasure has no module hook yet); a sweep for content left unreferenced by a failed write; scheduled
  retries (`module-workflow`); per-Silo size limit changes through the API.

## 13. Where to start

1. Read this README, `docs/architecture.md`, SK-ARCH-13 §10.4 and contracts amendment v12.1.13.
2. Run the PostgreSQL integration test (`SILOKIT_TEST_PG_DSN`, `SILOKIT_TEST_PG_USER`).
3. Run the adapter conformance suite against an S3-compatible and a Google Cloud Storage test bucket.
4. Open an ADR in `docs/decisions/` before changing a boundary above.

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

## 14. Open decisions

- None for T3.1 (D44 decided S1–S7). Retention rules per subject type wait for `module-configuration`.
