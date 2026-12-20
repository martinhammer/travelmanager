# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- First release
- The Messages and Bookings lists show everything, loading more rows as you
  scroll. Messages used to stop at the newest 200.
- API: `GET /api/summary`, `GET /api/bookings/{id}`, `GET /api/messages/{id}` and
  `GET /api/trips/{id}`.

### Changed

- **Breaking for API users:** `GET /api/bookings` and `GET /api/messages` return a
  page, `{items, total, offset, limit}`, instead of a bare array: 100 rows unless
  `limit` (at most 500) says otherwise. Rows no longer carry `details` and
  `lastResponse`; read those from the single record. An unknown filter or sort
  is now a 400.
- `GET /api/trips` rows carry the trip's derived dates, booking types and count.
