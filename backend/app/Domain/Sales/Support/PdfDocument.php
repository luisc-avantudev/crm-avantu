<?php

namespace App\Domain\Sales\Support;

/**
 * A minimal PDF 1.4 writer for business documents (quotes): text in the
 * standard Helvetica fonts (WinAnsi, so Spanish accents print), lines and
 * filled rectangles, on A4 pages. No dependency and no external fonts.
 * Coordinates are in points from the top-left corner of the page.
 */
final class PdfDocument
{
    public const WIDTH = 595.28;

    public const HEIGHT = 841.89;

    /** Helvetica and Helvetica-Bold widths (1/1000 em) for ASCII 32–126. */
    private const REGULAR = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    private const BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];

    /** @var array<int, string> content stream of each page */
    private array $pages = [];

    private int $current = -1;

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->current = count($this->pages) - 1;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function setPage(int $index): void
    {
        $this->current = $index;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $color  RGB 0–1
     */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $align = 'left', array $color = [0.1, 0.12, 0.2]): void
    {
        if ($text === '') {
            return;
        }
        $width = $this->width($text, $size, $bold);
        $left = match ($align) {
            'right' => $x - $width,
            'center' => $x - $width / 2,
            default => $x,
        };
        $this->write(sprintf(
            "BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $this->rgb($color), $bold ? 'F2' : 'F1', $size, $left, self::HEIGHT - $y, $this->escape($text),
        ));
    }

    /** @param array{0: float, 1: float, 2: float} $color */
    public function line(float $x1, float $y1, float $x2, float $y2, array $color = [0.85, 0.87, 0.9], float $width = 0.75): void
    {
        $this->write(sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $this->rgb($color), $width, $x1, self::HEIGHT - $y1, $x2, self::HEIGHT - $y2));
    }

    /** @param array{0: float, 1: float, 2: float} $color */
    public function rect(float $x, float $y, float $width, float $height, array $color): void
    {
        $this->write(sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $this->rgb($color), $x, self::HEIGHT - $y - $height, $width, $height));
    }

    /** Text width in points. */
    public function width(string $text, float $size, bool $bold = false): float
    {
        $table = $bold ? self::BOLD : self::REGULAR;
        $ascii = $this->ascii($text);
        $units = 0;
        foreach (str_split($ascii) as $char) {
            $code = ord($char);
            $units += $code >= 32 && $code <= 126 ? $table[$code - 32] : 556;
        }

        return $units * $size / 1000;
    }

    /**
     * Splits text into lines that fit the width (words longer than a line are cut).
     *
     * @return list<string>
     */
    public function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $current = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;
                if ($this->width($candidate, $size, $bold) <= $width) {
                    $current = $candidate;

                    continue;
                }
                if ($current !== '') {
                    $lines[] = $current;
                }
                while ($this->width($word, $size, $bold) > $width && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word);
                    while ($cut > 1 && $this->width(mb_substr($word, 0, $cut), $size, $bold) > $width) {
                        $cut--;
                    }
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $current = $word;
            }
            $lines[] = $current;
        }

        return $lines;
    }

    public function output(): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $next = 5;
        foreach ($this->pages as $content) {
            $page = $next++;
            $stream = $next++;
            $kids[] = "{$page} 0 R";
            $objects[$page] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $stream);
            $compressed = gzcompress($content);
            $objects[$stream] = $compressed === false
                ? '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream"
                : '<< /Length '.strlen($compressed)." /Filter /FlateDecode >>\nstream\n".$compressed."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function write(string $operator): void
    {
        if ($this->current < 0) {
            $this->addPage();
        }
        $this->pages[$this->current] .= $operator;
    }

    /** @param array{0: float, 1: float, 2: float} $color */
    private function rgb(array $color): string
    {
        return sprintf('%.3F %.3F %.3F', $color[0], $color[1], $color[2]);
    }

    private function escape(string $text): string
    {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $encoded === false ? $this->ascii($text) : $encoded);
    }

    /** ASCII approximation, used to measure accented text with the base letter widths. */
    private function ascii(string $text): string
    {
        static $transliterator = null;
        $transliterator ??= class_exists(\Transliterator::class) ? (\Transliterator::create('Any-Latin; Latin-ASCII') ?? false) : false;
        $plain = $transliterator !== false ? $transliterator->transliterate($text) : null;
        if (! is_string($plain)) {
            $plain = @iconv('UTF-8', 'ASCII//TRANSLIT', $text);
        }

        return is_string($plain) ? $plain : $text;
    }
}
