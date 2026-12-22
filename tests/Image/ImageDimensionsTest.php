<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use VanOns\LaravelAttachmentLibrary\Facades\AttachmentManager;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;
use VanOns\LaravelAttachmentLibrary\Test\Fixtures\CustomAttachment;

function uploadImage(string $name = 'photo.jpg', int $width = 40, int $height = 30): Attachment
{
    return AttachmentManager::upload(UploadedFile::fake()->image($name, $width, $height));
}

function svgFile(string $name = 'logo.svg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"/>');
}

/**
 * Upload an image as if it was uploaded before dimensions were stored.
 */
function uploadUnmeasuredImage(string $name = 'photo.jpg'): Attachment
{
    $image = uploadImage($name);
    Attachment::whereKey($image->id)->toBase()->update(['width' => null, 'height' => null, 'updated_at' => '2026-01-01 00:00:00']);

    return $image->refresh();
}

beforeEach(function () {
    Storage::fake('test');
    Config::set('attachment-library.disk', 'test');

    $this->be(new User());
});

describe('uploading', function () {
    it('stores the dimensions of an image', function (string $name) {
        $image = uploadImage($name);

        expect($image->width)->toBe(40)
            ->and($image->height)->toBe(30)
            ->and($image->fresh()->width)->toBe(40)
            ->and($image->fresh()->height)->toBe(30);
    })->with(['photo.jpg', 'photo.png', 'photo.webp', 'not previewable' => 'photo.gif']);

    it('stores the dimensions of an image on a remote disk', function () {
        Storage::fake('remote');
        Config::set('filesystems.disks.remote.driver', 's3');

        $image = AttachmentManager::setDisk('remote')->upload(UploadedFile::fake()->image('photo.jpg', 40, 30));

        expect($image->fresh()->width)->toBe(40)
            ->and($image->fresh()->height)->toBe(30);
    });

    it('stores no dimensions for other files', function (UploadedFile $file) {
        $attachment = AttachmentManager::upload($file);

        expect($attachment->fresh()->width)->toBeNull()
            ->and($attachment->fresh()->height)->toBeNull();
    })->with([
        'svg' => fn () => svgFile(),
        'pdf' => fn () => UploadedFile::fake()->create('document.pdf', 10, 'application/pdf'),
        'corrupt image' => fn () => UploadedFile::fake()->createWithContent('corrupt.jpg', 'corrupt'),
    ]);
});

describe('replacing', function () {
    it('stores the dimensions of the new image', function (string $name) {
        $image = uploadImage();
        AttachmentManager::getImageSizes($image);

        AttachmentManager::replace(UploadedFile::fake()->image($name, 20, 10), $image);

        expect($image->fresh()->width)->toBe(20)
            ->and($image->fresh()->height)->toBe(10);
    })->with(['same name' => 'photo.jpg', 'other name' => 'other.jpg']);

    it('clears the dimensions when the new file has none', function (UploadedFile $file) {
        $image = uploadImage();

        AttachmentManager::replace($file, $image);

        expect($image->fresh()->width)->toBeNull()
            ->and($image->fresh()->height)->toBeNull();
    })->with([
        'svg' => fn () => svgFile(),
        'corrupt image' => fn () => UploadedFile::fake()->createWithContent('photo.jpg', 'corrupt'),
    ]);
});

describe('processing', function () {
    it('stores the dimensions without model events or a new updated_at', function () {
        $image = uploadUnmeasuredImage();
        $size = $image->size;
        Event::fake(['eloquent.*']);

        AttachmentManager::processImage($image);

        Event::assertNotDispatched('eloquent.saving: ' . Attachment::class);
        Event::assertNotDispatched('eloquent.saved: ' . Attachment::class);
        expect($image->fresh()->width)->toBe(40)
            ->and($image->fresh()->size)->toBe($size)
            ->and($image->fresh()->updated_at->toDateTimeString())->toBe('2026-01-01 00:00:00');
    });

    it('leaves videos untouched', function () {
        $video = Attachment::factory()->create(['mime_type' => 'video/mp4', 'width' => 1920, 'height' => 1080]);

        AttachmentManager::processImage($video);

        expect($video->fresh()->width)->toBe(1920)
            ->and($video->fresh()->height)->toBe(1080);
    });

    it('keeps the dimensions when the disk cannot be read', function () {
        $image = uploadImage();
        Config::set('filesystems.disks.test.driver', 's3');
        Storage::shouldReceive('disk->path')->andReturn('photo.jpg');
        Storage::shouldReceive('disk->get')->andThrow(new RuntimeException('Unreachable'));

        AttachmentManager::processImage($image);

        expect($image->fresh()->width)->toBe(40);
    });
});

describe('process images command', function () {
    it('fills in only the missing dimensions and reports the result', function () {
        $missing = uploadUnmeasuredImage('missing.jpg');
        $measured = uploadImage('measured.jpg');
        $measured->update(['width' => 1, 'height' => 1]);
        $svg = AttachmentManager::upload(svgFile());
        $video = Attachment::factory()->create(['mime_type' => 'video/mp4']);
        $withoutFile = Attachment::factory()->create(['mime_type' => 'image/jpeg']);

        $this->artisan('attachment-library:process-images')
            ->expectsOutputToContain('Dimensions stored for 1 images, 2 skipped')
            ->assertSuccessful();

        expect($missing->fresh()->width)->toBe(40)
            ->and($missing->fresh()->height)->toBe(30)
            ->and($measured->fresh()->width)->toBe(1)
            ->and($svg->fresh()->width)->toBeNull()
            ->and($video->fresh()->width)->toBeNull()
            ->and($withoutFile->fresh()->width)->toBeNull();
    });

    it('queries the configured attachment class', function () {
        uploadUnmeasuredImage();
        Config::set('attachment-library.class_mapping.attachment', CustomAttachment::class);
        Event::fake(['eloquent.retrieved: ' . CustomAttachment::class]);

        $this->artisan('attachment-library:process-images')->assertSuccessful();

        Event::assertDispatched('eloquent.retrieved: ' . CustomAttachment::class);
    });
});

describe('migration', function () {
    beforeEach(function () {
        Schema::drop('attachment_captions');
        Schema::drop('attachables');
        Schema::drop('attachments');

        (require __DIR__ . '/../../database/migrations/create_attachments_table.php.stub')->up();

        $this->migration = require __DIR__ . '/../../database/migrations/add_video_fields_to_attachments_table.php.stub';
    });

    it('runs on a table that already has dimensions, and keeps them when rolled back', function () {
        Schema::table('attachments', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
        });

        $this->migration->up();

        expect(Schema::hasColumns('attachments', ['width', 'height', 'duration', 'poster_id']))->toBeTrue();

        $this->migration->down();

        expect(Schema::hasColumns('attachments', ['width', 'height']))->toBeTrue()
            ->and(Schema::hasColumn('attachments', 'duration'))->toBeFalse()
            ->and(Schema::hasColumn('attachments', 'poster_id'))->toBeFalse();
    });

    it('can run again after a rollback', function () {
        $this->migration->up();
        $this->migration->down();
        $this->migration->up();

        expect(Schema::hasColumns('attachments', ['width', 'height', 'duration', 'poster_id']))->toBeTrue();
    });
});
