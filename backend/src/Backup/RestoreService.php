<?php
declare(strict_types=1);

namespace App\Backup;

use App\Config;
use App\Database;

/**
 * Przywraca całą bazę i pliki uploads z archiwum BackupService (uruchamiane lokalnie przez bin/restore-backup.php).
 * Zanim cokolwiek zapisze: potwierdzenie bazy docelowej, --production dla APP_ENV=prod i sprawdzenie całego archiwum.
 */
final class RestoreService
{
    /** Host w seed liście URI: nazwa, IPv4 lub [IPv6], opcjonalnie port. */
    private const HOST_PATTERN = '/^(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)(?::\d{1,5})?$/';

    public function __construct(private readonly Database $db, private readonly Config $config)
    {
    }

    /**
     * Baza docelowa jako `<host(y)>/<MONGO_DB>` - wartość, którą trzeba podać w --confirm. Nigdy z loginem i hasłem.
     * Nie parse_url: ten nie rozumie listy hostów (`h1:27017,h2:27017`), a URI z błędnym hasłem mógłby wyciec w całości.
     *
     * @throws \RuntimeException gdy z MONGO_URI nie da się odczytać hostów
     */
    public function target(): string
    {
        $uri = $this->config->mongoUri;
        $schemeEnd = strpos($uri, '://');
        $rest = $schemeEnd === false ? '' : substr($uri, $schemeEnd + 3);
        $rest = substr($rest, 0, strcspn($rest, '?#'));
        // Dane logowania kończą się ostatnim "@" przed opcjami; "/" w niezakodowanym haśle nie może więc uciąć hosta.
        $at = strrpos($rest, '@');
        if ($at !== false) {
            $rest = substr($rest, $at + 1);
        }
        $hosts = explode('/', $rest, 2)[0];
        foreach (explode(',', $hosts) as $host) {
            if (preg_match(self::HOST_PATTERN, $host) !== 1) {
                throw new \RuntimeException('Nie można odczytać hosta bazy z MONGO_URI (oczekiwano mongodb://host[:port] lub mongodb+srv://host).');
            }
        }
        return $hosts . '/' . $this->config->mongoDb;
    }

    /**
     * Sprawdza całe archiwum i zwraca, co zostałoby przywrócone. Niczego nie zapisuje.
     *
     * @return array{target: string, createdAt: string, collections: array<string, int>, files: int, bytes: int}
     * @throws \RuntimeException gdy archiwum jest nieczytelne, uszkodzone lub w nieobsługiwanym formacie
     */
    public function plan(string $archive): array
    {
        $manifest = (new ArchiveValidator())->validate(TarReader::open($archive));
        return [
            'target' => $this->target(),
            'createdAt' => $manifest['createdAt'],
            'collections' => $manifest['collections'],
            'files' => $manifest['files'],
            'bytes' => $manifest['bytes'],
        ];
    }

    /**
     * Usuwa obecne dane kolekcji z kopii i wstawia te z archiwum, czyści sesje, odtwarza indeksy,
     * a pliki z uploads/ rozpakowuje do pustego lub nieistniejącego katalogu $uploadsOut.
     *
     * @return array{collections: array<string, int>, files: int} liczba przywróconych dokumentów i plików
     * @throws \RuntimeException przy odmowie (przed jakimkolwiek zapisem) lub błędzie przywracania
     */
    public function restore(string $archive, string $uploadsOut, string $confirm, bool $production): array
    {
        $target = $this->target();
        if ($confirm !== $target) {
            throw new \RuntimeException(sprintf(
                'Potwierdzenie --confirm=%s nie zgadza się z bazą docelową. Aby przywrócić do tej bazy, podaj dokładnie --confirm=%s. Nic nie zostało zmienione.',
                $confirm,
                $target
            ));
        }
        if ($this->config->isProd() && !$production) {
            throw new \RuntimeException(sprintf(
                'Baza %s jest produkcyjna (APP_ENV inne niż dev i test) - przywrócenie bazy produkcyjnej wymaga dodatkowo --production. Nic nie zostało zmienione.',
                $target
            ));
        }
        $reader = TarReader::open($archive);
        (new ArchiveValidator())->validate($reader);
        $outDir = $this->prepareUploadsOut($uploadsOut);

        // Najpierw pliki (zapis tylko lokalnie): błąd dysku nie zostawi bazy przywróconej bez zdjęć.
        $files = $this->extractUploads($reader, $outDir);
        return ['collections' => $this->restoreDatabase($reader), 'files' => $files];
    }

    /** Katalog na pliki: nowy albo pusty, nie dowiązanie; zwraca jego ścieżkę kanoniczną. */
    private function prepareUploadsOut(string $uploadsOut): string
    {
        $dir = rtrim($uploadsOut, '/');
        if ($dir === '' || is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
            throw new \RuntimeException(sprintf('%s nie może być katalogiem na pliki uploads (to plik albo dowiązanie) - wskaż inny przez --uploads-out.', $uploadsOut));
        }
        if (is_dir($dir)) {
            $entries = scandir($dir);
            if ($entries === false || array_diff($entries, ['.', '..']) !== []) {
                throw new \RuntimeException(sprintf('Katalog %s nie jest pusty - wskaż pusty lub nieistniejący katalog przez --uploads-out. Nic nie zostało zmienione.', $uploadsOut));
            }
        } elseif (!@mkdir($dir, 0755, true)) {
            throw new \RuntimeException(sprintf('Nie można utworzyć katalogu %s.', $uploadsOut));
        }
        $real = realpath($dir);
        if ($real === false) {
            throw new \RuntimeException(sprintf('Nie można odczytać ścieżki katalogu %s.', $uploadsOut));
        }
        return $real;
    }

    /** Jeden przebieg po archiwum; każdy plik powstaje jako nowy, wewnątrz $root, bez podążania za dowiązaniami. */
    private function extractUploads(TarReader $reader, string $root): int
    {
        $files = 0;
        foreach ($reader->entries() as $entry) {
            if (!str_starts_with($entry['name'], ArchiveValidator::UPLOADS)) {
                continue;
            }
            $relative = substr($entry['name'], strlen(ArchiveValidator::UPLOADS));
            $parent = $this->makeParentDirs($root, $relative);
            $real = realpath($parent);
            if ($real === false || ($real !== $root && !str_starts_with($real, $root . '/'))) {
                throw new \RuntimeException(sprintf('Wpis %s wychodzi poza katalog %s.', $entry['name'], $root));
            }
            $reader->copyEntryTo($entry, $real . '/' . basename($relative));
            $files++;
        }
        return $files;
    }

    /** Tworzy katalogi nadrzędne ścieżki względnej krok po kroku; odmawia "..", "." i dowiązań po drodze. */
    private function makeParentDirs(string $root, string $relative): string
    {
        $segments = explode('/', $relative);
        array_pop($segments);
        $path = $root;
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \RuntimeException(sprintf('Niedozwolona ścieżka pliku w archiwum: %s', $relative));
            }
            $path .= '/' . $segment;
            if (is_link($path) || (file_exists($path) && !is_dir($path))) {
                throw new \RuntimeException(sprintf('%s nie jest katalogiem - nie można rozpakować %s.', $path, $relative));
            }
            if (!is_dir($path) && !@mkdir($path, 0755)) {
                throw new \RuntimeException(sprintf('Nie można utworzyć katalogu %s.', $path));
            }
        }
        return $path;
    }

    /** @return array<string, int> */
    private function restoreDatabase(TarReader $reader): array
    {
        $codec = new CollectionCodec();
        $counts = [];
        foreach (BackupCollections::NAMES as $name) {
            $collection = $this->db->collection($name);
            try {
                $collection->deleteMany([]);
                $counts[$name] = $codec->import($collection, $reader->lines(ArchiveValidator::collectionEntry($name)));
            } catch (\Throwable $e) {
                throw new \RuntimeException(sprintf(
                    'Przywracanie przerwane przy kolekcji %s: %s Baza jest niepełna - usuń przyczynę i uruchom przywracanie ponownie.',
                    $name,
                    $e->getMessage()
                ), 0, $e);
            }
        }
        // Wszyscy logują się ponownie: sesje sprzed kopii wskazywałyby na nieaktualny stan kont.
        $this->db->collection('sessions')->deleteMany([]);
        $this->db->ensureIndexes();
        return $counts;
    }
}
