# Changelog

## Unreleased (0.1.0-dev)

- `StoragePgTest` passes on local PostgreSQL 18 on 5 Dec 2026 (3 tests); a replay is compared in canonical JSON, since jsonb reorders keys.

- **Object storage, adoption track T3.1 (D44).** `StorageModule` (provider, `$kit->extension('storage')->files`),
  `Files` (contracts `FileStorage`), stores `local`, `s3`, `gcs` behind the `ObjectStore` port, Silo
  migration `0001_storage_objects`, `Postgres\PgObjectRecords`. Unit and conformance tests pass (33); the
  PostgreSQL test and the S3 and Google Cloud Storage adapters have not run. Contracts pinned at `8f435bf`.
  The manifest now grants database access through Core, Policy actions, `vault://storage` secrets and the
  AWS and Google hosts. `StorageExtension` (the skeleton placeholder) is replaced by `StorageModule`.
- Tests: read the contracts checkout's commit portably, so conformance also runs on Windows.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.
