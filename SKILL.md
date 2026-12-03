---
name: silokit-module-storage
description: Use when an app needs: Object and file storage contracts and adapters. Not yet built (skeleton).
---

1. Reach this module only through Core: `$kit->extension('storage')`. Never import its classes.
2. It is a skeleton. Don't call anything beyond the Registry entry until its contracts exist.
3. It does not own: Authorization of uploads (Policy).
