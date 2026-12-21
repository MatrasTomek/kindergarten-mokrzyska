<?php
declare(strict_types=1);

namespace App\Backup;

/**
 * Nagłówek ustar (512 bajtów) wspólny dla TarWriter i TarReader: kodowanie, dekodowanie i reguły nazw.
 * Obsługiwane są tylko zwykłe pliki o bezpiecznych, względnych nazwach.
 */
final class TarHeader
{
    public const BLOCK = 512;
    private const NAME_MAX = 100;
    private const PREFIX_MAX = 155;
    /** Największy rozmiar mieszczący się w 11 cyfrach ósemkowych pola size (8 GiB - 1). */
    private const SIZE_MAX = 0o77777777777;
    private const MAGIC = "ustar\x0000";

    /**
     * @throws \RuntimeException gdy nazwa jest niedozwolona, nie mieści się w ustar (z prefiksem) lub plik jest za duży
     */
    public static function encode(string $name, int $size, int $mtime): string
    {
        self::assertSafeName($name);
        [$prefix, $shortName] = self::split($name);
        if ($size < 0 || $size > self::SIZE_MAX) {
            throw new \RuntimeException(sprintf('Plik %s jest za duży dla formatu ustar (%d bajtów).', $name, $size));
        }
        $header = str_pad($shortName, 100, "\0")
            . self::octal(0o644, 8)
            . self::octal(0, 8)                      // uid
            . self::octal(0, 8)                      // gid
            . self::octal($size, 12)
            . self::octal(max(0, $mtime), 12)
            . str_repeat(' ', 8)                     // suma kontrolna liczona ze spacjami w tym polu
            . '0'                                    // zwykły plik
            . str_repeat("\0", 100)                  // linkname
            . self::MAGIC
            . str_repeat("\0", 32 + 32)              // uname, gname
            . self::octal(0, 8) . self::octal(0, 8)  // devmajor, devminor
            . str_pad($prefix, 155, "\0")
            . str_repeat("\0", 12);
        return substr_replace($header, sprintf('%06o', self::checksum($header)) . "\0 ", 148, 8);
    }

    /**
     * @return array{name: string, size: int}|null null dla zerowego bloku końca archiwum
     * @throws \RuntimeException gdy blok nie jest poprawnym nagłówkiem zwykłego pliku ustar o bezpiecznej nazwie
     */
    public static function decode(string $block): ?array
    {
        if (strlen($block) !== self::BLOCK) {
            throw new \RuntimeException('Niepełny nagłówek wpisu archiwum.');
        }
        if ($block === str_repeat("\0", self::BLOCK)) {
            return null;
        }
        $stored = self::parseOctal(substr($block, 148, 8), 'sumy kontrolnej');
        if ($stored !== self::checksum(substr_replace($block, str_repeat(' ', 8), 148, 8))) {
            throw new \RuntimeException('Błędna suma kontrolna nagłówka wpisu archiwum.');
        }
        if (substr($block, 257, 5) !== 'ustar') {
            throw new \RuntimeException('Wpis archiwum nie jest w formacie ustar.');
        }
        $name = self::field($block, 0, self::NAME_MAX);
        $prefix = self::field($block, 345, self::PREFIX_MAX);
        if ($prefix !== '') {
            $name = $prefix . '/' . $name;
        }
        $type = $block[156];
        if ($type !== '0' && $type !== "\0") {
            throw new \RuntimeException(sprintf('Wpis %s nie jest zwykłym plikiem (typ %s).', $name, json_encode($type)));
        }
        self::assertSafeName($name);
        return ['name' => $name, 'size' => self::parseOctal(substr($block, 124, 12), 'rozmiaru')];
    }

    /** Liczba bajtów danych wpisu razem z dopełnieniem do pełnego bloku. */
    public static function paddedSize(int $size): int
    {
        return intdiv($size + self::BLOCK - 1, self::BLOCK) * self::BLOCK;
    }

    /** @throws \RuntimeException gdy nazwa nie jest bezpieczną ścieżką względną */
    public static function assertSafeName(string $name): void
    {
        $segments = explode('/', $name);
        $safe = $name !== ''
            && !str_contains($name, "\0")
            && !str_contains($name, '\\')
            && !in_array('', $segments, true)
            && !in_array('.', $segments, true)
            && !in_array('..', $segments, true);
        if (!$safe) {
            throw new \RuntimeException(sprintf('Niedozwolona nazwa wpisu archiwum: %s', json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        }
    }

    /**
     * Dzieli ścieżkę na prefix (≤ 155 bajtów) i nazwę (≤ 100 bajtów) przy ostatnim możliwym '/'; nigdy nie przycina.
     *
     * @return array{string, string}
     * @throws \RuntimeException gdy ścieżki nie da się zapisać w ustar
     */
    private static function split(string $name): array
    {
        if (strlen($name) <= self::NAME_MAX) {
            return ['', $name];
        }
        $slash = strrpos(substr($name, 0, self::PREFIX_MAX + 1), '/');
        if ($slash !== false && strlen($name) - $slash - 1 <= self::NAME_MAX) {
            return [substr($name, 0, $slash), substr($name, $slash + 1)];
        }
        throw new \RuntimeException(sprintf('Ścieżka jest za długa dla formatu ustar (max 155 + 100 bajtów, podział na "/"): %s', $name));
    }

    private static function octal(int $value, int $width): string
    {
        return str_pad(decoct($value), $width - 1, '0', STR_PAD_LEFT) . "\0";
    }

    private static function parseOctal(string $field, string $what): int
    {
        $digits = trim($field, " \0");
        if ($digits === '' || strspn($digits, '01234567') !== strlen($digits)) {
            throw new \RuntimeException(sprintf('Niepoprawne pole %s w nagłówku wpisu archiwum.', $what));
        }
        return (int) octdec($digits);
    }

    private static function field(string $block, int $offset, int $length): string
    {
        $value = substr($block, $offset, $length);
        $end = strpos($value, "\0");
        return $end === false ? $value : substr($value, 0, $end);
    }

    private static function checksum(string $header): int
    {
        return array_sum(unpack('C*', $header) ?: []);
    }
}
