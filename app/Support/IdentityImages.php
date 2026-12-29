<?php

namespace App\Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The files of an uploaded logo and share image (step 14.879), on the public disk under «identity/». Each upload gets
 * a name of its own from its content, so its address changes with it and no cache shows the old one; earlier files are
 * kept, since emails already sent point at them.
 */
class IdentityImages
{
    /** Keeps the logo as a square PNG of each size and returns their folder, or null if the picture cannot be read. */
    public static function storeLogo(UploadedFile $file): ?string
    {
        if (! $image = self::read($file)) {
            return null;
        }
        $folder = 'identity/logo-'.self::hash($file);
        foreach (SiteIdentity::LOGO_SIZES as $size) {
            $canvas = imagecreatetruecolor($size, $size);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            imagecopyresampled($canvas, $image, 0, 0, 0, 0, $size, $size, imagesx($image), imagesy($image));
            Storage::disk('public')->put("{$folder}/{$size}.png", self::bytes(fn () => imagepng($canvas, null, 9)));
        }

        return $folder;
    }

    /** Keeps the share image as a 1200×630 JPEG, the middle of a picture of another shape, and returns its path. */
    public static function storeShareImage(UploadedFile $file): ?string
    {
        if (! $image = self::read($file)) {
            return null;
        }
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = max(1200 / $width, 630 / $height);
        [$cropWidth, $cropHeight] = [(int) round(1200 / $scale), (int) round(630 / $scale)];
        $canvas = imagecreatetruecolor(1200, 630);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, intdiv($width - $cropWidth, 2), intdiv($height - $cropHeight, 2), 1200, 630, $cropWidth, $cropHeight);
        $path = 'identity/share-'.self::hash($file).'.jpg';
        Storage::disk('public')->put($path, self::bytes(fn () => imagejpeg($canvas, null, 88)));

        return $path;
    }

    private static function read(UploadedFile $file): ?GdImage
    {
        return @imagecreatefromstring((string) $file->getContent()) ?: null;
    }

    private static function hash(UploadedFile $file): string
    {
        return substr(md5((string) $file->getContent()), 0, 10);
    }

    private static function bytes(callable $write): string
    {
        ob_start();
        $write();

        return (string) ob_get_clean();
    }
}
