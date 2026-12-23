<?php

namespace VanOns\LaravelAttachmentLibrary;

use Closure;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use VanOns\LaravelAttachmentLibrary\Adapters\FileMetadata\MetadataAdapter;
use VanOns\LaravelAttachmentLibrary\DataTransferObjects\Directory;
use VanOns\LaravelAttachmentLibrary\DataTransferObjects\FileMetadata;
use VanOns\LaravelAttachmentLibrary\DataTransferObjects\Filename;
use VanOns\LaravelAttachmentLibrary\Enums\DirectoryStrategies;
use VanOns\LaravelAttachmentLibrary\Exceptions\DestinationAlreadyExistsException;
use VanOns\LaravelAttachmentLibrary\Exceptions\DisallowedCharacterException;
use VanOns\LaravelAttachmentLibrary\Exceptions\IncompatibleClassMappingException;
use VanOns\LaravelAttachmentLibrary\Exceptions\NoParentDirectoryException;
use VanOns\LaravelAttachmentLibrary\Facades\Ffmpeg;
use VanOns\LaravelAttachmentLibrary\Facades\Glide;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;
use VanOns\LaravelAttachmentLibrary\Video\SrtToVtt;

/**
 * Performs attachment related actions on database and filesystem.
 */
class AttachmentManager
{
    protected string $disk;

    protected string $attachmentClass;

    protected string $directoryClass;

    protected array $metadataRetrievers;

    protected string $allowedCharacters;

    protected array $attachmentTypeMapping;

    /**
     * @throws IncompatibleClassMappingException
     */
    public function __construct()
    {
        $this->disk = Config::get('attachment-library.disk', 'public');
        $this->attachmentClass = Config::get('attachment-library.class_mapping.attachment', Attachment::class);
        $this->directoryClass = Config::get('attachment-library.class_mapping.directory', Directory::class);
        $this->attachmentTypeMapping = Config::get('attachment-library.attachment_mime_type_mapping', []);
        $this->allowedCharacters = Config::get('attachment-library.allowed_characters', '/[^\\pL\\pN_\.\- ]+/u');
        $this->metadataRetrievers = Config::get('attachment-library.metadata_retrievers', []);

        $this->ensureCompatibleClasses();
    }

    /**
     * Throw exception if configured model is not an instance of the Attachment model.
     *
     * @throws IncompatibleClassMappingException
     */
    protected function ensureCompatibleClasses(): void
    {
        if (! is_a($this->attachmentClass, Attachment::class, true)) {
            throw new IncompatibleClassMappingException($this->attachmentClass, Attachment::class);
        }
        if (! is_a($this->directoryClass, Directory::class, true)) {
            throw new IncompatibleClassMappingException($this->directoryClass, Directory::class);
        }
    }

    /**
     * Set the disk for file interactions.
     */
    public function setDisk(string $disk): AttachmentManager
    {
        $this->disk = $disk;

        return $this;
    }

    /**
     * Return all directories under a given path.
     *
     * @param  string|null  $path  Use `null` for root of disk.
     */
    public function directories(?string $path = null): Collection
    {
        if (Config::get('attachment-library.auto_sync', true)) {
            $this->syncIfDue($path);
        }

        return collect($this->getFilesystem()->directories($path))
            ->each(function ($directory) {
                if (Config::get('attachment-library.auto_sync', true)) {
                    $this->syncIfDue($directory);
                }
            })
            ->map(fn ($directory) => new $this->directoryClass($directory));
    }

    /**
     * Run updateFiles for the given directory if it hasn't been synced recently.
     */
    protected function syncIfDue(?string $directory): void
    {
        $ttl = Config::get('attachment-library.auto_sync_interval', 300);
        $cacheKey = 'attachment-library-last-sync:' . $this->disk . ':' . ($directory ?? '');

        if (Cache::has($cacheKey)) {
            return;
        }

        $this->updateFiles($directory);

        Cache::put($cacheKey, true, $ttl);
    }

    /**
     * Create missing database entries for files in the directory.
     *
     * @param string|null $directory
     * @return void
     */
    public function updateFiles(?string $directory): void
    {
        $files = $this->getFilesystem()->files($directory);

        /** @var Collection<string, boolean> $existing */
        $existing = $this->attachmentClass::whereDisk($this->disk)
            ->wherePath($directory)
            ->select(['name', 'extension'])
            ->get()
            ->mapWithKeys(fn ($item) => ["{$item->name}.{$item->extension}" => true]);

        $model = new $this->attachmentClass();
        $now = $model->freshTimestamp();
        $timestamps = $model->usesTimestamps()
            ? [$model->getCreatedAtColumn() => $now, $model->getUpdatedAtColumn() => $now]
            : [];

        $data = [];

        foreach ($files as $file) {
            $filename = new Filename($file);

            if (!$filename->name || !$filename->extension) {
                continue;
            }

            if ($existing->has("{$filename->name}.{$filename->extension}")) {
                continue;
            }

            $data[] = [
                'name'      => $filename->name,
                'extension' => $filename->extension,
                'mime_type' => $this->getFilesystem()->mimeType($file),
                'disk'      => $this->disk,
                'path'      => $filename->path,
                'size'      => $this->getFilesystem()->size($file),
                ...$timestamps,
            ];
        }

        if (!empty($data)) {
            $this->attachmentClass::insert($data);
        }
    }

    protected function getFilesystem(): Filesystem
    {
        return Storage::disk($this->disk);
    }

    /**
     * Return files under a given path.
     *
     * @param  string|null  $path  Use `null` for root of disk.
     */
    public function files(?string $path = null): Collection
    {
        return $this->attachmentClass::whereDisk($this->disk)->wherePath($path)->get();
    }

    /**
     * Return single file or null for given path.
     */
    public function file(string $path): ?Attachment
    {
        return $this->attachmentClass::whereDisk($this->disk)->whereFilename(new Filename($path))->first();
    }

    /**
     * Return single file or null for given ID.
     */
    public function find(string|int $id): ?Attachment
    {
        return $this->attachmentClass::whereDisk($this->disk)->find($id);
    }

    /**
     * Return single file or null for given URL.
     */
    public function findByUrl(string $url): ?Attachment
    {
        $placeholder = 'PLACEHOLDER';
        $baseUrlWithPlaceholder = config('attachment-library.serve_attachments_from_disk')
            ? Storage::disk($this->disk)->url($placeholder)
            : route('attachment', ['attachment' => $placeholder]);

        // Remove the placeholder suffix from the generated route URL.
        if (Str::endsWith($baseUrlWithPlaceholder, $placeholder)) {
            $baseUrl = substr($baseUrlWithPlaceholder, 0, -strlen($placeholder));
        } else {
            $baseUrl = $baseUrlWithPlaceholder;
        }

        // Remove the base URL prefix from the provided URL to get the path.
        if (Str::startsWith($url, $baseUrl)) {
            $path = substr($url, strlen($baseUrl));
        } else {
            $path = $url;
        }

        return $this->file($path);
    }

    /**
     * Upload a file to the selected disk under the desired path and create a database entry.
     *
     * @param  string|null  $desiredPath  Use `null` for root of disk.
     *
     * @throws DestinationAlreadyExistsException if conflicting file name exists in desired path.
     * @throws DisallowedCharacterException if file name contains disallowed characters.
     */
    public function upload(UploadedFile $file, ?string $desiredPath = null): Attachment
    {
        $filename = new Filename($file);

        if (is_null($filename->extension)) {
            throw new DisallowedCharacterException('File must have an extension.');
        }

        $this->validateBasename($filename);

        $path = implode('/', array_filter([$desiredPath, $filename]));
        $disk = $this->getFilesystem();

        if ($disk->exists($path)) {
            throw new DestinationAlreadyExistsException();
        }

        $file->storeAs($desiredPath ?? '', (string) $filename, $this->disk);

        $attachment = $this->attachmentClass::create([
            'name' => $filename->name,
            'extension' => $filename->extension,
            'mime_type' => $file->getMimeType(),
            'disk' => $this->disk,
            'path' => $desiredPath,
            'size' => $file->getSize(),
        ]);

        $this->processVideo($attachment);
        $this->processImage($attachment);

        return $attachment;
    }

    /**
     * Replace existing file on disk and update database entry.
     *
     * @throws DestinationAlreadyExistsException
     * @throws DisallowedCharacterException
     */
    public function replace(UploadedFile $file, Attachment $attachment): Attachment
    {
        $filename = new Filename($file);

        $this->validateBasename($filename);

        $disk = $this->getFilesystem();

        $path = implode('/', array_filter([$attachment->path, $filename]));

        if ($disk->exists($path) && $path !== $attachment->full_path) {
            throw new DestinationAlreadyExistsException();
        }

        $generatedPoster = $this->generatedPoster($attachment);

        $disk->delete($attachment->full_path);
        Glide::deleteCache($attachment->full_path);
        $file->storeAs($attachment->path ?? '', (string) $filename, $this->disk);

        $attachment->update([
            'name' => $filename->name,
            'extension' => $filename->extension,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);

        $attachment->touch();

        if (! $attachment->isVideo()) {
            $attachment->update(['width' => null, 'height' => null, 'duration' => null, 'poster_id' => null]);
            $this->processImage($attachment);
        } elseif (Ffmpeg::isAvailable()) {
            Ffmpeg::withLocalPath($attachment, function () use ($attachment, $generatedPoster) {
                $this->processVideo($attachment);

                if ($generatedPoster && $attachment->width) {
                    $this->refreshPoster($attachment, $generatedPoster);
                }
            });
        }

        return $attachment;
    }

    /**
     * Store the video's dimensions and duration, and generate a poster when it has none.
     *
     * Skipped when the attachment is not a video or ffmpeg is not available.
     */
    public function processVideo(Attachment $video, bool $generatePoster = true): void
    {
        if (! $video->isVideo() || ! Ffmpeg::isAvailable()) {
            return;
        }

        Ffmpeg::withLocalPath($video, function () use ($video, $generatePoster) {
            $video->update(Ffmpeg::probe($video) ?? ['width' => null, 'height' => null, 'duration' => null]);

            if ($generatePoster && ! $video->poster_id && $video->width && $poster = $this->generatePoster($video)) {
                $video->update(['poster_id' => $poster->id]);
            }
        });
    }

    /**
     * Store the dimensions of a raster image, without model events or a new updated_at.
     *
     * Skipped when the attachment is not a raster image or its file cannot be measured.
     */
    public function processImage(Attachment $image): void
    {
        if (! $this->isRasterImage($image)) {
            return;
        }

        try {
            [$width, $height] = $this->measureImage($image) ?? [0, 0];
        } catch (Throwable $exception) {
            // A disk that cannot be read must not fail the upload that was already stored.
            Log::warning('Could not read image to measure it.', ['attachment' => $image->id, 'exception' => $exception]);

            return;
        }

        if ($width < 1 || $height < 1) {
            Log::warning('Could not measure image dimensions.', ['attachment' => $image->id]);

            return;
        }

        $image::withoutTimestamps(fn () => $image->forceFill(['width' => $width, 'height' => $height])->saveQuietly());
    }

    /**
     * Check for any raster image, including types that are not mapped as previewable.
     */
    protected function isRasterImage(Attachment $file): bool
    {
        return Str::startsWith($file->mime_type, 'image/') && ! Str::startsWith($file->mime_type, 'image/svg');
    }

    /**
     * Save the first frame of the video as a poster image next to it, without linking it.
     *
     * Returns null when the frame could not be extracted.
     */
    public function generatePoster(Attachment $video): ?Attachment
    {
        return $this->withFirstFrame($video, fn (string $frame) => $this->onDisk($video->disk, fn () => $this->uploadLocalFile(
            $frame,
            $this->uniqueFilename($video->path, "{$video->name}-poster", 'jpg'),
            $video->path,
        )));
    }

    /**
     * Overwrite the poster's file with the first frame of the video.
     */
    protected function refreshPoster(Attachment $video, Attachment $poster): void
    {
        $this->withFirstFrame($video, function (string $frame) use ($poster) {
            Storage::disk($poster->disk)->put($poster->full_path, file_get_contents($frame));

            $poster->update(['size' => filesize($frame)]);
            $this->processImage($poster);
        });
    }

    /**
     * Return the video's poster when it was generated by generatePoster(), so it may be overwritten.
     */
    protected function generatedPoster(Attachment $video): ?Attachment
    {
        $poster = $video->poster;

        $isGenerated = $poster
            && $poster->disk === $video->disk
            && $poster->path === $video->path
            && $poster->extension === 'jpg'
            && preg_match('/^' . preg_quote($video->name, '/') . '-poster(-\d+)?$/', $poster->name);

        return $isGenerated ? $poster : null;
    }

    /**
     * Run the callback with a temporary JPEG of the video's first frame, or return null when it could not be extracted.
     */
    protected function withFirstFrame(Attachment $video, Closure $callback): mixed
    {
        $frame = sys_get_temp_dir() . '/' . Str::uuid() . '.jpg';

        try {
            return Ffmpeg::extractFirstFrame($video, $frame) ? $callback($frame) : null;
        } finally {
            if (is_file($frame)) {
                unlink($frame);
            }
        }
    }

    /**
     * Link caption tracks to the video in the given order, replacing the current ones.
     *
     * SubRip (.srt) files are converted to a WebVTT file next to them, which is linked instead.
     *
     * @param  array<int, array{caption_id: int, language: string, label?: string|null, is_default?: bool}>  $tracks
     *
     * @throws FileNotFoundException if a SubRip file no longer exists on disk.
     */
    public function syncCaptions(Attachment $video, array $tracks): void
    {
        $captions = collect(array_values($tracks))->mapWithKeys(function (array $track, int $order) {
            $caption = $this->attachmentClass::findOrFail($track['caption_id']);

            if (strtolower($caption->extension) === 'srt') {
                $caption = $this->convertToVtt($caption);
            }

            return [$caption->id => [
                'language' => $track['language'],
                'label' => $track['label'] ?? null,
                'is_default' => (bool) ($track['is_default'] ?? false),
                'order' => $order,
            ]];
        });

        $video->captions()->sync($captions);
    }

    /**
     * Return a filename in the given directory that does not exist yet, by appending a number when needed.
     */
    public function uniqueFilename(?string $path, string $name, string $extension): string
    {
        $filename = "{$name}.{$extension}";

        for ($i = 1; $this->destinationExists(implode('/', array_filter([$path, $filename]))); $i++) {
            $filename = "{$name}-{$i}.{$extension}";
        }

        return $filename;
    }

    /**
     * Return the WebVTT version of a SubRip attachment.
     *
     * A WebVTT file with the same name next to the SubRip file is treated as its conversion and is updated in place.
     *
     * @throws FileNotFoundException
     */
    protected function convertToVtt(Attachment $srt): Attachment
    {
        $vtt = SrtToVtt::convert($srt->getContents() ?? throw new FileNotFoundException($srt->full_path));

        $existing = $this->attachmentClass::whereDisk($srt->disk)
            ->wherePath($srt->path)
            ->where('name', $srt->name)
            ->where('extension', 'vtt')
            ->first();

        if ($existing) {
            if ($existing->getContents() !== $vtt) {
                Storage::disk($existing->disk)->put($existing->full_path, $vtt);

                $existing->update(['size' => strlen($vtt)]);
            }

            return $existing;
        }

        $file = sys_get_temp_dir() . '/' . Str::uuid() . '.vtt';
        file_put_contents($file, $vtt);

        try {
            return $this->onDisk($srt->disk, fn () => $this->uploadLocalFile(
                $file,
                $this->uniqueFilename($srt->path, $srt->name, 'vtt'),
                $srt->path,
            ));
        } finally {
            unlink($file);
        }
    }

    /**
     * Run the callback with the given disk selected, restoring the current disk afterwards.
     */
    protected function onDisk(string $disk, Closure $callback): mixed
    {
        $previous = $this->disk;
        $this->disk = $disk;

        try {
            return $callback();
        } finally {
            $this->disk = $previous;
        }
    }

    /**
     * Upload a file generated on the local filesystem as if it were uploaded by a user.
     */
    protected function uploadLocalFile(string $localPath, string $filename, ?string $desiredPath): Attachment
    {
        return $this->upload(new UploadedFile($localPath, $filename, test: true), $desiredPath);
    }

    /**
     * Validate filename and throw exception if validation fails.
     *
     * @throws DisallowedCharacterException if file name contains disallowed characters.
     */
    public function validateBasename(string $name): void
    {
        if (preg_match_all($this->allowedCharacters, $name)) {
            throw new DisallowedCharacterException();
        }
    }

    /**
     * Rename file on disk and database.
     *
     * @throws DestinationAlreadyExistsException if file in same path exists with conflicting name.
     * @throws DisallowedCharacterException if file name contains disallowed characters.
     */
    public function rename(Attachment $file, string $name): void
    {
        $this->validateBasename($name);

        $disk = $this->getFilesystem();
        $path = "{$file->path}/{$name}.{$file->extension}";

        if ($disk->exists($path)) {
            throw new DestinationAlreadyExistsException();
        }

        $disk->move($file->full_path, $path);

        $file->update(['name' => $name]);

        $file->save();
    }

    /**
     * Move file on disk and database.
     *
     * @throws DestinationAlreadyExistsException if conflicting file exists in desired path.
     */
    public function move(Attachment $file, ?string $desiredPath): void
    {
        $disk = $this->getFilesystem();
        $path = "{$desiredPath}/{$file->filename}";

        if ($disk->exists($path)) {
            throw new DestinationAlreadyExistsException();
        }

        $disk->move($file->full_path, $path);

        $file->update(['path' => $desiredPath]);

        $file->save();
    }

    /**
     * Rename directory on disk and update children on disk and database.
     *
     * @throws DestinationAlreadyExistsException if conflicting directory name exists.
     * @throws DisallowedCharacterException if directory contains disallowed characters.
     */
    public function renameDirectory(string $currentPath, string $newName): Directory
    {
        $this->validateBasename($newName);

        // Replace old directory name with new directory name.
        $newPath = explode('/', $currentPath);
        $newPath[array_key_last($newPath)] = $newName;
        $newPath = implode('/', $newPath);

        $disk = $this->getFilesystem();
        if ($disk->exists($newPath)) {
            throw new DestinationAlreadyExistsException();
        }

        $disk->move($currentPath, $newPath);

        $attachments = $this->attachmentClass::whereDisk($this->disk)->whereInPath($currentPath)->get();
        foreach ($attachments as $attachment) {
            $attachment->update(['path' => Str::replaceStart($currentPath, $newPath, $attachment->path)]);
        }

        return new Directory($newPath);
    }

    /**
     * Create a directory under a specified path.
     *
     * @throws DestinationAlreadyExistsException if conflicting directory name exists.
     * @throws DisallowedCharacterException if directory contains disallowed characters.
     * @throws NoParentDirectoryException if there isn't an existing parent directory
     *                                    when not using the DirectoryStrategies::CREATE_PARENT_DIRECTORIES flag.
     */
    public function createDirectory(string $path, DirectoryStrategies ...$flags): Directory
    {
        $this->validatePath($path);

        $disk = $this->getFilesystem();
        if ($disk->exists($path)) {
            throw new DestinationAlreadyExistsException();
        }

        $createParentDirectoriesFlag = in_array(DirectoryStrategies::CREATE_PARENT_DIRECTORIES, $flags);
        $hasParentDirectory = $disk->exists(dirname($path));

        if (! $createParentDirectoriesFlag && ! $hasParentDirectory) {
            throw new NoParentDirectoryException();
        }

        $disk->makeDirectory($path);

        return new Directory($path);
    }

    /**
     * Validate complete path and throw exception if validation fails.
     *
     * @throws DisallowedCharacterException if path contains disallowed characters.
     */
    protected function validatePath(string $path): void
    {
        foreach (explode('/', $path) as $directory) {
            $this->validateBasename($directory);
        }
    }

    /**
     * Delete directory and remove all files/directory recursively.
     */
    public function deleteDirectory(string $path): void
    {
        $this->attachmentClass::whereDisk($this->disk)->whereInPath($path)->delete();

        $this->getFilesystem()->deleteDirectory($path);
        Glide::deleteCache($path);
    }

    /**
     * Remove a file from disk and database.
     */
    public function delete(Attachment $file): void
    {
        $this->getFilesystem()->delete($file->full_path);

        $file->delete();
    }

    /**
     * Check if the given path exists on the disk.
     *
     * Examples:
     * - A path like: 'foo/bar'
     * - A file like: 'foo/bar/foobar.jpg'
     */
    public function destinationExists(string $path): bool
    {
        return $this->getFilesystem()->exists($path);
    }

    /**
     * Return full url to attachment.
     */
    public function getUrl(Attachment $file): string|bool
    {
        return config('attachment-library.serve_attachments_from_disk')
            ? Storage::disk($file->disk)->url($file->full_path)
            : route('attachment', ['attachment' => $file->full_path]);
    }

    /**
     * Return absolute path from root of server.
     */
    public function getAbsolutePath(Attachment $file): string
    {
        return Storage::disk($file->disk)->path($file->full_path);
    }

    /**
     * Check if the file of the given attachment still exists on its disk.
     */
    public function fileExists(Attachment $file): bool
    {
        return Storage::disk($file->disk)->exists($file->full_path);
    }

    /**
     * Return contents of attachment.
     */
    public function getContents(Attachment $file): ?string
    {
        return Storage::disk($file->disk)->get($file->full_path);
    }

    /**
     * Check if attachment is on a remote disk.
     */
    public function isRemote(Attachment $file): bool
    {
        if (!config()->has("filesystems.disks.{$file->disk}")) {
            return false;
        }

        return config("filesystems.disks.{$file->disk}.driver", 'local') !== 'local';
    }

    /**
     * Check if attachment is of given type.
     */
    public function isType(Attachment $file, string $type): bool
    {
        return in_array($file->mime_type, $this->attachmentTypeMapping[$type] ?? []);
    }

    /**
     * Return type of attachment.
     */
    public function getType(Attachment $file): ?string
    {
        foreach ($this->attachmentTypeMapping as $key => $value) {
            if (in_array($file->mime_type, $value)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Return metadata for attachment.
     *
     * @throws IncompatibleClassMappingException if metadata retriever does not extend MetadataAdapter.
     */
    public function getMetadata(Attachment $file): FileMetadata|false
    {
        foreach ($this->metadataRetrievers as $metadataRetriever => $mimeTypes) {
            $matchesMime = array_filter($mimeTypes, fn ($mimeType) => fnmatch($mimeType, $file->mime_type));

            if (empty($matchesMime)) {
                continue;
            }

            if (! is_a($metadataRetriever, MetadataAdapter::class, true)) {
                throw new IncompatibleClassMappingException($metadataRetriever, MetadataAdapter::class);
            }

            return (new $metadataRetriever())->getMetadata($file);
        }

        return false;
    }

    /**
     * Return image sizes of attachment.
     *
     * @param  Attachment|string  $file  Attachment model or file path.
     */
    public function getImageSizes(Attachment|string $file): ?array
    {
        if (is_string($file)) {
            $file = $this->file($file);
        }

        if (!$file || !$file->isImage()) {
            return null;
        }

        return Cache::remember(
            implode('-', ['attachment-manager', $file->id, $file->version, hash('sha256', $file->full_path)]),
            now()->addDay(),
            fn () => $this->measureImage($file)
        );
    }

    /**
     * Read the image sizes from the file itself, or return null when it cannot be read.
     */
    protected function measureImage(Attachment $file): ?array
    {
        $path = $file->absolute_path;

        // If the file is on a remote disk, we need to retrieve its contents first. This way we can also access the
        // file if the disk is not publicly accessible.
        if ($file->isRemote()) {
            $contents = $file->getContents();
            if (!$contents) {
                return null;
            }

            $tmpFile = tmpfile();
            $metaData = stream_get_meta_data($tmpFile);
            fwrite($tmpFile, $contents);
            $path = $metaData['uri'];
        }

        // Handle files that can't be read.
        if (!is_file($path) || !is_readable($path) || filesize($path) === 0) {
            return null;
        }

        // Slightly corrupt files raise a warning, but can often still be measured.
        return @getimagesize($path) ?: null;
    }
}
