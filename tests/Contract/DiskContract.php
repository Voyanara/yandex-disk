<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Contract;

use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;

/**
 * What every implementation of Resources and Transfers must do: checked against InMemoryDisk always and against the
 * real Disk in the Network suite. Assertions use names, not full paths: the real Disk answers
 * "disk:/Приложения/<app>/…" for "app:/…".
 */
abstract class DiskContract extends TestCase
{
    private Path $root;

    abstract protected function resources(): Resources;

    abstract protected function transfers(): Transfers;

    /**
     * A folder used only by this test: created in setUp, deleted for good in tearDown.
     */
    abstract protected function base(): Path;

    protected function setUp(): void
    {
        $this->root = $this->base();
        $this->resources()->createFolder($this->root, recursive: true);
    }

    protected function tearDown(): void
    {
        // A test skipped in setUp (no token for the real Disk) has no folder and maybe no client.
        if (!isset($this->root)) {
            return;
        }

        if ($this->resources()->exists($this->root)) {
            $this->resources()->delete($this->root, permanently: true);
        }
    }

    public function test_creates_a_folder(): void
    {
        $this->resources()->createFolder(self::at('docs'));

        $folder = $this->resources()->get(self::at('docs'));
        self::assertTrue($folder->isFolder());
        self::assertSame('docs', $folder->name);
        self::assertTrue($this->resources()->exists(self::at('docs')));
    }

    public function test_an_existing_folder_is_a_conflict(): void
    {
        $this->resources()->createFolder(self::at('docs'));

        try {
            $this->resources()->createFolder(self::at('docs'));
            self::fail('Expected Conflict');
        } catch (Conflict $e) {
            self::assertSame('DiskPathPointsToExistentDirectoryError', $e->error);
        }
    }

    public function test_a_missing_parent_is_a_conflict(): void
    {
        try {
            $this->resources()->createFolder(self::at('no/parent'));
            self::fail('Expected Conflict');
        } catch (Conflict $e) {
            self::assertSame('DiskPathDoesntExistsError', $e->error);
        }
    }

    public function test_creates_missing_parents_when_asked(): void
    {
        $this->resources()->createFolder(self::at('a/b/c'), recursive: true);
        $this->resources()->createFolder(self::at('a/b/c'), recursive: true);

        self::assertTrue($this->resources()->get(self::at('a/b/c'))->isFolder());
    }

    public function test_uploads_and_downloads_a_file(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('hello, disk'));

        $file = $this->resources()->get(self::at('a.txt'));
        self::assertTrue($file->isFile());
        self::assertSame(11, $file->size);
        self::assertSame(md5('hello, disk'), $file->md5);
        self::assertSame(hash('sha256', 'hello, disk'), $file->sha256);
        self::assertSame('text/plain', $file->mimeType);
        self::assertSame('hello, disk', (string) $this->transfers()->download(self::at('a.txt')));
    }

    public function test_downloads_into_a_resource(): void
    {
        $this->transfers()->upload(self::at('a.bin'), Stream::create(str_repeat("\x00\xFF", 1000)));
        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);

        self::assertSame(2000, $this->transfers()->downloadTo(self::at('a.bin'), $target));
        rewind($target);
        self::assertSame(str_repeat("\x00\xFF", 1000), stream_get_contents($target));
    }

    public function test_an_existing_file_is_kept_without_overwrite(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('first'));

        try {
            $this->transfers()->upload(self::at('a.txt'), Stream::create('second'));
            self::fail('Expected Conflict');
        } catch (Conflict) {
            self::assertSame('first', (string) $this->transfers()->download(self::at('a.txt')));
        }
    }

    public function test_overwrites_when_asked(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('first'));
        $this->transfers()->upload(self::at('a.txt'), Stream::create('second'), overwrite: true);

        self::assertSame('second', (string) $this->transfers()->download(self::at('a.txt')));
    }

    public function test_uploading_into_a_missing_folder_is_a_conflict(): void
    {
        $this->expectException(Conflict::class);

        $this->transfers()->upload(self::at('missing/a.txt'), Stream::create('x'));
    }

    public function test_lists_folders_first_then_files(): void
    {
        $this->transfers()->upload(self::at('b.txt'), Stream::create('b'));
        $this->resources()->createFolder(self::at('z-folder'));
        $this->transfers()->upload(self::at('a.txt'), Stream::create('a'));

        $names = array_map(static fn(DiskResource $item): string => $item->name, [...$this->resources()->list($this->root, ResourceSort::Name)]);

        self::assertSame(['z-folder', 'a.txt', 'b.txt'], $names);
    }

    public function test_lists_every_item_page_by_page(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->transfers()->upload(self::at($name . '.txt'), Stream::create($name));
        }

        self::assertCount(3, iterator_to_array($this->resources()->list($this->root, ResourceSort::Name, pageSize: 2)));
    }

    public function test_a_file_lists_nothing(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('a'));

        self::assertSame([], [...$this->resources()->list(self::at('a.txt'))]);
    }

    public function test_copies_a_file(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('copy me'));

        $this->resources()->copy(self::at('a.txt'), self::at('b.txt'));

        self::assertSame('copy me', (string) $this->transfers()->download(self::at('b.txt')));
        self::assertTrue($this->resources()->exists(self::at('a.txt')));
    }

    public function test_copies_a_folder_with_its_contents(): void
    {
        $this->resources()->createFolder(self::at('dir/sub'), recursive: true);
        $this->transfers()->upload(self::at('dir/sub/a.txt'), Stream::create('deep'));

        $this->resources()->copy(self::at('dir'), self::at('dir-copy'));

        self::assertSame('deep', (string) $this->transfers()->download(self::at('dir-copy/sub/a.txt')));
    }

    public function test_copying_onto_an_existing_file_is_a_conflict(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('a'));
        $this->transfers()->upload(self::at('b.txt'), Stream::create('b'));

        $this->expectException(Conflict::class);

        $this->resources()->copy(self::at('a.txt'), self::at('b.txt'));
    }

    public function test_moves_a_file(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('move me'));

        $this->resources()->move(self::at('a.txt'), self::at('b.txt'));

        self::assertFalse($this->resources()->exists(self::at('a.txt')));
        self::assertSame('move me', (string) $this->transfers()->download(self::at('b.txt')));
    }

    public function test_moves_over_an_existing_file_when_asked(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('new'));
        $this->transfers()->upload(self::at('b.txt'), Stream::create('old'));

        $this->resources()->move(self::at('a.txt'), self::at('b.txt'), overwrite: true);

        self::assertSame('new', (string) $this->transfers()->download(self::at('b.txt')));
    }

    public function test_deletes_for_good(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('a'));

        $this->resources()->delete(self::at('a.txt'), permanently: true);

        self::assertFalse($this->resources()->exists(self::at('a.txt')));
    }

    public function test_deletes_a_folder_with_its_contents(): void
    {
        $this->resources()->createFolder(self::at('dir'));
        $this->transfers()->upload(self::at('dir/a.txt'), Stream::create('a'));

        $this->resources()->delete(self::at('dir'), permanently: true);

        self::assertFalse($this->resources()->exists(self::at('dir')));
    }

    public function test_a_missing_resource_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->resources()->get(self::at('missing.txt'));
    }

    public function test_deleting_a_missing_resource_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->resources()->delete(self::at('missing.txt'), permanently: true);
    }

    public function test_downloading_a_missing_file_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->transfers()->download(self::at('missing.txt'));
    }

    public function test_sets_and_removes_custom_properties(): void
    {
        $this->transfers()->upload(self::at('a.txt'), Stream::create('a'));

        $this->resources()->setCustomProperties(self::at('a.txt'), ['project' => 'alpha', 'stage' => '1']);
        $changed = $this->resources()->setCustomProperties(self::at('a.txt'), ['stage' => '2', 'project' => null, 'owner' => 'ops']);

        self::assertSame(['owner' => 'ops', 'stage' => '2'], $this->sorted($changed->customProperties));
        self::assertSame(['owner' => 'ops', 'stage' => '2'], $this->sorted($this->resources()->get(self::at('a.txt'))->customProperties));
    }

    public function test_setting_properties_of_a_missing_resource_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->resources()->setCustomProperties(self::at('missing.txt'), ['a' => '1']);
    }

    public function test_lists_all_files_flat(): void
    {
        // The list is sorted by name and holds the whole Disk (or the application folder): names starting with "!"
        // come first, and a Disk too big to find them in three pages does not make the test read all of it.
        $top = '!yd-sdk-' . bin2hex(random_bytes(3)) . '-top.txt';
        $deep = '!yd-sdk-' . bin2hex(random_bytes(3)) . '-deep.png';
        $this->resources()->createFolder(self::at('sub'));
        $this->transfers()->upload(self::at($top), Stream::create('t'));
        $this->transfers()->upload(self::at('sub/' . $deep), Stream::create("\x89PNG"));

        $names = [];
        foreach ($this->resources()->files(pageSize: 1000) as $file) {
            self::assertTrue($file->isFile());
            $names[] = $file->name;
            if (\in_array($top, $names, true) && \in_array($deep, $names, true)) {
                break;
            }

            if (\count($names) >= 3000) {
                self::markTestIncomplete('The Disk has too many files to find the uploaded ones in the first 3000.');
            }
        }

        self::assertContains($top, $names);
        self::assertContains($deep, $names);
    }

    public function test_lists_the_last_uploaded_files_newest_first(): void
    {
        $this->transfers()->upload(self::at('first.txt'), Stream::create('1'));
        $this->transfers()->upload(self::at('second.txt'), Stream::create('2'));

        $names = array_map(static fn(DiskResource $file): string => $file->name, $this->resources()->lastUploaded(2));

        self::assertSame(['second.txt', 'first.txt'], $names);
    }

    /**
     * @param array<array-key, scalar|null> $properties
     *
     * @return array<array-key, scalar|null>
     */
    private function sorted(array $properties): array
    {
        ksort($properties);

        return $properties;
    }

    protected function at(string $relative): Path
    {
        return $this->root->child($relative);
    }
}
