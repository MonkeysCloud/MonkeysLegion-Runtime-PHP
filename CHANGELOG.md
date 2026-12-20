# Changelog

## 0.1.0

- Added standalone PSR-15 adapters for FrankenPHP and RoadRunner.
- Added configurable per-worker request-count and PHP memory recycling limits.
- Added bounded response-body reads for FrankenPHP's SAPI emitter, while preserving body suppression for HEAD and bodyless status codes.
- Added worker lifecycle tests and native server smoke fixtures.
