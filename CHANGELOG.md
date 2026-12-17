# Changelog

## 0.1.4 development preview

Added administrator-only permanent deletion for completed, quarantined and failed archives. Requires exact UUID confirmation, blocks protected and busy archives, and supports retry after an interrupted deletion.

## 0.1.3 development preview

Added opt-in HTTP support for ordinary capture and restore on trusted networks, explicit failure messages and a read-only server-archives:check-capture command. Download links must match the configured node. Archive & Delete still requires HTTPS.

## 0.1.2 development preview

Added specific archive directory validation errors, an administrator storage report and a worker CLI check. Both tests use a temporary file. The read-only storage endpoint remains available.

## 0.1.1 development preview

Added six native administrator settings, including an encrypted and masked archive key. Saved settings take precedence over legacy environment variables. Both .pteroext and .zip packages are built. Archive format 1 is unchanged.

## 0.1.0 development preview

First native Panel 2.0.0 build. Encrypted independent capture, catalog reconstruction, portable SAR1 transfers, administrator and server screens, queue jobs, cron policies, quarantine, experimental database clients and opt-in deletion guard. Restore targets new or empty servers. Real infrastructure acceptance is pending.
