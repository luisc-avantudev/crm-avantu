<?php

namespace App\Domain\Communications\Campaigns;

/**
 * Bridge's limits for the HTML of an email campaign, checked before sending it:
 * at most 60,000 bytes of markup and five static PNG, JPEG or WebP images inline
 * as data URIs (400 KiB each, 960 KiB in all). Bridge does not download remote
 * images, so they are refused here with a clear message.
 */
final class EmailHtml
{
    public const MAX_MARKUP = 60_000;

    public const MAX_IMAGES = 5;

    public const MAX_IMAGE = 400 * 1024;

    public const MAX_IMAGES_TOTAL = 960 * 1024;

    /** What Bridge accepts in the html field (markup plus base64 images). */
    public const MAX_LENGTH = 1_450_000;

    private const DATA_URI = '/data:(image\/[a-z0-9.+-]+);base64,([A-Za-z0-9+\/=\s]+)/i';

    /** @return list<string> what is wrong, in Spanish; empty when it fits */
    public static function problems(string $html): array
    {
        $problems = [];
        $markup = preg_replace(self::DATA_URI, 'data:', $html) ?? $html;
        if (strlen($markup) > self::MAX_MARKUP) {
            $problems[] = 'El diseño ocupa '.self::kb(strlen($markup)).' KB sin imágenes; el máximo es 60 KB. Simplifícalo o divídelo.';
        }
        preg_match_all(self::DATA_URI, $html, $images, PREG_SET_ORDER);
        if (count($images) > self::MAX_IMAGES) {
            $problems[] = 'El correo tiene '.count($images).' imágenes; el máximo es '.self::MAX_IMAGES.'.';
        }
        $total = 0;
        foreach ($images as $index => [, $type, $data]) {
            $bytes = (int) floor(strlen((string) preg_replace('/\s+/', '', $data)) * 3 / 4);
            $total += $bytes;
            if (! in_array(strtolower($type), ['image/png', 'image/jpeg', 'image/webp'], true)) {
                $problems[] = 'La imagen '.($index + 1).' es '.$type.'; usa PNG, JPEG o WebP.';
            } elseif ($bytes > self::MAX_IMAGE) {
                $problems[] = 'La imagen '.($index + 1).' pesa '.self::kb($bytes).' KB; el máximo por imagen es 400 KB.';
            }
        }
        if ($total > self::MAX_IMAGES_TOTAL) {
            $problems[] = 'Las imágenes suman '.self::kb($total).' KB; el máximo es 960 KB.';
        }
        if (preg_match('/<img\b[^>]*\bsrc\s*=\s*["\']?\s*(https?:|\/\/)/i', $html) === 1) {
            $problems[] = 'Bridge no descarga imágenes de internet: súbelas desde tu equipo para incrustarlas en el correo.';
        }

        return $problems;
    }

    private static function kb(int $bytes): string
    {
        return number_format($bytes / 1024, 0, ',', '.');
    }
}
