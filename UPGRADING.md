# Upgrading

We aim to make upgrading between versions as smooth as possible, but sometimes it involves specific steps to be taken.
This document will outline those steps. And as much as we try to cover all cases, we might miss some. If you come
across such a case, please let us know by [opening an issue][issues], or by adding it yourself and creating a pull request.

<!-- EXAMPLE -->
<!--
# v1 to v2

* Remove the `foo` column from the `bar` table.
* Add the `baz` column to the `bar` table.
* Run `php artisan migrate` to update the database.
-->

# v1.8 to v1.9

* Run `php artisan attachment-library:process-images` once to store the `width` and `height` of existing images. New and
  replaced images are measured automatically. The command fires no model events, so clear any page cache yourself.
* Projects that measured images themselves can drop that code, but don't have to: the values match.
* Projects that added `width` and `height` to `attachments` themselves and upgrade from v1.6 or earlier can keep their
  migration: the package's migration skips columns that already exist.

# v1.6 to v1.7

* Publish and run the new migrations: `php artisan vendor:publish --tag=attachment-library-migrations` and
  `php artisan migrate`. They add `width`, `height`, `duration` and `poster_id` to `attachments` and create the
  `attachment_captions` table.
* If you published the configuration, add the `ffmpeg` block and the `Video` metadata retriever from the package's
  `config/attachment-library.php`.
* Optionally run `php artisan attachment-library:process-videos --posters` to process existing videos.

[issues]: https://github.com/VanOns/laravel-attachment-library/issues
