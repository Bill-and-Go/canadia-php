# Changelog

All notable changes to `basilbook/canadia`. Versions follow [Semantic Versioning](https://semver.org/)
and move in step with the npm twin, `@bill-and-go/canadia`: the same version for the same calls and the
same behavior.

## 0.1.0 (unreleased)

The first release: the same calls as `@bill-and-go/canadia` 0.1.0, checked against the TypeScript's test
vectors.

- `CanadiaClient`: `createKhqr` (KHQR text, or an image with `format: 'image'`), `status`, `refund` (whole or partial), over PSR-18.
- The sign-in token kept until its `exp`, in a `CanadiaTokenStore` you may give (`CanadiaMemoryTokenStore` by default), renewed once on `PG_UNAUTHORIZED`.
- Signing: `CanadiaClient::hash`, `jwtExpiresAt`.
- Typed errors: `CanadiaRefusedException` (with Canadia's reason), `CanadiaUnreachableException`, `CanadiaInputException`, `CanadiaConfigException`.
