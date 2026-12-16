# Changelog

## 2.0.1 - 2026-12-16

### Package Metadata

- Added package authors and support contacts and clarified the Composer package description.

## 2.0.0 - 2026-12-16

### Storage

- Resolved image originals from authoritative validated storage paths while retaining deterministic
  variant identity and lazy generation.

### HTTP

- Replaced per-request content hashing with deterministic weak ETags derived from image and
  transformation metadata, preserving conditional request semantics without reading the full file.

### Compatibility

- Updated the Lemonade Framework requirement to `^2.0`.

## 1.0.1 - 2026-12-07

### CI/CD Security

- Pinned external GitHub Actions to verified commit SHAs, disabled persisted checkout credentials in
  read-only workflows and added Dependabot updates for GitHub Actions.

### Development Dependencies

- Pinned PHPStan to `2.4.0`.

### Documentation

- Added a security policy for the current stable release and private vulnerability reporting.
