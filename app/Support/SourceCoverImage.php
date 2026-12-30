<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The file of a source's cover uploaded in the panel (step 14.925), on the public disk (the persistent volume in
 * production) under «sources/covers/». Its name holds a hash of its content, so a new cover has a new address and no
 * cache shows the old one; earlier files are kept, since a rollback in the audit log points back at them.
 */
class SourceCoverImage
{
    /** The largest size a cover is kept in, as the covers of the repository (step 14.26) */
    private const WIDTH = 640;

    private const HEIGHT = 960;

    /** Keeps the picture as a WebP within the largest size and returns its path, or null if it cannot be read. */
    public static function store(string $code, UploadedFile $file): ?string
    {
        $content = (string) $file->getContent();
        if (! $image = @imagecreatefromstring($content)) {
            return null;
        }
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = min(1, self::WIDTH / $width, self::HEIGHT / $height);
        [$toWidth, $toHeight] = [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
        $canvas = imagecreatetruecolor($toWidth, $toHeight);
        // what is transparent in the upload is white paper
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $toWidth, $toHeight, $width, $height);
        ob_start();
        imagewebp($canvas, null, 82);
        $path = "sources/covers/{$code}-" . substr(md5($content), 0, 10) . '.webp';

        return Storage::disk('public')->put($path, (string) ob_get_clean()) ? $path : null;
    }
}
