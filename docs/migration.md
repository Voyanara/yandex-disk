# Переход с arhitector/yandex и s00d/yandex

[English](migration.en.md)

Гайд для тех, кто сейчас использует `arhitector/yandex` (классы `Arhitector\Yandex\Disk`, `Disk\Resource\Closed`
и т. д.), его форк `s00d/yandex` или старый адаптер `arhitector/yandex-disk-flysystem` (Flysystem v1).

## Нужен ли переход

Честно: если вам нужно только, чтобы код работал на PHP 8.4, хватит `s00d/yandex`: он ставится на 8.4,
API прежнее, переписывать ничего не придётся.

Переходите на `voyanara/yandex-disk`, если вам нужно:

- `Storage::disk('yandex')` в Laravel 12–13 и адаптер Flysystem v3 (старый адаптер работает только с Flysystem v1);
- загрузка и скачивание больших файлов потоком, без чтения в память;
- повторы при 429 и ожидание асинхронных операций из коробки;
- типизированные объекты вместо массивов и понятные исключения (`NotFound`, `Conflict`, `RateLimitExceeded`...);
- защита токена: он уходит только на `cloud-api.yandex.net`;
- любой PSR-18 клиент вместо жёстко зашитого.

Слоя совместимости нет и не будет: код придётся переписать. Объём обычно невелик: методов немного, они
соответствуют методам REST API.

## Что меняется в целом

- **Требования:** PHP 8.4+ (старый пакет — PHP 5.6+/7). Только REST API, WebDAV нет.
- **Объекты вместо одного «Resource».** Вместо `Closed`-ресурса с методами на все случаи — три группы:
  `resources()` (метаданные, папки, копирование), `transfers()` (содержимое), `trash()`; плюс `publications()`
  и `publicResources()`.
- **Пути.** Те же `disk:/...` и `app:/...`; `/a` и `a` означают `disk:/a`.
- **Блокировка.** Копирование, перенос и удаление папок ждут завершения сами, ручного опроса операций не нужно.
- **Ошибки.** Исключения наследуют `YandexDiskFailed`. Проверка «есть ли такое» — `exists()`, а не перехват исключений.
- **Удаление.** `delete()` по умолчанию отправляет в корзину (как API); навсегда — `permanently: true`.

## Таблица соответствия

Правая колонка точна: она взята из кода этого пакета. Левая колонка записана по памяти о публичном API
`arhitector/yandex` 1.x и может отличаться в вашей версии или в форке: сверяйтесь со своим кодом.

| Было (`arhitector/yandex`) | Стало (`voyanara/yandex-disk`) |
|---|---|
| `$disk = new Disk($token)` | `$disk = YandexDisk::create($token)` |
| `$disk->getTotalSpace()` | `$disk->info()->totalSpace` |
| `$disk->getUsedSpace()` | `$disk->info()->usedSpace` |
| `$disk->getFreeSpace()` (разность) | `$disk->info()->freeSpace()` |
| `$disk->getTrashSize()` | `$disk->info()->trashSize` |
| `$disk->getResource('disk:/a.txt')` (метаданные) | `$disk->resources()->get('disk:/a.txt')` |
| `$resource->has()` | `$disk->resources()->exists('disk:/a.txt')` |
| `$disk->getResources($limit, $offset)` / `$folder->items` | `$disk->resources()->list('disk:/folder')` (ленивый обход, страницы сами) |
| `$resource->create()` для папки | `$disk->resources()->createFolder('disk:/dir', recursive: true)` |
| `$resource->upload($localPath, $overwrite)` | `$disk->transfers()->upload('disk:/a.txt', fopen($localPath, 'rb'), overwrite: true)` |
| `$resource->download($localPath, $overwrite)` | `$disk->transfers()->downloadTo('disk:/a.txt', $localPath)` (поток: `download()`) |
| `$resource->copy($path, $overwrite)` | `$disk->resources()->copy($from, $to, overwrite: true)` |
| `$resource->move($path, $overwrite)` | `$disk->resources()->move($from, $to, overwrite: true)` |
| `$resource->delete($permanently)` | `$disk->resources()->delete($path, permanently: true)` |
| `$resource->publish()` | `$disk->publications()->publish($path)` (`->publicUrl`) |
| `$resource->unpublish()` | `$disk->publications()->unpublish($path)` |
| список опубликованных | `$disk->publications()->list()` |
| `$disk->getTrashResources()` | `$disk->trash()->list()` |
| `$trashResource->restore($name, $overwrite)` | `$disk->trash()->restore($trashPath, name: $name, overwrite: $overwrite)` |
| `$trashResource->delete()` | `$disk->trash()->delete($trashPath)` |
| `$disk->cleanTrash()` | `$disk->trash()->clear()` |
| публичный ресурс по ключу (`Opened`) | `YandexDisk::anonymous()->get($key)`, `->list()`, `->downloadTo()` |
| ожидание операции вручную | не нужно; при таймауте `$disk->operations()->wait($e->operationHref)` |
| `catch (NotFoundException)` и т. п. | `catch (NotFound)`; все ошибки: `catch (YandexDiskFailed)` |

Что в старом пакете есть, а в 0.1 пока нет (план 0.2): загрузка по URL (upload-ext), сохранение публичного ресурса
к себе (save-to-disk), список файлов по типу и последние загруженные, `custom_properties`, управление доступом,
OAuth-хелперы. Если вам что-то из этого нужно сразу, напишите в issue: это поднимет пункт в 0.1.

### Пример

Было (схематично):

```php
$disk = new Arhitector\Yandex\Disk($token);
$resource = $disk->getResource('disk:/reports/a.csv');
if (!$resource->has()) {
    $resource->upload(__DIR__ . '/a.csv');
}
$resource->download(__DIR__ . '/copy.csv', true);
```

Стало:

```php
$disk = Voyanara\YandexDisk\YandexDisk::create($token);
if (!$disk->resources()->exists('disk:/reports/a.csv')) {
    $disk->transfers()->upload('disk:/reports/a.csv', fopen(__DIR__ . '/a.csv', 'rb'));
}
$disk->transfers()->downloadTo('disk:/reports/a.csv', __DIR__ . '/copy.csv');
```

Родительская папка при загрузке должна существовать: при необходимости вызовите
`resources()->createFolder($folder, recursive: true)`.

## Старый адаптер Flysystem v1 → наш адаптер

`arhitector/yandex-disk-flysystem` работает с Flysystem v1. Наш адаптер — для Flysystem v3 (3.25.1+). Если вы
переходите и с Flysystem v1 на v3, то это два шага: обновить Flysystem (см. его гайд по переходу) и заменить адаптер.

```php
use League\Flysystem\Filesystem;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create($token);
$filesystem = new Filesystem(new YandexDiskAdapter($disk->resources(), $disk->transfers(), root: 'disk:/'));
```

Обратите внимание:

- **Корень.** По умолчанию корень адаптера `app:/` (папка приложения). Если старый адаптер работал со всем Диском,
  передайте `root: 'disk:/'` (или нужную подпапку) и токен с правами `disk.read`/`disk.write`.
- **Видимость не поддерживается:** `setVisibility()`/`visibility()` бросают исключения, параметр `visibility`
  игнорируется, адаптер ничего не публикует. Если вы публиковали файлы через видимость, используйте
  `$disk->publications()->publish()`.
- **Удаление навсегда** по умолчанию; `trash: true` отправляет в корзину.
- Остальные отличия: [README, раздел «Отличия от контракта Flysystem»](../README.md#отличия-от-контракта-flysystem).

Оба пакета можно держать установленными рядом на время миграции: ядро `voyanara/yandex-disk` не конфликтует
со старым адаптером на Flysystem v1; сам наш адаптер требует Flysystem 3.

### Laravel

Вместо ручной регистрации драйвера `Storage::extend(...)` задайте `YANDEX_DISK_TOKEN` и пользуйтесь
`Storage::disk('yandex')`. Свои диски — `'driver' => 'yandex-disk'` в `config/filesystems.php`:
[README, раздел Laravel](../README.md#laravel).

## Чек-лист

1. `composer require voyanara/yandex-disk` (нужен PHP 8.4+).
2. Токен: тот же OAuth-токен подойдёт, если права прежние.
3. Замените вызовы по таблице; пути оставьте как есть.
4. Замените ловлю исключений: `NotFound`, `Conflict`, `YandexDiskFailed`.
5. Замените адаптер Flysystem; проверьте корень, видимость и удаление.
6. Прогоните тесты на `InMemoryDisk`: [README, раздел «Тестирование»](../README.md#тестирование).
7. Удалите `arhitector/yandex` / `s00d/yandex`.
