<?php
declare(strict_types=1);

namespace App\Support;

use App\Database;
use MongoDB\Driver\Exception\BulkWriteException;

final class Slugger
{
    private const MAP = ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'];

    public static function slugify(string $text): string
    {
        $s = strtr(mb_strtolower(trim($text), 'UTF-8'), self::MAP);
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim(substr(trim($s, '-'), 0, 80), '-');
        return $s === '' ? 'wpis' : $s;
    }

    /** Czy tekst z adresu może być slugiem (w szczególności: poprawne UTF-8, które przyjmie baza). */
    public static function isValid(string $slug): bool
    {
        return preg_match('/^[a-z0-9-]{1,100}\z/', $slug) === 1;
    }

    /**
     * Zapis pod wolnym slugiem. Unikalny indeks odrzuca slug zajęty między sprawdzeniem a zapisem — wtedy bierzemy następny.
     *
     * @template T
     * @param callable(string): bool $exists
     * @param callable(string): T $insert
     * @return T
     */
    public static function insertUnique(string $base, callable $exists, callable $insert): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $insert(self::unique($base, $exists));
            } catch (BulkWriteException $e) {
                if ($try === 5 || !Database::isDuplicateKey($e)) {
                    throw $e;
                }
            }
        }
    }

    /** @param callable(string): bool $exists */
    public static function unique(string $base, callable $exists): string
    {
        $slug = $base;
        for ($i = 2; $exists($slug); $i++) {
            $slug = "$base-$i";
        }
        return $slug;
    }
}
