<p align="center"><img src="https://raw.githubusercontent.com/VanOns/laravel-attachment-library/main/art/social-card.png" alt="Social card of Laravel Attachment Library"></p>

# Laravel Attachment Library

[![Latest version on GitHub](https://img.shields.io/github/release/VanOns/laravel-attachment-library.svg?style=flat-square)](https://github.com/VanOns/laravel-attachment-library/releases)
[![Total downloads](https://img.shields.io/packagist/dt/van-ons/laravel-attachment-library.svg?style=flat-square)](https://packagist.org/packages/van-ons/laravel-attachment-library)
[![GitHub issues](https://img.shields.io/github/issues/VanOns/laravel-attachment-library?style=flat-square)](https://github.com/VanOns/laravel-attachment-library/issues)
[![License](https://img.shields.io/github/license/VanOns/laravel-attachment-library?style=flat-square)](https://github.com/VanOns/laravel-attachment-library/blob/main/LICENSE.md)
[![Plumb score](https://img.shields.io/badge/dynamic/regex?url=https%3A%2F%2Fplumbphp.dev%2Fbadges%2Fvan-ons%2Flaravel-attachment-library%2Fcomposite.svg&search=%3Ctitle%3Eplumb%3A%5Cs%2A%28%5B%5E%3C%5D%2B%29%3C&replace=%241&label=plumb&style=flat-square)](https://plumbphp.dev/van-ons/laravel-attachment-library)

A Laravel library for attaching files to Eloquent models.

## Quick start

### Installation

The Laravel Attachment Library can be installed using Composer by running the following command:

```bash
$ composer require van-ons/laravel-attachment-library
```

After downloading the dependency, run the following command to install all the migrations and assets:

```bash
$ php artisan attachment-library:install 
```

### Usage

To enable file attachments in your Eloquent models, add the `HasAttachments` trait to your model class:

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use VanOns\LaravelAttachmentLibrary\Concerns\HasAttachments;

class ModelName extends Model
{
    use HasAttachments;
    
    // ...
}
```

After that you should be able to link attachments to your model as follows:

```php
// Retrieve attachment.
$attachment = \VanOns\LaravelAttachmentLibrary\Models\Attachment::find($attachmentId);

// Retrieve your model.
$myModel = ModelName::find($modelId);

// Link attachment to your model.
$myModel->attachments()->attach($attachment);
```

## Documentation

Please see the [documentation](https://github.com/VanOns/laravel-attachment-library/tree/main/docs) for detailed information about installation and usage.

## Contributing

Please see [Contributing](https://github.com/VanOns/laravel-attachment-library/blob/main/CONTRIBUTING.md) for more information about how you can contribute.

## Changelog

Please see [Changelog](https://github.com/VanOns/laravel-attachment-library/blob/main/CHANGELOG.md) for more information about what has changed recently.

## Upgrading

Please see [Upgrading](https://github.com/VanOns/laravel-attachment-library/blob/main/UPGRADING.md) for more information about how to upgrade.

## Security

Please see [Security](https://github.com/VanOns/laravel-attachment-library/blob/main/SECURITY.md) for more information about how we deal with security.

## Credits

We would like to thank the following contributors for their contributions to this project:

- [All contributors](https://github.com/VanOns/laravel-attachment-library/graphs/contributors)

## License

The scripts and documentation in this project are released under the [MIT License](https://github.com/VanOns/laravel-attachment-library/blob/main/LICENSE.md).

---

<p align="center"><a href="https://van-ons.nl/" target="_blank"><img src="https://opensource.van-ons.nl/files/cow.png" width="50" alt="Logo of Van Ons"></a></p>
