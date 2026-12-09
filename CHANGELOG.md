# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.2] - 2026-12-09

### Changed

- Releases: a pushed tag becomes a GitHub release with its CHANGELOG section.
- README: the supported Flysystem versions are stated without unreleased majors.

## [1.0.1] - 2026-12-09

### Changed

- New README header: banner, badges and a feature table.

### Fixed

- `YandexDisk::create()` checks the token before looking for an HTTP client: a malformed token is reported as
  `InvalidValue` even when no PSR-18 client is installed.

## [1.0.0] - 2026-12-09

First release.

### Added

- SDK for the Yandex Disk REST API (`YandexDisk::create()`): Disk information, files and folders (metadata, listing,
  `exists`, folders, copy, move, delete), streaming uploads and downloads, the Trash, publications, public
  resources (also without a token: `YandexDisk::anonymous()`), asynchronous operations.
- All 25 methods of a personal Disk, including custom properties (`setCustomProperties()`), the flat file list
  (`files()`), recent uploads (`lastUploaded()`), upload by URL (`uploadFromUrl()`), access settings of published
  resources (`settings()`, `changeSettings()` with `PublicAccess`, `availableSettings()`) and saving a public
  resource to your Disk (`saveToDisk()`).
- Retries on 429 and temporary failures with `Retry-After` and full jitter (`ExponentialBackoff`, `NoRetry`);
  changing requests are repeated only on 429, and `isOutcomeUnknown()` marks failures after which they may have been applied.
- Waiting for asynchronous operations (`OperationFailed`, `OperationTimedOut`, `operations()->wait()`).
- The OAuth token is sent only to `cloud-api.yandex.net` and is masked in dumps and exceptions.
- Flysystem v3 adapter `YandexDiskAdapter` (without visibility; permanent delete by default, `trash: true` for the Trash).
  Reading, copying, moving and `delete()` check the type first: a folder is not read, copied, moved or deleted as a
  file, and `delete()` removes only the file it checked (md5). Listings are lazy and paged by offset.
- Laravel 12-13 bridge: the `yandex` disk and the `yandex-disk` driver (options `token`, `root`, `trash`, `prefix`,
  `read-only`; scoped disks; a disk with its own token gets its own client), config `config/yandex-disk.php`, facade,
  bound interfaces, the `yandex-disk.http_client` binding for your own PSR-18 client, and
  `php artisan yandex-disk:status` (checks the package client config, not the tokens of single disks).
- `InMemoryDisk` for tests.
- Documentation in Russian and English, `SECURITY.md`.

[1.0.2]: https://github.com/Voyanara/yandex-disk/releases/tag/v1.0.2
[1.0.1]: https://github.com/Voyanara/yandex-disk/releases/tag/v1.0.1
[1.0.0]: https://github.com/Voyanara/yandex-disk/releases/tag/v1.0.0
