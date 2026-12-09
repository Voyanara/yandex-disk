# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- SDK for the Yandex Disk REST API (`YandexDisk::create()`): Disk information, files and folders (metadata, listing,
  `exists`, folders, copy, move, delete), streaming uploads and downloads, the Trash, publications, public
  resources (also without a token: `YandexDisk::anonymous()`), asynchronous operations.
- Retries on 429 and temporary failures with `Retry-After` and full jitter (`ExponentialBackoff`, `NoRetry`);
  changing requests are repeated only on 429, and `isOutcomeUnknown()` marks failures after which they may have been applied.
- Waiting for asynchronous operations (`OperationFailed`, `OperationTimedOut`, `operations()->wait()`).
- The OAuth token is sent only to `cloud-api.yandex.net` and is masked in dumps and exceptions.
- Flysystem v3 adapter `YandexDiskAdapter` (without visibility; permanent delete by default, `trash: true` for the Trash).
- Laravel 12-13 bridge: the `yandex` disk and the `yandex-disk` driver, config, facade, bound interfaces,
  `php artisan yandex-disk:status`.
- `InMemoryDisk` for tests.
- Documentation in Russian and English, a guide for migrating from `arhitector/yandex` and `s00d/yandex`, `SECURITY.md`.
