# Filament File Manager

A powerful file manager plugin for [Filament](https://filamentphp.com). Browse, upload, rename, move, and delete files directly from your admin panel.

![Filament File Manager](https://raw.githubusercontent.com/marcomessa/filament-file-manager/main/art/screenshot.png)

## Features

- File Manager page with grid and list views
- Sorting by name, size, date, and type
- Drag-and-drop file upload with size and batch limits
- Create, rename, move, and delete files and folders
- Bulk operations (delete, move) with multi-select
- Breadcrumb navigation
- Keyboard shortcuts (Ctrl+A, Delete, F2, Escape)
- File preview for images, video, audio, code, and documents
- Automatic thumbnail generation for images
- `FilePicker` form component for selecting files in your resources
- `RichEditor` and `MarkdownEditor` integration
- Granular permissions (access, upload, download, delete, rename, move, create folder)
- Dark mode support
- Translations (English, Italian)
- Security: path sanitization and blocked dangerous extensions

## Requirements

- PHP 8.2+
- Laravel 11+
- Filament 5+

## Installation

```bash
composer require mmes-design/filament-file-manager
```

Register the plugin in your panel provider:

```php
use MmesDesign\FilamentFileManager\FileManagerPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            FileManagerPlugin::make(),
        ]);
}
```

## Large uploads behind Cloudflare or on Vapor

By default an upload passes through your server, so it is limited by whatever sits in front of it: Cloudflare rejects requests larger than 100 MB on the Free and Pro plans (HTTP 413), and Laravel Vapor only accepts a few megabytes per request. To go beyond that, let Livewire send the file straight from the browser to S3 with a pre-signed URL:

1. Store Livewire's temporary uploads on an S3 disk:

    ```env
    LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK=s3
    ```

    If you published `config/livewire.php` before this variable existed, set `temporary_file_upload.disk` there instead.

2. Allow the browser to `PUT` to the bucket from the domain that serves your panel (bucket → Permissions → CORS):

    ```json
    [
        {
            "AllowedHeaders": ["*"],
            "AllowedMethods": ["PUT"],
            "AllowedOrigins": ["https://admin.example.com"],
            "ExposeHeaders": []
        }
    ]
    ```

3. Let S3 delete temporary uploads older than 24 hours (Livewire cannot clean them up itself on S3):

    ```bash
    php artisan livewire:configure-s3-upload-cleanup
    ```

4. Raise `max_upload_size` (in KB) in `config/filament-file-manager.php` to the size you need. PHP's `upload_max_filesize` and `post_max_size` no longer apply, because the file never reaches PHP.

The file manager then stores the file from the temporary disk:

- **Destination is the same disk as the temporary uploads** (remote disks require the [PRO version](https://docs.mmes.dev/filament-file-manager/upgrading-to-pro)): the file is moved inside the bucket and never passes through your server. This is the setup to prefer for very large files.
- **Destination is a different disk** (for example a local disk): the server streams the file from S3 to the destination. Nothing goes through Cloudflare, but the transfer happens during the request, so very large files are bound by your PHP and proxy timeouts.

With temporary uploads on a local disk nothing changes.

## Documentation

Full documentation is available at **[docs.mmes.dev/filament-file-manager](https://docs.mmes.dev/filament-file-manager)**.

## PRO Version

Need remote disks (S3, GCS, FTP/SFTP), multi-disk switching, Spatie Media Library integration, and more? Check out **[Filament File Manager PRO](https://docs.mmes.dev/filament-file-manager/upgrading-to-pro)**.

## License

The MIT License (MIT). Please see [License File](https://github.com/marcomessa/filament-file-manager/blob/main/LICENSE.md) for more information.
