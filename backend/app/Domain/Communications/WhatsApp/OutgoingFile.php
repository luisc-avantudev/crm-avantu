<?php

namespace App\Domain\Communications\WhatsApp;

use Illuminate\Http\UploadedFile;

/** A file an agent sends to a customer: what WhatsApp accepts and how each kind is sent. */
final readonly class OutgoingFile
{
    /** WhatsApp takes images up to 5 MB, and audio and video up to 16 MB; documents use the same top here. */
    public const MAX_KB = ['image' => 5 * 1024, 'audio' => 16 * 1024, 'video' => 16 * 1024, 'document' => 16 * 1024];

    /** Extension => kind. The content must also match (see MIME_TYPES). */
    public const KINDS = [
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image',
        'mp3' => 'audio', 'm4a' => 'audio', 'aac' => 'audio', 'amr' => 'audio', 'ogg' => 'audio',
        'mp4' => 'video', '3gp' => 'video',
        'pdf' => 'document', 'txt' => 'document', 'doc' => 'document', 'docx' => 'document', 'xls' => 'document', 'xlsx' => 'document', 'ppt' => 'document', 'pptx' => 'document',
    ];

    /** What the content of each kind may look like; Office files are ZIP or OLE containers. */
    private const MIME_TYPES = [
        'image' => ['image/jpeg', 'image/png'],
        'audio' => ['audio/*', 'video/mp4', 'application/ogg', 'video/ogg'],
        'video' => ['video/*'],
        'document' => [
            'application/pdf', 'text/plain', 'application/zip', 'application/x-ole-storage', 'application/cdfv2', 'application/msword',
            'application/vnd.ms-*', 'application/vnd.openxmlformats-officedocument.*',
        ],
    ];

    private function __construct(public string $kind, public string $name, public string $contents) {}

    public static function from(UploadedFile $file): self
    {
        $name = trim((string) preg_replace('/[\x00-\x1f\/\\\\]+/u', ' ', $file->getClientOriginalName()));

        return new self(self::kind($file) ?? 'document', mb_strlen($name) > 150 ? mb_substr($name, -150) : $name, (string) $file->get());
    }

    /** Why WhatsApp would not take the file, or null when it can be sent. */
    public static function problem(UploadedFile $file): ?string
    {
        $kind = self::kind($file);
        if ($kind === null) {
            return 'WhatsApp no acepta este tipo de archivo. Usa JPG, PNG, PDF, Word, Excel, PowerPoint, TXT, MP3, M4A, OGG o MP4.';
        }
        if (! str($file->getMimeType() ?? '')->lower()->is(self::MIME_TYPES[$kind])) {
            return 'El contenido del archivo no corresponde a su extensión.';
        }
        $max = self::MAX_KB[$kind];

        return $file->getSize() > $max * 1024 ? 'El archivo es muy pesado para WhatsApp: el máximo es '.($max / 1024).' MB.' : null;
    }

    /**
     * The message as Meta takes it, once the file is uploaded. Audio has no caption.
     *
     * @return array<string, mixed>
     */
    public static function payload(string $kind, string $mediaId, ?string $caption, ?string $name): array
    {
        return ['type' => $kind, $kind => array_filter([
            'id' => $mediaId,
            'caption' => $kind === 'audio' ? null : $caption,
            'filename' => $kind === 'document' ? $name : null,
        ], filled(...))];
    }

    private static function kind(UploadedFile $file): ?string
    {
        return self::KINDS[strtolower($file->getClientOriginalExtension())] ?? null;
    }
}
