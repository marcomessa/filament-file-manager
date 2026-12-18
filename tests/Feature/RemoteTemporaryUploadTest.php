<?php

namespace MmesDesign\FilamentFileManager\Tests\Feature;

use App\Models\User;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use MmesDesign\FilamentFileManager\Livewire\FileManager;
use MmesDesign\FilamentFileManager\Services\FileManagerService;
use MmesDesign\FilamentFileManager\Services\FileTypeResolver;
use MmesDesign\FilamentFileManager\Services\ThumbnailService;
use MmesDesign\FilamentFileManager\Support\PathSanitizer;
use Tests\TestCase;

/**
 * Uploads whose Livewire temporary file lives on S3 (direct browser-to-bucket uploads).
 *
 * The temporary disk is a real S3 adapter whose client never reaches the network:
 * every command is recorded and answered by a stub handler.
 */
class RemoteTemporaryUploadTest extends TestCase
{
    use RefreshDatabase;

    private const TEMPORARY_FILE_CONTENTS = 'RIFF-fake-wav-bytes';

    /** @var list<array{name: string, params: array<string, mixed>}> */
    private array $s3Commands = [];

    private bool $temporaryObjectExists = true;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_s3_temporary_file_is_streamed_to_a_different_disk(): void
    {
        $this->useS3TemporaryDisk();
        $file = $this->s3TemporaryFile('session.wav');

        $path = $this->freeService()->upload('public', 'audio', $file);

        $this->assertSame('audio/session.wav', $path);
        $this->assertSame(self::TEMPORARY_FILE_CONTENTS, Storage::disk('public')->get('audio/session.wav'));
        $this->assertSame(['GetObject'], $this->s3CommandNames());
        $this->assertSame('livewire-tmp/'.$file->getFilename(), $this->s3Command('GetObject')['Key']);
    }

    public function test_s3_temporary_file_is_stored_with_a_custom_filename(): void
    {
        $this->useS3TemporaryDisk();

        $path = $this->freeService()->upload('public', '', $this->s3TemporaryFile('session.wav'), 'master.wav');

        $this->assertSame('master.wav', $path);
        Storage::disk('public')->assertExists('master.wav');
    }

    public function test_s3_temporary_upload_invalidates_the_directory_cache(): void
    {
        $this->useS3TemporaryDisk();
        $service = $this->freeService();
        $service->listDirectory('public');
        $this->assertTrue(Cache::has('fml:public:v0::name:asc'));

        $service->upload('public', '', $this->s3TemporaryFile('session.wav'));

        $this->assertFalse(Cache::has('fml:public:v0::name:asc'));
        $this->assertSame('session.wav', $service->listDirectory('public')->files[0]->name);
    }

    public function test_s3_temporary_file_is_moved_server_side_when_destination_is_the_same_disk(): void
    {
        $this->useS3TemporaryDisk();
        $file = $this->s3TemporaryFile('session.wav');

        $path = $this->remoteEnabledService()->upload(FileUploadConfiguration::disk(), 'audio', $file);

        $this->assertSame('audio/session.wav', $path);

        $copy = $this->s3Command('CopyObject');
        $this->assertSame('uploads', $copy['Bucket']);
        $this->assertSame('audio/session.wav', $copy['Key']);
        $this->assertStringEndsWith('uploads/livewire-tmp/'.$file->getFilename(), rawurldecode($copy['CopySource']));
        $this->assertSame('private', $copy['ACL']);
        $this->assertSame('livewire-tmp/'.$file->getFilename(), $this->s3Command('DeleteObject')['Key']);

        $this->assertNotContains('GetObject', $this->s3CommandNames(), 'The file must not be downloaded by PHP.');
        $this->assertNotContains('PutObject', $this->s3CommandNames(), 'The file must not be uploaded by PHP.');
        $this->assertNotContains('GetObjectAcl', $this->s3CommandNames());
    }

    public function test_same_disk_move_applies_the_disk_default_visibility(): void
    {
        $this->useS3TemporaryDisk(['visibility' => 'public']);

        $this->remoteEnabledService()->upload(FileUploadConfiguration::disk(), '', $this->s3TemporaryFile('cover.jpg'));

        $this->assertSame('public-read', $this->s3Command('CopyObject')['ACL']);
    }

    public function test_same_disk_move_respects_the_disk_root(): void
    {
        $this->useS3TemporaryDisk(['root' => 'tenant-a']);
        $file = $this->s3TemporaryFile('session.wav');

        $path = $this->remoteEnabledService()->upload(FileUploadConfiguration::disk(), 'audio', $file);

        $this->assertSame('audio/session.wav', $path);
        $this->assertSame('tenant-a/audio/session.wav', $this->s3Command('CopyObject')['Key']);
        $this->assertStringEndsWith(
            'uploads/tenant-a/livewire-tmp/'.$file->getFilename(),
            rawurldecode($this->s3Command('CopyObject')['CopySource']),
        );
        $this->assertSame('tenant-a/livewire-tmp/'.$file->getFilename(), $this->s3Command('DeleteObject')['Key']);
    }

    public function test_free_service_still_rejects_a_remote_destination(): void
    {
        $this->useS3TemporaryDisk();
        $file = $this->s3TemporaryFile('session.wav');

        try {
            $this->freeService()->upload(FileUploadConfiguration::disk(), '', $file);
            $this->fail('The free service must not write to a remote disk.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Pro version', $e->getMessage());
        }

        $this->assertSame([], $this->s3CommandNames());
    }

    public function test_denied_extension_is_rejected_before_touching_the_temporary_disk(): void
    {
        $this->useS3TemporaryDisk();
        $file = $this->s3TemporaryFile('shell.php');

        try {
            $this->freeService()->upload('public', '', $file);
            $this->fail('A denied extension must be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                __('filament-file-manager::file-manager.messages.file_type_not_allowed', ['name' => 'shell.php']),
                $e->getMessage(),
            );
        }

        $this->assertSame([], $this->s3CommandNames());
        Storage::disk('public')->assertMissing('shell.php');
    }

    public function test_missing_s3_temporary_file_fails_instead_of_reporting_success(): void
    {
        $this->useS3TemporaryDisk();
        $this->temporaryObjectExists = false;
        $file = $this->s3TemporaryFile('session.wav');

        try {
            $this->freeService()->upload('public', '', $file);
            $this->fail('An unreadable temporary file must not be reported as uploaded.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Unable to read the temporary upload', $e->getMessage());
        }

        Storage::disk('public')->assertMissing('session.wav');
    }

    public function test_local_temporary_file_keeps_using_the_original_code_path(): void
    {
        Storage::fake(FileUploadConfiguration::disk());
        $temporaryPath = FileUploadConfiguration::storeTemporaryFile(
            UploadedFile::fake()->createWithContent('notes.txt', 'local contents'),
            FileUploadConfiguration::disk(),
        );
        $file = TemporaryUploadedFile::createFromLivewire(basename($temporaryPath));

        $service = new class(app(PathSanitizer::class), app(FileTypeResolver::class), app(ThumbnailService::class)) extends FileManagerService
        {
            protected function storeRemoteTemporaryUpload(string $disk, string $directory, TemporaryUploadedFile $file, string $name): string
            {
                throw new \LogicException('The remote branch must not run for a local temporary disk.');
            }
        };

        $path = $service->upload('public', 'docs', $file);

        $this->assertSame('docs/notes.txt', $path);
        $this->assertSame('local contents', Storage::disk('public')->get('docs/notes.txt'));
        Storage::disk(FileUploadConfiguration::disk())->assertExists($temporaryPath);
    }

    public function test_upload_action_stores_files_from_the_local_temporary_disk(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(FileManager::class)
            ->callAction('uploadFiles', data: [
                'files' => [UploadedFile::fake()->createWithContent('notes.txt', 'local contents')],
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('local contents', Storage::disk('public')->get('notes.txt'));
    }

    public function test_upload_error_limit_ignores_php_ini_when_uploading_straight_to_s3(): void
    {
        config([
            'filesystems.disks.s3-direct' => ['driver' => 's3'],
            'livewire.temporary_file_upload.disk' => 's3-direct',
            'filament-file-manager.max_upload_size' => 5_000_000_000,
        ]);
        $this->actingAs(User::factory()->create());

        $instance = Livewire::test(FileManager::class)->instance();
        $method = new \ReflectionMethod($instance, 'getEffectiveUploadLimit');

        $this->assertSame(5_000_000_000, $method->invoke($instance));
    }

    /**
     * Replace Livewire's temporary disk with an S3 disk backed by a stub client.
     *
     * @param  array<string, mixed>  $config
     */
    private function useS3TemporaryDisk(array $config = []): void
    {
        $disk = FileUploadConfiguration::disk();

        config(["filesystems.disks.{$disk}" => array_merge([
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'us-east-1',
            'bucket' => 'uploads',
            'throw' => false,
        ], $config)]);

        Storage::forgetDisk($disk);

        Storage::disk($disk)->getClient()->getHandlerList()->setHandler(
            function (CommandInterface $command): PromiseInterface {
                $this->s3Commands[] = ['name' => $command->getName(), 'params' => $command->toArray()];

                if ($command->getName() === 'GetObject' && ! $this->temporaryObjectExists) {
                    return Create::rejectionFor(new S3Exception('The specified key does not exist.', $command, [
                        'code' => 'NoSuchKey',
                        'response' => new Response(404),
                    ]));
                }

                return Create::promiseFor(new Result(match ($command->getName()) {
                    'HeadObject' => ['ContentLength' => strlen(self::TEMPORARY_FILE_CONTENTS)],
                    'GetObject' => ['Body' => Utils::streamFor(self::TEMPORARY_FILE_CONTENTS)],
                    default => [],
                }));
            },
        );
    }

    /**
     * Build the temporary file exactly as Livewire names it for S3 uploads,
     * with the original filename embedded in the object key.
     */
    private function s3TemporaryFile(string $originalName): TemporaryUploadedFile
    {
        return TemporaryUploadedFile::createFromLivewire(
            TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(UploadedFile::fake()->create($originalName)),
        );
    }

    /**
     * The free service, regardless of any container binding added by the Pro package.
     */
    private function freeService(): FileManagerService
    {
        return app()->build(FileManagerService::class);
    }

    /**
     * A service that allows remote disks through the same extension point the Pro package uses.
     */
    private function remoteEnabledService(): FileManagerService
    {
        return new class(app(PathSanitizer::class), app(FileTypeResolver::class), app(ThumbnailService::class)) extends FileManagerService
        {
            protected function ensureLocalDisk(string $disk): void {}
        };
    }

    /**
     * @return list<string>
     */
    private function s3CommandNames(): array
    {
        return array_column($this->s3Commands, 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function s3Command(string $name): array
    {
        foreach ($this->s3Commands as $command) {
            if ($command['name'] === $name) {
                return $command['params'];
            }
        }

        $this->fail("No [{$name}] command was sent to S3. Sent: ".implode(', ', $this->s3CommandNames()));
    }
}
