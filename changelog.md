# Change Log - Grafite Archive
All notable changes to this project will be documented in this file.
This project adheres to [Semantic Versioning](http://semver.org/).
----

## [v1.1.1] - 2026-12-23

### Fix
- require patched pint and phpunit releases

## [v1.1.0] - 2026-12-08

### Fix
- validate model class before instantiation

### Feature
- validate scopes against model allowlist
- warn when date column lacks an index
- stream chunked v2 archives with integrity checks

### Test
- add dry-run count regression test

## [v1.0.2] - 2026-11-16

### Build(deps)
- allow orchestra/testbench ^10.0|^11.0

## [v1.0.1] - 2026-06-11

### Fix
- composer corrections

## [v1.0.0] - 2026-06-11

### Added
- Initial build.
