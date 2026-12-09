# Security policy

## Supported versions

The package is in 0.x. Security fixes are released for the latest 0.x version only.
After 1.0.0, for the latest minor version.

## Reporting a vulnerability

Please do not open a public issue. Report it privately through
[GitHub Security Advisories](https://github.com/Voyanara/yandex-disk/security/advisories/new).
You will get an answer within a few days; once a fix is released, the advisory is published with credit to you.

## How the SDK protects your token

- The OAuth token is sent only to `https://cloud-api.yandex.net/v1/`. It is never sent to file transfer hosts
  (the upload and download links), and never to the target of a redirect. The SDK follows at most 3 redirects of
  a download itself and requires every target to be a Yandex transfer host over https. The same check applies to
  the links the API returns for uploads and downloads: a link to any other host is refused, so a tampered answer
  cannot send file contents elsewhere.
- Links for uploads and downloads work as credentials, so the SDK does not log them and keeps them out of
  exceptions. Public keys and public links are masked in dumps, and cannot be serialized.
- The token is masked in dumps (`var_dump`, `print_r`, `var_export`, Symfony VarDumper and `dd()`) and in stack
  traces, and has no `__toString()`.
- Exception messages hold no whole response bodies, no headers, no token and no transfer links. The short error
  description from the server is included, cleaned and cut to 200 characters, with URL queries removed. `TransportFailed` never keeps the
  HTTP client's own exception as "previous", because it carries the original request with the `Authorization` header.
- Paths and public links are validated before a request (no `..`, control characters or user info in links).
- In the Laravel bridge the token is not kept in the config of a disk's adapter (so `dd(Storage::disk('yandex'))` does
  not show it), and `php artisan yandex-disk:status` never prints it, not even in part.

## What you should do

- Give the application a token with the narrowest rights. If it needs only its own folder, use
  `cloud_api:disk.app_folder`: a leaked token then exposes one folder, not your whole Disk. Add
  `cloud_api:disk.info` only if you use `info()` or `php artisan yandex-disk:status` (they call `GET /v1/disk`).
- Keep the token in the environment or a secret store (`YANDEX_DISK_TOKEN`), not in code or in the repository.
- Do not print the `payload`, `description` or `apiMessage` of API exceptions, or `DiskInfo::$extra`, without
  escaping: they hold server text and personal data (login, uid).
- If you pass your own PSR-18 client, do not add logging middleware that writes request headers, or it will write
  the token. With a client that follows redirects itself, set `max_redirects` to 0.
- A token that leaked should be revoked at Yandex ID (changing the password revokes all tokens).

## Данные и безопасность (кратко по-русски)

Токен уходит только на `cloud-api.yandex.net`, не попадает на хосты передачи файлов и в перенаправления, скрыт в
дампах и исключениях. Выдавайте токен с минимальными правами (`cloud_api:disk.app_folder`; `cloud_api:disk.info` нужен только для `info()` и `yandex-disk:status`), храните его в окружении.
О найденной уязвимости сообщайте приватно через GitHub Security Advisories (ссылка выше), не в публичных issue.
