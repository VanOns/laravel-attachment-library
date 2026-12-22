<?php

namespace VanOns\LaravelAttachmentLibrary\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use VanOns\LaravelAttachmentLibrary\Facades\AttachmentManager;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;

class ProcessImages extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attachment-library:process-images';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Store the dimensions of existing images that do not have them yet';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $attachmentClass = Config::get('attachment-library.class_mapping.attachment', Attachment::class);

        $query = $attachmentClass::whereNull('width')->where('mime_type', 'like', 'image/%');

        $stored = 0;
        $skipped = 0;

        $bar = $this->output->createProgressBar($query->count());

        $query->lazyById()->each(function (Attachment $image) use ($bar, &$stored, &$skipped) {
            AttachmentManager::processImage($image);
            $image->width ? $stored++ : $skipped++;
            $bar->advance();
        });

        $bar->finish();
        $this->newLine();
        $this->info("Dimensions stored for {$stored} images, {$skipped} skipped (not a raster image, or the file could not be measured).");

        return self::SUCCESS;
    }
}
