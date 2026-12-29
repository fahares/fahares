<?php

namespace App\Mcp\Tools;

use App\Models\Source;
use App\Models\SourceVolume;

/** A volume of a source by the source's code and the volume's number, and the file of one scanned page of it. */
class SourcePages
{
    public static function volume(string $code, int $number): ?SourceVolume
    {
        $source = Source::byCode($code);

        return $source ? $source->volumes()->where('volume_number', $number)->orderBy('id')->first()?->setRelation('source', $source) : null;
    }

    /** storage/app/public/catalogs/{code}/vNN/pNNNN.webp, or null when the page has no image */
    public static function imagePath(SourceVolume $volume, int $page): ?string
    {
        // the folder of a volume's scans is named by its own facsimile code, as PageImages reads it
        $code = (string) $volume->facsimile_code;
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $code)) {
            return null;
        }
        $path = storage_path(sprintf('app/public/catalogs/%s/v%02d/p%04d.webp', $code, $volume->volume_number, $page));

        return is_file($path) ? $path : null;
    }
}
