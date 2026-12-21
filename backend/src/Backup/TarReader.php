<?php
declare(strict_types=1);

namespace App\Backup;

/**
 * Strumieniowy odczyt archiwum ustar zapisanego przez TarWriter.
 * Każda operacja ustawia pozycję w pliku sama, więc generatory (entries, lines) można przeplatać z read/copyEntryTo.
 */
final class TarReader
{
    private const CHUNK = 1024 * 1024;

    /** @param resource $handle */
    private function __construct(private $handle, private readonly string $path)
    {
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /** @throws \RuntimeException gdy pliku nie da się otworzyć */
    public static function open(string $path): self
    {
        error_clear_last();
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Nie można otworzyć archiwum %s: %s', $path, error_get_last()['message'] ?? 'brak pliku'));
        }
        return new self($handle, $path);
    }

    /**
     * @return \Generator<int, array{name: string, size: int, offset: int}> offset = początek danych wpisu w pliku
     * @throws \RuntimeException gdy archiwum jest ucięte, ma błędną sumę kontrolną, niedozwolony wpis lub brak bloków końcowych
     */
    public function entries(): \Generator
    {
        $fileSize = $this->fileSize();
        $position = 0;
        while (true) {
            $block = $this->readAt($position, TarHeader::BLOCK);
            if (strlen($block) < TarHeader::BLOCK) {
                throw new \RuntimeException(sprintf('Archiwum %s jest ucięte (brak bloków końcowych po bajcie %d).', $this->path, $position));
            }
            try {
                $header = TarHeader::decode($block);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException(sprintf('Archiwum %s, bajt %d: %s', $this->path, $position, $e->getMessage()), 0, $e);
            }
            if ($header === null) {
                // Koniec archiwum: dwa zerowe bloki; drugi musi być obecny, inaczej plik został ucięty.
                if ($this->readAt($position + TarHeader::BLOCK, TarHeader::BLOCK) !== str_repeat("\0", TarHeader::BLOCK)) {
                    throw new \RuntimeException(sprintf('Archiwum %s jest ucięte lub uszkodzone (brak drugiego bloku końcowego).', $this->path));
                }
                return;
            }
            $offset = $position + TarHeader::BLOCK;
            $next = $offset + TarHeader::paddedSize($header['size']);
            if ($next > $fileSize) {
                throw new \RuntimeException(sprintf('Archiwum %s jest ucięte (wpis %s).', $this->path, $header['name']));
            }
            yield ['name' => $header['name'], 'size' => $header['size'], 'offset' => $offset];
            $position = $next;
        }
    }

    /**
     * Cała zawartość wpisu w pamięci - tylko dla małych wpisów (manifest, JSON).
     *
     * @throws \RuntimeException gdy wpisu nie ma lub archiwum jest uszkodzone
     */
    public function read(string $name): string
    {
        $entry = $this->find($name);
        $contents = '';
        foreach ($this->chunks($entry) as $chunk) {
            $contents .= $chunk;
        }
        return $contents;
    }

    /**
     * Kopiuje wpis zwrócony przez entries() kawałkami, bez ponownego szukania go od początku archiwum (rozpakowanie
     * jednym przebiegiem). Tworzy nowy plik: istniejącego pliku ani dowiązania symbolicznego nie nadpisuje i za
     * dowiązaniem nie podąża. Przy błędzie usuwa niepełny plik docelowy.
     *
     * @param array{name: string, size: int, offset: int} $entry
     * @throws \RuntimeException gdy plik docelowy już istnieje, archiwum jest uszkodzone lub zapis się nie powiódł
     */
    public function copyEntryTo(array $entry, string $destPath): void
    {
        error_clear_last();
        $dest = @fopen($destPath, 'xb');
        if ($dest === false) {
            throw new \RuntimeException(sprintf('Nie można utworzyć pliku %s: %s', $destPath, error_get_last()['message'] ?? 'nieznany błąd'));
        }
        try {
            foreach ($this->chunks($entry) as $chunk) {
                if (@fwrite($dest, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException(sprintf('Błąd zapisu pliku %s.', $destPath));
                }
            }
            if (!fflush($dest)) {
                throw new \RuntimeException(sprintf('Błąd zapisu pliku %s.', $destPath));
            }
        } catch (\RuntimeException $e) {
            fclose($dest);
            @unlink($destPath);
            throw $e;
        }
        fclose($dest);
    }

    /**
     * Wiersze wpisu tekstowego bez "\n"; pusty ostatni wiersz po końcowym "\n" nie jest zwracany.
     *
     * @return \Generator<int, string>
     * @throws \RuntimeException gdy wpisu nie ma lub archiwum jest uszkodzone
     */
    public function lines(string $name): \Generator
    {
        $buffer = '';
        foreach ($this->chunks($this->find($name)) as $chunk) {
            $buffer .= $chunk;
            $start = 0;
            while (($end = strpos($buffer, "\n", $start)) !== false) {
                yield substr($buffer, $start, $end - $start);
                $start = $end + 1;
            }
            $buffer = substr($buffer, $start);
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    /**
     * @return array{name: string, size: int, offset: int}
     * @throws \RuntimeException gdy wpisu nie ma
     */
    private function find(string $name): array
    {
        foreach ($this->entries() as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }
        throw new \RuntimeException(sprintf('W archiwum %s nie ma wpisu %s.', $this->path, $name));
    }

    /**
     * Dane wpisu kawałkami po CHUNK bajtów.
     *
     * @param array{name: string, size: int, offset: int} $entry
     * @return \Generator<int, string>
     */
    private function chunks(array $entry): \Generator
    {
        $position = $entry['offset'];
        $remaining = $entry['size'];
        while ($remaining > 0) {
            $chunk = $this->readAt($position, min(self::CHUNK, $remaining));
            if ($chunk === '') {
                throw new \RuntimeException(sprintf('Archiwum %s jest ucięte (wpis %s).', $this->path, $entry['name']));
            }
            $position += strlen($chunk);
            $remaining -= strlen($chunk);
            yield $chunk;
        }
    }

    /** Czyta do $length bajtów od $position; krótszy wynik oznacza koniec pliku. */
    private function readAt(int $position, int $length): string
    {
        if (fseek($this->handle, $position) !== 0) {
            throw new \RuntimeException(sprintf('Nie można przejść do bajtu %d archiwum %s.', $position, $this->path));
        }
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($this->handle, $length - strlen($data));
            if ($part === false || $part === '') {
                break;
            }
            $data .= $part;
        }
        return $data;
    }

    private function fileSize(): int
    {
        $stat = fstat($this->handle);
        if ($stat === false) {
            throw new \RuntimeException(sprintf('Nie można odczytać rozmiaru archiwum %s.', $this->path));
        }
        return $stat['size'];
    }
}
