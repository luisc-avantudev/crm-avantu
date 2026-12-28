<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Storage;

/**
 * Mailrelay needs the pictures of an email at a public HTTPS address instead of
 * inside it. The campaign always keeps them inline, so its sender can change; on
 * the way to Bridge each one is stored under the hash of its bytes (the same
 * picture is stored once) and replaced by its address. They are never deleted:
 * emails already delivered keep asking for them.
 */
final class HostedImages
{
    private const TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];

    private const DATA_URI = '/data:image\/[a-z0-9.+-]+;base64,([A-Za-z0-9+\/=\s]+)/i';

    /** The HTML with every inline image replaced by its public address. The tenant must be the one in context. */
    public static function publish(Tenant $tenant, string $html): string
    {
        return preg_replace_callback(self::DATA_URI, function (array $match) use ($tenant): string {
            $bytes = (string) base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);
            $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
            $extension = $info === false ? null : (self::TYPES[$info[2]] ?? null);
            if ($extension === null) {
                throw new BridgeError('Una imagen del correo está dañada o no es PNG, JPEG ni WebP. Quítala y súbela otra vez.', 422);
            }
            $file = hash('sha256', $bytes).'.'.$extension;
            $url = self::url($tenant, $file);
            if (! BridgeWebhook::isPublic($url)) {
                throw new BridgeError('Mailrelay necesita las imágenes en una dirección pública con HTTPS, y este CRM corre en '.config('app.url').'. Quita las imágenes o envía la campaña por SMTP.', 422);
            }
            $disk = Storage::disk('tenant');
            if (! $disk->exists(self::path($file)) && ! $disk->put(self::path($file), $bytes)) {
                throw new BridgeError('No se pudo guardar una imagen del correo. Intenta de nuevo.', 500);
            }

            return $url;
        }, $html) ?? $html;
    }

    public static function path(string $file): string
    {
        return 'email-images/'.$file;
    }

    private static function url(Tenant $tenant, string $file): string
    {
        return rtrim((string) config('app.url'), '/').'/api/email-images/'.$tenant->slug.'/'.$file;
    }
}
