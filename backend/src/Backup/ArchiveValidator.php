<?php
declare(strict_types=1);

namespace App\Backup;

/**
 * Układ archiwum kopii i jego pełne sprawdzenie - jedno dla obu stron: BackupArchive::verify (przed nadaniem
 * końcowej nazwy) i RestoreService (przed jakimkolwiek zapisem). Archiwum, które przeszło weryfikację kopii,
 * przyjmie więc także przywracanie.
 *
 * Układ: manifest.json, db/<kolekcja>.json (Extended JSON, wiersz na dokument), uploads/<ścieżka>.
 */
final class ArchiveValidator
{
    public const FORMAT = 1;
    public const MANIFEST = 'manifest.json';
    public const UPLOADS = 'uploads/';

    public static function collectionEntry(string $name): string
    {
        return 'db/' . $name . '.json';
    }

    /**
     * Pełna lista wpisów (ucięcie, sumy kontrolne, bezpieczne nazwy, brak nadmiarowych i powtórzonych wpisów),
     * manifest, liczba i łączny rozmiar plików uploads oraz każdy wiersz każdej kolekcji.
     *
     * @return array{format: int, createdAt: string, collections: array<string, int>, files: int, bytes: int} manifest w kanonicznej postaci (kolekcje w kolejności BackupCollections::NAMES)
     * @throws \RuntimeException gdy archiwum jest uszkodzone, niepełne albo niezgodne z manifestem
     */
    public function validate(TarReader $reader): array
    {
        $expected = [self::MANIFEST => false];
        foreach (BackupCollections::NAMES as $name) {
            $expected[self::collectionEntry($name)] = false;
        }
        $uploads = [];
        $bytes = 0;
        foreach ($reader->entries() as $entry) {
            $name = $entry['name'];
            if (str_starts_with($name, self::UPLOADS) && strlen($name) > strlen(self::UPLOADS) && !isset($uploads[$name])) {
                $uploads[$name] = true;
                $bytes += $entry['size'];
                continue;
            }
            if (($expected[$name] ?? true) === true) {
                throw new \RuntimeException(sprintf('Nieoczekiwany lub powtórzony wpis %s w archiwum - to nie jest kopia tej strony albo plik jest uszkodzony.', $name));
            }
            $expected[$name] = true;
        }
        $missing = array_keys($expected, false, true);
        if ($missing !== []) {
            throw new \RuntimeException(sprintf('W archiwum brakuje: %s.', implode(', ', $missing)));
        }

        $manifest = $this->manifest($reader);
        $files = count($uploads);
        if ($files !== $manifest['files']) {
            throw new \RuntimeException(sprintf('Archiwum ma %d plików uploads, a manifest podaje %d.', $files, $manifest['files']));
        }
        if ($bytes !== $manifest['bytes']) {
            throw new \RuntimeException(sprintf('Pliki uploads w archiwum mają %d bajtów, a manifest podaje %d.', $bytes, $manifest['bytes']));
        }
        $codec = new CollectionCodec();
        foreach ($manifest['collections'] as $name => $count) {
            $actual = $codec->validate($name, $reader->lines(self::collectionEntry($name)));
            if ($actual !== $count) {
                throw new \RuntimeException(sprintf('Kolekcja %s ma w archiwum %d dokumentów, a manifest podaje %d.', $name, $actual, $count));
            }
        }
        return $manifest;
    }

    /** @return array{format: int, createdAt: string, collections: array<string, int>, files: int, bytes: int} */
    private function manifest(TarReader $reader): array
    {
        try {
            $manifest = json_decode($reader->read(self::MANIFEST), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('%s w archiwum nie jest poprawnym JSON-em: %s', self::MANIFEST, $e->getMessage()), 0, $e);
        }
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
            throw new \RuntimeException(sprintf(
                'Nieobsługiwany format kopii w %s: %s (obsługiwany: %d).',
                self::MANIFEST,
                json_encode(is_array($manifest) ? $manifest['format'] ?? null : null),
                self::FORMAT
            ));
        }
        $collections = $manifest['collections'] ?? null;
        $valid = is_string($manifest['createdAt'] ?? null)
            && is_int($manifest['files'] ?? null) && $manifest['files'] >= 0
            && is_int($manifest['bytes'] ?? null) && $manifest['bytes'] >= 0
            && is_array($collections);
        if (!$valid) {
            throw new \RuntimeException(sprintf('Niepełny %s w archiwum (createdAt, collections, files, bytes).', self::MANIFEST));
        }
        $keys = array_keys($collections);
        sort($keys);
        $names = BackupCollections::NAMES;
        sort($names);
        if ($keys !== $names || array_filter($collections, fn (mixed $count): bool => !is_int($count) || $count < 0) !== []) {
            throw new \RuntimeException(sprintf('Liczniki kolekcji w %s nie pasują do listy kolekcji kopii (%s).', self::MANIFEST, implode(', ', BackupCollections::NAMES)));
        }
        $counts = [];
        foreach (BackupCollections::NAMES as $name) {
            $counts[$name] = $collections[$name];
        }
        return ['format' => self::FORMAT, 'createdAt' => $manifest['createdAt'], 'collections' => $counts, 'files' => $manifest['files'], 'bytes' => $manifest['bytes']];
    }
}
