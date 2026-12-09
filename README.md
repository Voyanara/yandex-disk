<p align="center">
  <img src="art/banner.svg" alt="voyanara/yandex-disk — Яндекс Диск для PHP 8.4+" width="100%">
</p>

<h3 align="center">Яндекс Диск для PHP 8.4+: SDK, диск Laravel и адаптер Flysystem v3 в одном пакете</h3>

<p align="center">
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/packagist/v/voyanara/yandex-disk?style=for-the-badge&label=packagist&color=3b5bfd" alt="Версия"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.4 | 8.5"></a>
  <a href="#laravel"><img src="https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 12 | 13"></a>
  <a href="#flysystem"><img src="https://img.shields.io/badge/Flysystem-v3-8b5cf6?style=for-the-badge" alt="Flysystem v3"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Voyanara/yandex-disk?style=for-the-badge&color=2ea44f" alt="Лицензия"></a>
</p>
<p align="center">
  <a href="https://github.com/Voyanara/yandex-disk/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/Voyanara/yandex-disk/ci.yml?branch=main&style=for-the-badge&label=tests&logo=github" alt="CI"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk/stats"><img src="https://img.shields.io/packagist/dt/voyanara/yandex-disk?style=for-the-badge&color=0f9b8e" alt="Загрузки"></a>
  <a href="#"><img src="https://img.shields.io/badge/coverage-98.8%25-2ea44f?style=for-the-badge" alt="Покрытие 98.8%"></a>
  <a href="phpstan.neon.dist"><img src="https://img.shields.io/badge/PHPStan-level%20max-4F5B93?style=for-the-badge" alt="PHPStan level max"></a>
  <a href="#"><img src="https://img.shields.io/badge/API-25%2F25%20methods-ffcc33?style=for-the-badge&labelColor=121a3a" alt="API 25/25"></a>
</p>

<p align="center">
  🌐 <b>Русский</b> · <a href="README.en.md">English</a>
  &nbsp;&nbsp;|&nbsp;&nbsp;
  <a href="#быстрый-старт">Быстрый старт</a> ·
  <a href="#laravel">Laravel</a> ·
  <a href="#flysystem">Flysystem</a> ·
  <a href="#ошибки">Ошибки</a> ·
  <a href="#тестирование">Тесты</a>
</p>

```bash
composer require voyanara/yandex-disk
```

## Что внутри

| | |
|---|---|
| 📦 **Весь API личного Диска** | Все 25 методов: файлы, метаданные и свои свойства, загрузка по ссылке, корзина, публикация и настройки доступа, чужие публичные ресурсы. На реальном Диске проверены все, кроме `changeSettings()`: его API принимает только в организациях Яндекс 360. |
| 🌊 **Потоки** | Файл не читается в память целиком ни при загрузке, ни при скачивании. Хоть 50 ГБ. |
| 🔁 **Повторы** | При 429 и временных сбоях, с учётом `Retry-After`. Изменяющие запросы повторяются только там, где это безопасно. |
| ⏳ **Асинхронные операции** | Копирование, перенос и удаление папок, очистка корзины: SDK сам ждёт окончания. |
| 🧩 **Laravel и Flysystem** | `Storage::disk('yandex')` в Laravel 12–13 и адаптер Flysystem v3 в том же пакете, подключаются автоматически. |
| 🔐 **Токен защищён** | Уходит только на `cloud-api.yandex.net`, не попадает в дампы, логи и исключения. |
| 🧪 **Тесты без сети** | `InMemoryDisk` ведёт себя как настоящий Диск и проходит те же контрактные тесты. |
| 🪶 **Без лишнего** | Ядро на PSR-интерфейсах (PSR-7, PSR-17, PSR-18), подойдёт любой HTTP-клиент. |

Сценарий использования пакет не навязывает: выгрузка отчётов, хранилище загрузок пользователей, бэкапы, раздача
файлов по публичной ссылке или чтение чужих публичных папок. Используется только REST API (`cloud-api.yandex.net`),
WebDAV — нет.

## Содержание

- [Установка](#установка)
- [Получение токена](#получение-токена)
- [Быстрый старт](#быстрый-старт)
- [Возможности SDK](#возможности-sdk)
- [Ошибки](#ошибки)
- [Повторы](#повторы)
- [HTTP-клиент и большие файлы](#http-клиент-и-большие-файлы)
- [Flysystem](#flysystem)
- [Laravel](#laravel)
- [Тестирование](#тестирование)
- [Отличия от контракта Flysystem](#отличия-от-контракта-flysystem)
- [Совместимость версий (BC)](#совместимость-версий-bc)
- [Планы](#планы)
- [Лицензия](#лицензия)

## Установка

```bash
composer require voyanara/yandex-disk
```

Нужен PHP 8.4+ и расширение `mbstring`. Для работы нужен любой PSR-18 HTTP-клиент; если его нет в проекте:

```bash
composer require guzzlehttp/guzzle
```

Для Flysystem (в Laravel он уже есть):

```bash
composer require league/flysystem:^3.25.1
```

| | Версии |
|---|---|
| PHP | 8.4, 8.5 |
| Laravel | 12, 13 |
| Flysystem | 3.25.1 и новее 3.x (1.x, 2.x и 4.x не поддерживаются) |

## Получение токена

Нужен OAuth-токен Яндекс ID с правами на Диск. Коротко:

1. Создайте приложение на [oauth.yandex.ru](https://oauth.yandex.ru/).
2. Выберите права. Для работы только в своей папке приложения достаточно `cloud_api:disk.app_folder`
   (папка `Приложения/<имя приложения>`, путь `app:/`) для работы с файлами. Для всего Диска нужны
   `cloud_api:disk.read` и `cloud_api:disk.write`. Если используете `info()` или `php artisan yandex-disk:status`,
   добавьте `cloud_api:disk.info`: оба вызывают `GET /v1/disk`, и без этого права ответит 403
   (команда `status` подскажет это).
3. Получите токен и положите его в переменную окружения, например `YANDEX_DISK_TOKEN`.

Подробности и способы получения токена: [быстрый старт в документации Яндекса](https://yandex.ru/dev/disk-api/doc/ru/concepts/quickstart).

## Быстрый старт

```php
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create(getenv('YANDEX_DISK_TOKEN'));

$disk->info()->freeSpace();                                   // свободно, байт

$disk->resources()->createFolder('app:/reports', recursive: true);

$disk->transfers()->upload('app:/reports/2026-12.csv', fopen('2026-12.csv', 'rb'));

foreach ($disk->resources()->list('app:/reports') as $item) {
    echo $item->name, ' ', $item->size ?? 0, "\n";
}

$disk->transfers()->downloadTo('app:/reports/2026-12.csv', 'copy.csv');
```

Пути: `disk:/a/b` (весь Диск), `app:/a/b` (папка приложения). `/a/b` и `a/b` означают `disk:/a/b`.
Лишний `/` в конце убирается, сегменты `.` и `..` и пустые имена отклоняются. Вместо строки можно передать
объект `Voyanara\YandexDisk\Disk\Domain\Path` (`Path::fromString()`, `child()`, `parent()`, `name()`).

Группы методов дёшевы: берите их там, где нужно. Обёртка `YandexDisk` неизменяема;
`$disk->withToken($other)` даёт тот же клиент для другого аккаунта.

## Возможности SDK

### Информация о Диске

```php
$info = $disk->info();   // DiskInfo
$info->totalSpace;       // байт
$info->usedSpace;        // байт, корзина включена
$info->freeSpace();
$info->trashSize;        // ?int
$info->maxFileSize;      // ?int: самый большой файл, который можно загрузить
```

В `$info->extra` лежат остальные поля ответа, в том числе `user` (логин, uid): не пишите его в логи.

### Файлы и папки: `resources()`

```php
$resources = $disk->resources();

$resources->get('app:/a.txt');                  // DiskResource: path, type, name, size, md5, sha256, mimeType, ...
$resources->exists('app:/a.txt');               // bool
$resources->list('app:/reports');               // iterable<DiskResource>, страницы читаются лениво
$resources->list('app:/reports', ResourceSort::ModifiedDescending, pageSize: 500);
$resources->createFolder('app:/x/y/z', recursive: true);
$resources->copy('app:/a.txt', 'app:/b.txt', overwrite: true);
$resources->move('app:/b.txt', 'app:/c.txt');
$resources->delete('app:/c.txt');               // по умолчанию в корзину, как в API
$resources->delete('app:/c.txt', permanently: true);

$resources->setCustomProperties('app:/a.txt', ['project' => 'alpha', 'old' => null]);   // null удаляет ключ
$resources->files([MediaType::Image]);          // iterable<DiskResource>: все файлы Диска плоским списком
$resources->lastUploaded(20);                   // list<DiskResource>: последние загруженные, новые первыми
```

- `list()` сначала отдаёт папки, потом файлы, при любой сортировке. Страницы читаются по мере обхода;
  если папка меняется во время обхода, элементы могут повториться или пропасть: API листает по смещению.
- Пути в ответах возвращаются в виде `disk:/Приложения/<имя>/...` даже если вы просили `app:/...`.
- `delete()` отказывается удалять корень (`disk:/`, `app:/`).
- `setCustomProperties()` добавляет свойства к имеющимся. Значения — строки, числа или булевы, весь объект запроса
  до 1024 символов. Свойства возвращаются в `DiskResource::$customProperties` любого листинга.
- `files()` отдаёт все файлы Диска (с токеном `app_folder` — только папки приложения), страницы читаются лениво.
  У `lastUploaded()` в API нет страниц: только первые `$limit` файлов.
- `copy()`, `move()` и `delete()` папок выполняются на сервере асинхронно. Методы SDK блокируются, пока операция не
  закончится ([асинхронные операции](#асинхронные-операции)).

### Загрузка и скачивание: `transfers()`

```php
$transfers = $disk->transfers();

$status = $transfers->upload('app:/big.iso', fopen('big.iso', 'rb'), overwrite: true);
$status;   // UploadStatus::Stored (201, файл на Диске) или UploadStatus::Accepted (202, появится чуть позже)

$transfers->upload('app:/from-stream.bin', $psr7Stream);   // StreamInterface или resource

$stream = $transfers->download('app:/big.iso');            // StreamInterface
$bytes  = $transfers->downloadTo('app:/big.iso', '/tmp/big.iso');   // int, записано байт

$transfers->uploadFromUrl('app:/cat.png', 'https://example.com/cat.png');   // Диск скачивает сам, SDK ждёт
```

Большие файлы:

- Тело нигде не превращается в строку. Загрузка и скачивание идут потоком; `downloadTo()` пишет кусками по 64 КиБ.
- Файл на локальный путь пишется во временный файл рядом и подменяет целевой, только когда скачан целиком.
  Сбой не портит существующий файл.
- Тело, которое можно перемотать (файл, `php://temp`), при 429 и сбое загрузчика отправляется заново по новой ссылке.
  Поток, который перемотать нельзя (pipe, сокет), уходит один раз с `Transfer-Encoding: chunked`, без повторов
  и без буфера на диске. Поток неизвестной длины, который можно перемотать, тоже уходит с
  `Transfer-Encoding: chunked`, но повторяется.
- Без `overwrite` существующий файл даёт `Conflict`. Родительская папка должна существовать.
- Лимит размера файла аккаунта лежит в `info()->maxFileSize`; превышение даёт `UploadLimitExceeded`.
- Папка скачивается как zip-архив.
- `uploadFromUrl()`: файл качает сам Диск, через ваш сервер он не идёт. Перезаписи нет (`Conflict`), а если Диск
  не смог скачать, будет `OperationFailed`: повторно он не пробует. `followRedirects: false` запрещает Диску
  переходить по редиректам.
- Токен на хосты передачи файлов не отправляется никогда.

См. [HTTP-клиент и большие файлы](#http-клиент-и-большие-файлы): от клиента зависит, действительно ли скачивание идёт потоком.

### Корзина: `trash()`

```php
$trash = $disk->trash();

foreach ($trash->list() as $item) {            // TrashedResource: path (trash:/...), originPath, deleted, ...
    echo $item->name, ' ', $item->originPath, "\n";
}
$trash->restore('trash:/a.txt_1a2b3c', name: 'a-restored.txt', overwrite: false);
$trash->delete('trash:/a.txt_1a2b3c');         // навсегда
$trash->clear();                               // очистить корзину целиком
```

Пути корзины берите из листинга. Перенос в корзину не освобождает место, удаление из корзины освобождает.

### Публикация: `publications()`

```php
$published = $disk->publications()->publish('app:/reports/2026-12.csv');
$published->publicUrl;     // PublicKey со ссылкой https://yadi.sk/..., value() даёт строку
$published->publicKey;

$disk->publications()->unpublish('app:/reports/2026-12.csv');   // ссылки перестают работать

foreach ($disk->publications()->list(ResourceType::File) as $item) { /* PublishedResource */ }
```

`publish()` делает два запроса. Если второй (чтение ссылки) упал, ресурс уже публичен: вызовите `publish()` ещё раз.
Ключ и ссылка дают доступ к ресурсу, поэтому в дампах и исключениях показано только их начало.

Настройки доступа:

```php
use Voyanara\YandexDisk\Publication\Domain\PublicAccess;
use Voyanara\YandexDisk\Publication\Domain\PublicRight;

$publications = $disk->publications();

$settings = $publications->settings('app:/report.pdf');           // PublicSettings: availableUntil, accesses, hasPassword
$publications->availableSettings('app:/report.pdf')->allows(PublicRight::ReadWithPassword);

$publications->changeSettings('app:/report.pdf', password: 'S3cret', accesses: [
    PublicAccess::everyone(PublicRight::ReadWithPassword),        // по ссылке, с паролем
    PublicAccess::user('1130000066112030', PublicRight::Write),    // сотрудник организации Яндекс 360
]);
```

- Пароль API отдаёт открытым текстом; SDK его не хранит, только `hasPassword`.
- `changeSettings()` описан в документации для организаций Яндекс 360. На личном Диске API его отклоняет: 400 для
  `accesses`, 404 для срока жизни (проверено 09.12.2026). В организации мы его не проверяли.
- Документация не уточняет, заменяет ли `accesses` список или дополняет его, и что такое `available_until`: время
  жизни в секундах (по таблице) или Unix-время (по примеру). SDK передаёт значения как есть.

### Чужие публичные ресурсы: `publicResources()` и `anonymous()`

```php
use Voyanara\YandexDisk\YandexDisk;

$public = YandexDisk::anonymous();     // без токена вообще

$public->get('https://yadi.sk/d/AaaBbb1122Ccc');                        // PublicResource
$public->list('https://yadi.sk/d/AaaBbb1122Ccc', path: '/photos');      // содержимое папки
$public->downloadTo('https://yadi.sk/d/AaaBbb1122Ccc', '/photos/1.jpg', 'photo.jpg');
$public->download('https://yadi.sk/d/AaaBbb1122Ccc');                   // StreamInterface
```

Ключ можно передать как публичный ключ или как ссылку. `$disk->publicResources()` делает то же самое с вашим токеном
(он уходит только на `cloud-api.yandex.net`); `anonymous()` токен не использует.

Сохранить чужой публичный файл к себе (нужен токен):

```php
$disk->publicResources()->saveToDisk('https://yadi.sk/d/AaaBbb1122Ccc', name: 'отчёт.pdf', folder: 'disk:/Входящие');
```

По умолчанию файл попадает в папку «Загрузки» под своим именем. SDK ждёт окончания, если Диск сохраняет асинхронно.
Эти методы API (как и настройки доступа) не понимают путей `app:/…`: для них SDK сначала узнаёт настоящий путь
`disk:/Приложения/<имя>/…` (один лишний запрос).

### Асинхронные операции

Копирование, перенос и удаление папок, восстановление из корзины и её очистка на сервере идут как операции. Если API
отвечает 202, SDK опрашивает статус сам: паузы растут от 0,5 до 5 секунд, общее ожидание по умолчанию 10 минут
(`operationTimeout` в `YandexDisk::create()`).

- Операция упала: `OperationFailed`. SDK её не повторяет.
- Время вышло: `OperationTimedOut`. Это не ошибка операции: она может ещё завершиться. В исключении есть `operationHref`:

```php
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;

try {
    $disk->resources()->copy('app:/huge-folder', 'app:/copy');
} catch (OperationTimedOut $e) {
    $disk->operations()->wait($e->operationHref);   // подождать ещё; status() покажет текущее состояние
}
```

`upload()` операций не опрашивает: он возвращает `Stored` или `Accepted`.

## Ошибки

Все сбои при работе с Яндекс Диском наследуют `Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed`.
Ошибки ввода (кривой путь, токен, ссылка) — `Voyanara\YandexDisk\Shared\Domain\InvalidValue`; они бросаются до запроса.

```
YandexDiskFailed
├── ApiRequestFailed (abstract; status, error, description, apiMessage, payload, retryAfter)
│   ├── Unauthorized          401: токен просрочен или отозван
│   ├── NotFound              404
│   ├── Conflict              409: уже существует или нет родительской папки
│   ├── RateLimitExceeded     429
│   ├── InsufficientStorage   507: нет места (файлы в корзине тоже занимают место)
│   ├── UploadLimitExceeded   413, или 423 при месячном лимите трафика загрузки
│   └── ApiError              всё прочее: 400, 403, 412, 423, 5xx...
├── TransportFailed           ответа нет: соединение, DNS, TLS, таймаут клиента
├── UnexpectedResponse        успешный ответ, который нельзя разобрать
├── OperationFailed           асинхронная операция закончилась как failed
└── OperationTimedOut         SDK перестал ждать; операция может ещё завершиться
```

Исключения `ApiRequestFailed` и `TransportFailed` реализуют `OutcomeMayBeUnknown`. После сбоя изменяющего запроса
(copy, move, delete, upload...) он мог всё же выполниться:

```php
use Voyanara\YandexDisk\Shared\Application\Exception\OutcomeMayBeUnknown;
use Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed;

try {
    $disk->resources()->move('app:/a', 'app:/b');
} catch (YandexDiskFailed $e) {
    if ($e instanceof OutcomeMayBeUnknown && $e->isOutcomeUnknown()) {
        // 5xx или обрыв соединения после отправки: сначала проверьте состояние Диска, потом повторяйте
        $moved = $disk->resources()->exists('app:/b');
    }
    throw $e;
}
```

Свойства исключений API (`error`, `description`, `apiMessage`, `payload`) хранят строки сервера как есть: в них
могут быть управляющие символы и пути пользователя, не выводите их без экранирования. Сообщение исключения
очищено и короткое; токена, заголовков и ссылок передачи файлов в нём нет.

`Unauthorized` может прийти внезапно: Яндекс отзывает токены при смене пароля или выходе «со всех устройств».

## Повторы

Политика по умолчанию: `ExponentialBackoff`, 3 попытки, база 0,5 с, потолок 30 с, полный джиттер.

| Запрос | Что повторяется |
|---|---|
| GET, HEAD | 429, 500, 502, 503, 504, сетевые ошибки |
| PUT, POST, PATCH, DELETE | только 429 |
| Загрузка файла | 429, 500, 502, 503, 504 от загрузчика; сетевая ошибка — только с `overwrite: true` и телом, которое можно перемотать. Каждый повтор получает новую ссылку |
| Скачивание | до выдачи тела: заново с новой ссылкой; после — нет |

Никогда не повторяются: 401, 403, 413, 423, 507 и прочие 4xx. `Retry-After` соблюдается как минимум паузы;
если он больше потолка, SDK не засыпает на час, а сразу бросает исключение с `retryAfter`: для 429 это
`RateLimitExceeded`, для 503 — `ApiError` (у него тоже заполнен `retryAfter`).

```php
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;

YandexDisk::create($token, retry: new ExponentialBackoff(maxAttempts: 5, baseDelay: 1.0, maxDelay: 60.0));
YandexDisk::create($token, retry: new NoRetry());   // например, в очереди, где задачи повторяются сами
```

Свою политику можно написать (`RetryPolicy`), паузы можно подменить через `Sleeper`.

## HTTP-клиент и большие файлы

Подойдёт любой PSR-18 клиент: `YandexDisk::create($token, client: $client)`. Без него SDK найдёт клиент сам.

- **Guzzle.** Если клиент не передан, SDK создаёт Guzzle с `connect_timeout` 10 с и детектором зависания (меньше
  1 байта/с в течение 60 с), но без общего таймаута, который обрывал бы большие файлы. Для потоковой загрузки нужно
  расширение **ext-curl**: без него Guzzle читает тело запроса в строку. Скачивание через Guzzle сначала целиком
  сохраняется в `php://temp` (до 2 МБ в памяти, дальше во временный файл), и `download()` возвращается, когда файл
  получен. Память это не съедает, но диск и время нужны.
- **symfony/http-client** (через PSR-18 мост, например `Psr18Client`): `download()` возвращается сразу и отдаёт
  поток. Поставьте опцию `max_redirects => 0`: SDK сам проверяет каждый хост перенаправления, а токен на них
  не отправляет.
- Переданный клиент SDK не меняет: таймауты настройте сами.

Для файлов в гигабайты берите ext-curl или `symfony/http-client`.

## Flysystem

```php
use League\Flysystem\Filesystem;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create(getenv('YANDEX_DISK_TOKEN'));

$filesystem = new Filesystem(new YandexDiskAdapter($disk->resources(), $disk->transfers()));

$filesystem->write('reports/2026-12.csv', $csv);
$stream = $filesystem->readStream('reports/2026-12.csv');
```

Конструктор: `new YandexDiskAdapter(Resources $resources, Transfers $transfers, string|Path $root = 'app:/', bool $trash = false, ?Sleeper $sleeper = null)`.

- `$root` — корень адаптера: все пути Flysystem считаются от него. По умолчанию папка приложения `app:/`.
  Корень всего Диска — `'disk:/'`.
- `$trash` — `true`: `delete()` и `deleteDirectory()` отправляют в корзину вместо удаления навсегда.
- Родительские папки при записи, копировании и переносе создаются автоматически; перезапись файла разрешена.
- Чтение, копирование, перенос и `delete()` сначала проверяют тип (один лишний запрос): папку они не обрабатывают
  как файл, подробности в [отличиях от контракта](#отличия-от-контракта-flysystem).
- Листинг ленивый, страницы по 100 элементов читаются по смещению. Если вы меняете папку больше одной страницы
  во время обхода, соберите листинг заранее: `iterator_to_array($adapter->listContents(...))` или
  `$filesystem->listContents(...)->toArray()`.
- Контрольная сумма: `checksum()` отдаёт md5 по умолчанию, `['checksum_algo' => 'sha256']` даёт sha256.

Отличия от контракта Flysystem — в [отдельном разделе](#отличия-от-контракта-flysystem).

## Laravel

Поддерживаются Laravel 12–13. Пакет подключается автоматически (auto-discovery), `ServiceProvider` вручную
не нужен.

В `.env`:

```dotenv
YANDEX_DISK_TOKEN=...
YANDEX_DISK_ROOT=app:/
```

После этого диск `yandex` уже есть, если вы не объявили свой с таким именем:

```php
use Illuminate\Support\Facades\Storage;

Storage::disk('yandex')->put('reports/2026-12.csv', $csv);
Storage::disk('yandex')->download('reports/2026-12.csv');
```

Токен читается лениво: без него приложение загружается, а ошибка (`MissingToken`) появится при первом обращении
к клиенту или к диску.

### Конфигурация

Файл `config/yandex-disk.php` подключается без публикации. Чтобы изменить его, опубликуйте:

```bash
php artisan vendor:publish --tag=yandex-disk-config
```

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `token` | `env('YANDEX_DISK_TOKEN')` | OAuth-токен |
| `root` | `app:/` (`YANDEX_DISK_ROOT`) | корень диска `yandex`: должен начинаться с `app:/`, `disk:/` или `/`, а голое `backups` отклоняется (оно молча означало бы весь Диск) |
| `trash` | `false` (`YANDEX_DISK_TRASH`) | удалять в корзину, а не навсегда |
| `retry` | `attempts` 3, `base_delay` 0.5, `max_delay` 30 | политика повторов, секунды; `attempts` = 1 отключает повторы. Переменные `YANDEX_DISK_RETRY_ATTEMPTS`, `YANDEX_DISK_RETRY_BASE_DELAY`, `YANDEX_DISK_RETRY_MAX_DELAY` |
| `operation_timeout` | `600` (`YANDEX_DISK_OPERATION_TIMEOUT`) | сколько секунд ждать асинхронную операцию |

### Свои диски

```php
// config/filesystems.php
'disks' => [
    'reports' => [
        'driver' => 'yandex-disk',
        'token'  => env('REPORTS_YANDEX_TOKEN'),   // если не задан, берётся config('yandex-disk.token')
        'root'   => 'app:/reports',
        'trash'  => true,
        'throw'  => true,
    ],
],
```

Параметры диска: `token`, `root`, `trash` (каждый по умолчанию берётся из `config/yandex-disk.php`), а также
`prefix` и `read-only` из Laravel.

- Диск со своим токеном получает свой клиент с теми же повторами и таймаутами; `client()` этого диска работает
  с его токеном. Диску с токеном пакета отдельный клиент не нужен: он берёт общий.
- `prefix` входит в корень: `root` `app:/reports` и `prefix` `2026` дают `app:/reports/2026`. Так же работают
  диски `scoped`:

```php
'tenant' => ['driver' => 'scoped', 'disk' => 'yandex', 'prefix' => 'tenants/1'],
```

  Автоматически добавленный диск `yandex` задаёт `'directory_separator' => '/'`. Если родителем `scoped`-диска
  служит свой диск с драйвером `yandex-disk`, задайте `directory_separator` в нём тоже.

- `'read-only' => true` делает диск только для чтения. Для этого нужен `league/flysystem-read-only`
  (`composer require league/flysystem-read-only`), как для любого диска Laravel; без него будет `LogicException`.
- Токен и `prefix` в конфиг самого адаптера (`dd(Storage::disk('yandex'))`) не попадают.

### SDK из Laravel

```php
Storage::disk('yandex')->client();   // Voyanara\YandexDisk\YandexDisk: доступ к публикациям, корзине, info()
```

Фасад и внедрение зависимостей:

```php
use Voyanara\YandexDisk\Laravel\Facades\YandexDisk;

YandexDisk::info()->freeSpace();
YandexDisk::publications()->publish('app:/reports/2026-12.csv');
```

В контейнере привязаны `YandexDisk` и интерфейсы `Resources`, `Transfers`, `Trash`, `Operations`, `Publications`,
`PublicResources`: просите их в конструкторе.

`YandexDisk` создаётся при первом обращении и дальше один на приложение. Свой PSR-18 клиент: привяжите его в
контейнере под именем `yandex-disk.http_client` (константа `YandexDiskServiceProvider::HTTP_CLIENT`) до первого
обращения к клиенту. Если привязан не PSR-18 клиент, будет `LogicException`.

```php
$this->app->bind('yandex-disk.http_client', fn () => new \GuzzleHttp\Client(['proxy' => 'http://proxy:3128']));
```

### Команда

```bash
php artisan yandex-disk:status
```

Проверяет токен и корень из `config/yandex-disk.php`, то есть клиента пакета (контейнер и фасад). Корень
разбирается как путь: неверный корень даёт ошибку. Команда запрашивает `GET /v1/disk`, поэтому токену нужно право
`cloud_api:disk.info` (или `disk.read`); при 403 она подскажет это. Показывает режим (папка приложения или весь
Диск, по разобранному пути), общее, занятое и свободное место, `max_file_size` и размер корзины.
Диски со своим токеном или корнем не проверяются. Сам токен не выводится.

### Ссылки

`Storage::disk('yandex')->url()` бросает исключение: публичные ссылки на файлы Яндекс Диск не отдаёт «просто так».
Если нужна публичная ссылка, используйте `publications()->publish()`.

Временные ссылки (`temporaryUrl()`) работают только если вы задали, как их строить. Рецепт: подписанный маршрут
вашего приложения, который отдаёт файл.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

Route::get('/yandex-download', fn (Request $request) => Storage::disk('yandex')->download((string) $request->query('path')))
    ->middleware('signed')
    ->name('yandex.download');

Storage::disk('yandex')->buildTemporaryUrlsUsing(
    fn (string $path, \DateTimeInterface $expiration, array $options) => URL::temporarySignedRoute(
        'yandex.download', $expiration, ['path' => $path],
    ),
);

$url = Storage::disk('yandex')->temporaryUrl('reports/2026-12.csv', now()->addMinutes(15));
```

Подпись защищает параметр `path` от подмены.

## Тестирование

`Voyanara\YandexDisk\Testing\InMemoryDisk` реализует `Resources` и `Transfers` в памяти. Исключения и коды ошибок те
же, что у настоящего Диска; одни и те же контрактные тесты прогоняются и против него, и против реального Диска.

```php
use Voyanara\YandexDisk\Testing\InMemoryDisk;

$disk = new InMemoryDisk();
$service = new ReportExporter($disk, $disk);      // принимает Resources и Transfers

$service->export();

self::assertTrue($disk->exists('app:/reports/2026-12.csv'));
self::assertSame($csv, (string) $disk->download('app:/reports/2026-12.csv'));
```

Отличия от настоящего Диска: `disk:/` и `app:/` — два отдельных дерева; корзины нет (`delete()` удаляет сразу);
папку нельзя скачать (настоящий Диск отдаёт zip); MIME-тип и тип файла (`mediaType`) определяются по короткому
списку расширений; `uploadFromUrl()` не поддерживается (бросает `LogicException`).

Для Flysystem: `new Filesystem(new YandexDiskAdapter($disk, $disk))` работает на `InMemoryDisk` целиком.

## Отличия от контракта Flysystem

Адаптер проходит `FilesystemAdapterTestCase`, но Яндекс Диск не умеет некоторых вещей, а в некоторых местах безопаснее
отойти от поведения по умолчанию. Всё это — осознанные отличия:

- **Видимость не поддерживается.** `visibility()` бросает `UnableToRetrieveMetadata`, `setVisibility()` — `UnableToSetVisibility`.
  Параметр `visibility` в конфиге записи игнорируется: адаптер ничего не публикует. Публичная ссылка делается
  только явно, через `publications()`.
- **Удаление навсегда по умолчанию.** `delete()` и `deleteDirectory()` удаляют безвозвратно; с `trash: true`
  (`'trash' => true` в Laravel) отправляют в корзину. Метод `Resources::delete()` в SDK, наоборот, по умолчанию
  отправляет в корзину, как API. Корзина не освобождает место.
- **Корень не удаляется.** `deleteDirectory()` корня (`''`, `'/'`) отклоняется.
- **Тип проверяется заранее** (один лишний запрос на операцию):
  - `read()` и `readStream()` папки дают `UnableToReadFile`, а не zip-архив, как у `Transfers::download()`;
  - `copy()` и `move()` папки, а также на место существующей папки, отклоняются (`UnableToCopyFile`,
    `UnableToMoveFile`): иначе Диск заменил бы папку со всем содержимым файлом;
  - `delete()` папки даёт `UnableToDeleteFile`: для папок есть `deleteDirectory()`. Файл удаляется с проверкой md5
    (если Диск сообщает контрольную сумму), так что удалится именно проверенный файл, а не тот, что появился
    на его месте за это время.
- **Листинг ленивый**, страницы читаются по смещению. Удаление и добавление элементов во время обхода папки
  больше одной страницы (100 элементов) пропускает или повторяет элементы: сначала соберите листинг
  (`iterator_to_array()`, `->toArray()`).
- **Контрольная сумма:** md5 по умолчанию, sha256 по запросу; другие алгоритмы дают `ChecksumAlgoIsNotSupported`.
- **MIME-тип** файла без расширения — `application/octet-stream`.
- **`publicUrl()` и `temporaryUrl()` нет** (в Laravel `url()` бросает исключение, а `temporaryUrl()` настраивается рецептом выше).
- **Запись с ответом 202.** Если загрузчик принял файл (202), но Диск покажет его чуть позже, адаптер ждёт до 10 секунд,
  пока файл появится. Больше нигде SDK такого ожидания не делает.
- Копирование и перенос существующего файла на тот же путь ничего не делают; удаление несуществующего файла или папки — не ошибка.

## Совместимость версий (BC)

Пакет следует [семантическому версионированию](https://semver.org/lang/ru/): в версиях `1.x` публичный API
не ломается, ломающие изменения возможны только в `2.0.0`. Изменения описаны в [CHANGELOG](CHANGELOG.md).

Интерфейсы (`Resources`, `Transfers`, `Trash`, `Operations`, `Publications`, `PublicResources`) нужны, чтобы
**пользоваться** SDK и подменять его в тестах. Свои реализации этих интерфейсов обратной совместимостью
не покрыты: в новые версии в интерфейсы могут добавляться методы. Классы `*\Infrastructure\*` — внутренние.

## Планы

В 1.0 покрыты все 25 методов личного Диска. Дальше, в минорных версиях: OAuth-команда `yandex-disk:token` для
получения токена и параметры доступа прямо в `publish()` (сейчас — отдельным `changeSettings()`).
Позже, по запросам: общие диски (пути `vd:`). Не планируется: админские методы и управление общими дисками.

## Лицензия

MIT. См. [LICENSE](LICENSE). О найденных уязвимостях сообщайте по [SECURITY.md](SECURITY.md).
