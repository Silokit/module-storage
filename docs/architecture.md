# Storage: architecture

Source: [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §10.4.
Rulings that bind this module: [D31](https://github.com/Silokit/docs/blob/main/decisions.md#d31),
[D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33),
[D36](https://github.com/Silokit/docs/blob/main/decisions.md#d36).
Catalogue entry: [module-catalogue.md](https://github.com/Silokit/docs/blob/main/architecture/module-catalogue.md).

## Place in the platform

```
app ──► SiloKit facade (module-core) ──► Registry ──► module-storage
                    │                                   │
                    └── Policy, Audit, Silo context ◄───┘  (every call)
module-storage ──build-time──► module-core-contracts ──pinned──► Silokit/contracts
```

## Boundaries

**Owns:** Object metadata and storage adapter selection.

**Does not own:**

- Authorizing uploads and downloads (Policy decides)
- Assuming a provider: S3-compatible is an adapter direction, not a hard-coded choice

## Design notes

None yet. Record each design decision as an ADR in [decisions/](decisions/).
