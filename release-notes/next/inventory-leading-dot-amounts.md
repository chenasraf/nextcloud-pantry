---
kind: fix
area: inventory
platforms: [all]
weight: minor
onboarding: no
---

Amounts written without a leading zero, like a reorder point of ".5", are now read as half instead of five, so an item no longer shows as running low when it isn't.
