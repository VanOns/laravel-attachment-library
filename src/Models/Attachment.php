<?php

namespace VanOns\LaravelAttachmentLibrary\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use VanOns\LaravelAttachmentLibrary\AttachmentQueryBuilder;
use VanOns\LaravelAttachmentLibrary\Database\Factories\AttachmentFactory;
use VanOns\LaravelAttachmentLibrary\DataTransferObjects\FileMetadata;
use VanOns\LaravelAttachmentLibrary\DataTransferObjects\Filename;
use VanOns\LaravelAttachmentLibrary\Enums\AttachmentType;
use VanOns\LaravelAttachmentLibrary\Facades\AttachmentManager;
use VanOns\LaravelAttachmentLibrary\Utils\FileIdentifier;

/**
 * @property int|string|null $created_by
 * @property int $size
 * @property int|string|null $updated_by
 * @property string $absolute_path
 * @property string|null $alt
 * @property string|null $caption
 * @property string|null $description
 * @property string $disk
 * @property string $extension
 * @property string $filename
 * @property string $full_path
 * @property int|null $version
 * @property FileMetadata|false $metadata
 * @property string $mime_type
 * @property string $name
 * @property string|null $path
 * @property string|null $title
 * @property string|null $type
 * @property string $url
 * @property array|null $focal_point
 * @property int|null $width
 * @property int|null $height
 * @property float|null $duration
 * @property float|null $aspect_ratio
 * @property int|null $poster_id
 * @property Attachment|null $poster
 * @property Collection<int, Attachment> $captions
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AttachmentCaption $pivot Only set on attachments loaded through captions().
 *
 * @mixin AttachmentQueryBuilder
 */
class Attachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'alt',
        'caption',
        'created_by',
        'description',
        'disk',
        'extension',
        'mime_type',
        'name',
        'path',
        'size',
        'focal_point',
        'title',
        'updated_by',
        'width',
        'height',
        'duration',
        'poster_id',
    ];

    protected $casts = [
        'focal_point' => 'json',
        'width' => 'integer',
        'height' => 'integer',
        'duration' => 'float',
    ];

    protected static function newFactory(): Factory
    {
        return AttachmentFactory::new();
    }

    /**
     * Return associated models of given class.
     */
    public function related(string $class): MorphToMany
    {
        return $this->morphedByMany($class, 'attachable', foreignPivotKey: 'attachment_id');
    }

    /**
     * Return the poster image shown before a video plays.
     *
     * @return BelongsTo<static, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(static::class, 'poster_id');
    }

    /**
     * Return the caption tracks of a video, in display order.
     *
     * @return BelongsToMany<static, $this, AttachmentCaption>
     */
    public function captions(): BelongsToMany
    {
        return $this->belongsToMany(static::class, 'attachment_captions', 'video_id', 'caption_id')
            ->using(AttachmentCaption::class)
            ->withPivot(['language', 'label', 'is_default', 'order'])
            ->withTimestamps()
            ->orderByPivot('order');
    }

    /**
     * Check if given type matches attachment type.
     */
    public function isType(string $type): bool
    {
        return AttachmentManager::isType($this, $type);
    }

    public function isImage(): bool
    {
        return $this->isType(AttachmentType::PREVIEWABLE_IMAGE);
    }

    public function isVideo(): bool
    {
        return $this->isType(AttachmentType::PREVIEWABLE_VIDEO);
    }

    public function isAudio(): bool
    {
        return $this->isType(AttachmentType::PREVIEWABLE_AUDIO);
    }

    public function isDocument(): bool
    {
        return $this->isType(AttachmentType::PREVIEWABLE_DOCUMENT);
    }

    /**
     * Check if the file still exists on the disk.
     */
    public function fileExists(): bool
    {
        return AttachmentManager::fileExists($this);
    }

    /**
     * Return contents of attachment.
     */
    public function getContents(): ?string
    {
        return AttachmentManager::getContents($this);
    }

    /**
     * Check if attachment is on a remote disk.
     */
    public function isRemote(): bool
    {
        return AttachmentManager::isRemote($this);
    }

    /**
     * Return attachment type.
     */
    public function type(): Attribute
    {
        return Attribute::make(
            get: fn () => AttachmentManager::getType($this)
        );
    }

    /**
     * Return filename including extension.
     */
    public function filename(): Attribute
    {
        return Attribute::make(
            get: fn () => implode('.', array_filter([$this->name, $this->extension]))
        );
    }

    /**
     * Return width divided by height, when both are known.
     */
    public function aspectRatio(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->width && $this->height ? $this->width / $this->height : null
        );
    }

    /**
     * Return when the attachment last changed, to tell its caches and URLs apart from those of an earlier file.
     */
    public function version(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->updated_at?->getTimestamp()
        );
    }

    /**
     * Return path from root of disk including file name and extension.
     */
    public function fullPath(): Attribute
    {
        return Attribute::make(
            get: fn () => implode('/', array_filter([$this->path, $this->filename]))
        );
    }

    /**
     * Return path from root of filesystem including filename and extension.
     */
    public function absolutePath(): Attribute
    {
        return Attribute::make(
            get: fn () => AttachmentManager::getAbsolutePath($this)
        );
    }

    /**
     * Return public url from AttachmentManager, may be temporary if stored in S3.
     */
    public function url(): Attribute
    {
        return Attribute::make(
            get: fn () => AttachmentManager::getUrl($this)
        );
    }

    /**
     * Return file metadata.
     */
    public function metadata(): Attribute
    {
        return Attribute::make(
            get: fn () => AttachmentManager::getMetadata($this)
        );
    }

    /**
     * Bind AttachmentQueryBuilder to this model.
     *
     * @param  Builder  $query
     */
    public function newEloquentBuilder($query): AttachmentQueryBuilder
    {
        return new AttachmentQueryBuilder($query);
    }

    /**
     * Bind controller parameter to retrieve attachment.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        return Attachment::whereFilename(new Filename($value))->first() ?? abort(Response::HTTP_NOT_FOUND);
    }

    public function getFileIdentifier(): FileIdentifier
    {
        return new FileIdentifier(
            $this->disk,
            $this->path,
            $this->name,
            $this->extension
        );
    }

    public static function findOrdered(array $values, string $column = 'id'): Collection
    {
        $idPositions = array_flip($values);

        return static::query()->whereIn($column, $values)
            ->get()
            ->sortBy(fn ($attachment) => $idPositions[$attachment->id] ?? PHP_INT_MAX);
    }

    public function getFileResponse(): Response
    {
        $disposition = AttachmentType::isRenderable($this->type)
            ? HeaderUtils::DISPOSITION_INLINE
            : HeaderUtils::DISPOSITION_ATTACHMENT;

        if (!$this->isRemote()) {
            return response()
                ->file($this->absolute_path, ['Content-Type' => $this->mime_type])
                ->setContentDisposition($disposition, $this->filename);
        }

        return Storage::disk($this->disk)
            ->response(
                $this->full_path,
                $this->filename,
                ['Content-Type' => $this->mime_type],
                $disposition,
            );
    }
}
