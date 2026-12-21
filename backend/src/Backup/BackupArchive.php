<?php
declare(strict_types=1);

namespace App\Backup;

use App\Database;

/**
 * Zapis archiwum kopii (układ: ArchiveValidator) jednym strumieniowym przebiegiem i ponowne sprawdzenie całości
 * tym samym walidatorem co przywracanie, zanim archiwum dostanie końcową nazwę.
 */
final class BackupArchive
{
    /** Plik roboczy eksportu kolekcji obok `.part`; końcówka `.part`, więc po przerwanym przebiegu sprząta go następny. */
    private const DB_TEMP = 'db-export.part';

    private readonly string $uploadDir;
    /** @var \Closure(): list<array{string, int}> */
    private readonly \Closure $listUploads;

    /**
     * @param (\Closure(): list<array{string, int}>)|null $listUploads zastępuje przeglądanie katalogu uploads - tylko
     *        w testach (np. plik zmieniony między listą a kopiowaniem); null = uploadFiles() czyta $uploadDir
     */
    public function __construct(private readonly Database $db, string $uploadDir, ?\Closure $listUploads = null)
    {
        $this->uploadDir = rtrim($uploadDir, '/');
        $this->listUploads = $listUploads ?? $this->scanUploads(...);
    }

    /**
     * Zwykłe pliki z uploads/ (rekurencyjnie, bez dowiązań symbolicznych), posortowane po ścieżce względnej.
     * Rozmiary służą tylko do oszacowania potrzebnego miejsca - manifest liczy bajty faktycznie zapisane.
     *
     * @return list<array{string, int}> [ścieżka względna, rozmiar]
     * @throws \RuntimeException gdy katalogu uploads nie ma (kopia bez zdjęć byłaby niepełna)
     */
    public function uploadFiles(): array
    {
        return ($this->listUploads)();
    }

    /**
     * Zapis jednym przebiegiem: kolekcje, pliki z uploads/, na końcu manifest z licznikami tego, co faktycznie
     * trafiło do archiwum. Kolekcje idą wiersz po wierszu przez plik roboczy, więc pamięć nie rośnie z rozmiarem bazy.
     * Pliki są listowane dopiero po eksporcie bazy: wpis dodany w trakcie eksportu nie wskaże zdjęcia spoza archiwum.
     * Plik usunięty między listą a kopiowaniem przerywa zapis (kopia powtórzy się przy następnym uruchomieniu crona).
     *
     * @return array{format: int, createdAt: string, collections: array<string, int>, files: int, bytes: int} zapisany manifest
     * @throws \RuntimeException gdy eksport, odczyt pliku lub zapis archiwum się nie powiódł
     */
    public function write(string $part, \DateTimeImmutable $now): array
    {
        $writer = TarWriter::open($part);
        // Zanim trafią tam hashe haseł: archiwum nie może być czytelne dla innych użytkowników serwera.
        if (!chmod($part, 0600)) {
            throw new \RuntimeException(sprintf('Nie można ustawić uprawnień 0600 pliku %s.', $part));
        }
        $temp = dirname($part) . '/' . self::DB_TEMP;
        $counts = [];
        try {
            foreach (BackupCollections::NAMES as $collection) {
                $counts[$collection] = $this->exportToFile($collection, $temp);
                $writer->addFile(ArchiveValidator::collectionEntry($collection), $temp);
            }
        } finally {
            @unlink($temp);
        }
        $files = 0;
        $bytes = 0;
        foreach ($this->uploadFiles() as [$relative]) {
            $bytes += $writer->addFile(ArchiveValidator::UPLOADS . $relative, $this->uploadDir . '/' . $relative);
            $files++;
        }
        $manifest = [
            'format' => ArchiveValidator::FORMAT,
            'createdAt' => $now->format(\DateTimeInterface::ATOM),
            'collections' => $counts,
            'files' => $files,
            'bytes' => $bytes,
        ];
        $writer->addString(ArchiveValidator::MANIFEST, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $writer->close();
        return $manifest;
    }

    /** Eksportuje kolekcję do pliku (tryb 0600 - są tam hashe haseł), wiersz po wierszu; zwraca liczbę dokumentów. */
    private function exportToFile(string $collection, string $path): int
    {
        error_clear_last();
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Nie można utworzyć pliku roboczego %s: %s', $path, error_get_last()['message'] ?? 'nieznany błąd'));
        }
        try {
            if (!chmod($path, 0600)) {
                throw new \RuntimeException(sprintf('Nie można ustawić uprawnień 0600 pliku %s.', $path));
            }
            $count = (new CollectionCodec())->export($this->db->collection($collection), function (string $line) use ($handle, $path): void {
                $line .= "\n";
                if (@fwrite($handle, $line) !== strlen($line)) {
                    throw new \RuntimeException(sprintf('Błąd zapisu pliku roboczego %s.', $path));
                }
            });
        } finally {
            $closed = fclose($handle);
        }
        if (!$closed) {
            throw new \RuntimeException(sprintf('Błąd zapisu pliku roboczego %s.', $path));
        }
        return $count;
    }

    /**
     * Czyta archiwum od nowa walidatorem przywracania (ArchiveValidator) i porównuje manifest z zapisanym.
     *
     * @param array{format: int, createdAt: string, collections: array<string, int>, files: int, bytes: int} $manifest
     * @throws \RuntimeException gdy archiwum nie przeszłoby sprawdzenia przy przywracaniu
     */
    public function verify(string $part, array $manifest): void
    {
        try {
            $actual = (new ArchiveValidator())->validate(TarReader::open($part));
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Weryfikacja kopii: ' . $e->getMessage(), 0, $e);
        }
        if ($actual !== $manifest) {
            throw new \RuntimeException('Weryfikacja kopii: manifest w archiwum różni się od zapisanego.');
        }
    }

    /** @return list<array{string, int}> */
    private function scanUploads(): array
    {
        if (!is_dir($this->uploadDir)) {
            throw new \RuntimeException(sprintf('Katalog uploads %s nie istnieje - kopia bez zdjęć byłaby niepełna.', $this->uploadDir));
        }
        $files = [];
        // Bez FOLLOW_SYMLINKS: dowiązania do katalogów nie są przeglądane, dowiązania do plików pomijamy niżej.
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploadDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $files[] = [substr($file->getPathname(), strlen($this->uploadDir) + 1), (int) $file->getSize()];
        }
        usort($files, fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        return $files;
    }
}
