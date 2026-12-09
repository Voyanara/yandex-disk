<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use League\Flysystem\AdapterTestUtilities\FilesystemAdapterTestCase;
use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\Visibility;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;

/**
 * The Flysystem adapter contract, run on InMemoryDisk (YandexDiskAdapterTest) and on the real Disk
 * (Tests\Network\LiveFlysystemTest).
 *
 * FilesystemAdapterTestCase marks its tests with docblocks (@test, @dataProvider, @after), which PHPUnit 12+ ignores,
 * so every test is declared again here with attributes; ContractCoverageTest checks that none is missing.
 * Tests that check visibility are replaced by versions without it: Yandex Disk has no visibility (see the adapter).
 */
abstract class FlysystemContract extends FilesystemAdapterTestCase
{
    /**
     * The folder the adapter works in, for example "app:/".
     */
    abstract protected static function root(): string;

    abstract protected static function resources(): Resources;

    abstract protected static function transfers(): Transfers;

    protected static function createFilesystemAdapter(): FilesystemAdapter
    {
        return new YandexDiskAdapter(static::resources(), static::transfers(), static::root());
    }

    #[After]
    #[\Override]
    public function cleanupAdapter(): void
    {
        parent::cleanupAdapter();
    }

    #[Test]
    #[DataProvider('filenameProvider')]
    #[\Override]
    public function writing_and_reading_files_with_special_path(string $path): void
    {
        parent::writing_and_reading_files_with_special_path($path);
    }

    #[Test]
    #[\Override]
    public function fetching_unknown_mime_type_of_a_file(): void
    {
        self::markTestSkipped('Yandex Disk reports application/octet-stream for a file of unknown type (Polygon, 08.12.2026) instead of failing.');
    }

    #[Test]
    #[\Override]
    public function overwriting_a_file(): void
    {
        $this->runScenario(function (): void {
            $this->givenWeHaveAnExistingFile('path.txt', 'contents');
            $adapter = $this->adapter();

            $adapter->write('path.txt', 'new contents', new Config());

            self::assertSame('new contents', $adapter->read('path.txt'));
        });
    }

    #[Test]
    #[\Override]
    public function setting_visibility(): void
    {
        $adapter = $this->adapter();
        $file = Path::fromString(static::root())->child('path.txt');
        $adapter->write('path.txt', 'contents', new Config([Config::OPTION_VISIBILITY => Visibility::PUBLIC]));

        self::assertFalse(static::resources()->get($file)->isPublished, 'The visibility option must never publish a file.');

        try {
            $adapter->setVisibility('path.txt', Visibility::PUBLIC);
            self::fail('Setting the visibility must fail.');
        } catch (UnableToSetVisibility) {
        }

        try {
            $adapter->visibility('path.txt');
            self::fail('Reading the visibility must fail.');
        } catch (UnableToRetrieveMetadata) {
        }

        self::assertFalse(static::resources()->get($file)->isPublished);
    }

    #[Test]
    #[\Override]
    public function copying_a_file(): void
    {
        $this->runScenario(function (): void {
            $adapter = $this->adapter();
            $adapter->write('source.txt', 'contents to be copied', new Config([Config::OPTION_VISIBILITY => Visibility::PUBLIC]));

            $adapter->copy('source.txt', 'destination.txt', new Config());

            self::assertTrue($adapter->fileExists('source.txt'));
            self::assertTrue($adapter->fileExists('destination.txt'));
            self::assertSame('text/plain', $adapter->mimeType('destination.txt')->mimeType());
            self::assertSame('contents to be copied', $adapter->read('destination.txt'));
        });
    }

    #[Test]
    #[\Override]
    public function copying_a_file_again(): void
    {
        $this->runScenario(function (): void {
            $adapter = $this->adapter();
            $adapter->write('source.txt', 'contents to be copied', new Config([Config::OPTION_VISIBILITY => Visibility::PUBLIC]));

            $adapter->copy('source.txt', 'destination.txt', new Config());

            self::assertTrue($adapter->fileExists('source.txt'));
            self::assertTrue($adapter->fileExists('destination.txt'));
            self::assertSame('contents to be copied', $adapter->read('destination.txt'));
        });
    }

    #[Test]
    #[\Override]
    public function moving_a_file(): void
    {
        $this->runScenario(function (): void {
            $adapter = $this->adapter();
            $adapter->write('source.txt', 'contents to be copied', new Config([Config::OPTION_VISIBILITY => Visibility::PUBLIC]));

            $adapter->move('source.txt', 'destination.txt', new Config());

            self::assertFalse($adapter->fileExists('source.txt'), 'After moving a file should no longer exist in the original location.');
            self::assertTrue($adapter->fileExists('destination.txt'), 'After moving, a file should be present at the new location.');
            self::assertSame('text/plain', $adapter->mimeType('destination.txt')->mimeType());
            self::assertSame('contents to be copied', $adapter->read('destination.txt'));
        });
    }

    #[Test]
    #[\Override]
    public function writing_and_reading_with_string(): void
    {
        parent::writing_and_reading_with_string();
    }

    #[Test]
    #[\Override]
    public function writing_a_file_with_a_stream(): void
    {
        parent::writing_a_file_with_a_stream();
    }

    #[Test]
    #[\Override]
    public function writing_a_file_with_an_empty_stream(): void
    {
        parent::writing_a_file_with_an_empty_stream();
    }

    #[Test]
    #[\Override]
    public function listing_a_directory_named_0(): void
    {
        parent::listing_a_directory_named_0();
    }

    #[Test]
    #[\Override]
    public function reading_a_file(): void
    {
        parent::reading_a_file();
    }

    #[Test]
    #[\Override]
    public function reading_a_file_with_a_stream(): void
    {
        parent::reading_a_file_with_a_stream();
    }

    #[Test]
    #[\Override]
    public function a_file_exists_only_when_it_is_written_and_not_deleted(): void
    {
        parent::a_file_exists_only_when_it_is_written_and_not_deleted();
    }

    #[Test]
    #[\Override]
    public function listing_contents_shallow(): void
    {
        parent::listing_contents_shallow();
    }

    #[Test]
    #[\Override]
    public function checking_if_a_non_existing_directory_exists(): void
    {
        parent::checking_if_a_non_existing_directory_exists();
    }

    #[Test]
    #[\Override]
    public function checking_if_a_directory_exists_after_writing_a_file(): void
    {
        parent::checking_if_a_directory_exists_after_writing_a_file();
    }

    #[Test]
    #[\Override]
    public function checking_if_a_directory_exists_after_creating_it(): void
    {
        parent::checking_if_a_directory_exists_after_creating_it();
    }

    #[Test]
    #[\Override]
    public function listing_contents_recursive(): void
    {
        parent::listing_contents_recursive();
    }

    #[Test]
    #[\Override]
    public function fetching_file_size(): void
    {
        parent::fetching_file_size();
    }

    #[Test]
    #[\Override]
    public function fetching_file_size_of_a_directory(): void
    {
        parent::fetching_file_size_of_a_directory();
    }

    #[Test]
    #[\Override]
    public function fetching_file_size_of_non_existing_file(): void
    {
        parent::fetching_file_size_of_non_existing_file();
    }

    #[Test]
    #[\Override]
    public function fetching_last_modified_of_non_existing_file(): void
    {
        parent::fetching_last_modified_of_non_existing_file();
    }

    #[Test]
    #[\Override]
    public function fetching_visibility_of_non_existing_file(): void
    {
        parent::fetching_visibility_of_non_existing_file();
    }

    #[Test]
    #[\Override]
    public function fetching_the_mime_type_of_an_svg_file(): void
    {
        parent::fetching_the_mime_type_of_an_svg_file();
    }

    #[Test]
    #[\Override]
    public function fetching_mime_type_of_non_existing_file(): void
    {
        parent::fetching_mime_type_of_non_existing_file();
    }

    #[Test]
    #[\Override]
    public function listing_a_toplevel_directory(): void
    {
        parent::listing_a_toplevel_directory();
    }

    #[Test]
    #[\Override]
    public function writing_and_reading_with_streams(): void
    {
        parent::writing_and_reading_with_streams();
    }

    #[Test]
    #[\Override]
    public function setting_visibility_on_a_file_that_does_not_exist(): void
    {
        parent::setting_visibility_on_a_file_that_does_not_exist();
    }

    #[Test]
    #[\Override]
    public function copying_a_file_that_does_not_exist(): void
    {
        parent::copying_a_file_that_does_not_exist();
    }

    #[Test]
    #[\Override]
    public function file_exists_on_directory_is_false(): void
    {
        parent::file_exists_on_directory_is_false();
    }

    #[Test]
    #[\Override]
    public function directory_exists_on_file_is_false(): void
    {
        parent::directory_exists_on_file_is_false();
    }

    #[Test]
    #[\Override]
    public function reading_a_file_that_does_not_exist(): void
    {
        parent::reading_a_file_that_does_not_exist();
    }

    #[Test]
    #[\Override]
    public function moving_a_file_that_does_not_exist(): void
    {
        parent::moving_a_file_that_does_not_exist();
    }

    #[Test]
    #[\Override]
    public function trying_to_delete_a_non_existing_file(): void
    {
        parent::trying_to_delete_a_non_existing_file();
    }

    #[Test]
    #[\Override]
    public function checking_if_files_exist(): void
    {
        parent::checking_if_files_exist();
    }

    #[Test]
    #[\Override]
    public function fetching_last_modified(): void
    {
        parent::fetching_last_modified();
    }

    #[Test]
    #[\Override]
    public function failing_to_read_a_non_existing_file_into_a_stream(): void
    {
        parent::failing_to_read_a_non_existing_file_into_a_stream();
    }

    #[Test]
    #[\Override]
    public function failing_to_read_a_non_existing_file(): void
    {
        parent::failing_to_read_a_non_existing_file();
    }

    #[Test]
    #[\Override]
    public function creating_a_directory(): void
    {
        parent::creating_a_directory();
    }

    #[Test]
    #[\Override]
    public function copying_a_file_with_collision(): void
    {
        parent::copying_a_file_with_collision();
    }

    #[Test]
    #[\Override]
    public function moving_a_file_with_collision(): void
    {
        parent::moving_a_file_with_collision();
    }

    #[Test]
    #[\Override]
    public function copying_a_file_with_same_destination(): void
    {
        parent::copying_a_file_with_same_destination();
    }

    #[Test]
    #[\Override]
    public function moving_a_file_with_same_destination(): void
    {
        parent::moving_a_file_with_same_destination();
    }

    #[Test]
    #[\Override]
    public function generating_a_public_url(): void
    {
        parent::generating_a_public_url();
    }

    #[Test]
    #[\Override]
    public function generating_a_temporary_url(): void
    {
        parent::generating_a_temporary_url();
    }

    #[Test]
    #[\Override]
    public function get_checksum(): void
    {
        parent::get_checksum();
    }

    #[Test]
    #[\Override]
    public function cannot_get_checksum_for_non_existent_file(): void
    {
        parent::cannot_get_checksum_for_non_existent_file();
    }

    #[Test]
    #[\Override]
    public function cannot_get_checksum_for_directory(): void
    {
        parent::cannot_get_checksum_for_directory();
    }
}
