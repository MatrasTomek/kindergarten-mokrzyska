<?php
declare(strict_types=1);

namespace App\Backup;

/**
 * Strumieniowy zapis archiwum tar w formacie ustar (POSIX.1-1988), bez kompresji i bez rozszerzeń phar/zip.
 * Zapisuje tylko zwykłe pliki; pamięć nie zależy od rozmiaru plików (kopiowanie kawałkami po 1 MiB).
 */
final class TarWriter
{
    private const CHUNK = 1024 * 1024;

    private ?\RuntimeException $failure = null;

    /** @param resource|null $handle */
    private function __construct(private $handle, private readonly string $path)
    {
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /** @throws \RuntimeException gdy nie da się utworzyć pliku */
    public static function open(string $path): self
    {
        error_clear_last();
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Nie można utworzyć archiwum %s: %s', $path, self::lastError()));
        }
        return new self($handle, $path);
    }

    /**
     * Dopisuje plik z dysku (mtime z pliku, tryb 0644), czytając go kawałkami. Rozmiar wpisu to rozmiar pliku
     * w chwili otwarcia; dopisane później bajty są pomijane, a skrócenie pliku w trakcie przerywa zapis.
     *
     * @return int liczba bajtów danych zapisanych we wpisie (bez nagłówka i dopełnienia)
     * @throws \RuntimeException gdy nazwa jest niedozwolona, pliku nie da się czytać, zmienił rozmiar w trakcie lub zapis się nie powiódł
     */
    public function addFile(string $name, string $sourcePath): int
    {
        $handle = $this->handle();
        error_clear_last();
        $source = is_file($sourcePath) ? @fopen($sourcePath, 'rb') : false;
        if ($source === false) {
            throw new \RuntimeException(sprintf('Nie można odczytać pliku %s: %s', $sourcePath, self::lastError()));
        }
        try {
            $stat = fstat($source);
            if ($stat === false) {
                throw new \RuntimeException(sprintf('Nie można odczytać rozmiaru pliku %s.', $sourcePath));
            }
            $size = $stat['size'];
            $header = TarHeader::encode($name, $size, $stat['mtime']);
            $this->writeEntry($handle, $header, $size, function () use ($handle, $source, $sourcePath, $size): void {
                $remaining = $size;
                while ($remaining > 0) {
                    $chunk = fread($source, min(self::CHUNK, $remaining));
                    if ($chunk === false || $chunk === '') {
                        throw new \RuntimeException(sprintf('Plik %s skrócił się podczas archiwizacji.', $sourcePath));
                    }
                    $this->write($handle, $chunk);
                    $remaining -= strlen($chunk);
                }
            });
        } finally {
            fclose($source);
        }
        return $size;
    }

    /** @throws \RuntimeException gdy nazwa jest niedozwolona lub zapis się nie powiódł */
    public function addString(string $name, string $contents): void
    {
        $handle = $this->handle();
        $header = TarHeader::encode($name, strlen($contents), time());
        $this->writeEntry($handle, $header, strlen($contents), fn () => $this->write($handle, $contents));
    }

    /**
     * Dopisuje dwa zerowe bloki końca archiwum i zamyka plik.
     *
     * @throws \RuntimeException gdy zapis lub zamknięcie się nie powiodło
     */
    public function close(): void
    {
        $handle = $this->handle();
        try {
            $this->write($handle, str_repeat("\0", 2 * TarHeader::BLOCK));
        } catch (\RuntimeException $e) {
            $this->fail($handle, $e);
            throw $e;
        }
        $this->handle = null;
        if (!fflush($handle) || !fclose($handle)) {
            throw new \RuntimeException(sprintf('Nie można zamknąć archiwum %s.', $this->path));
        }
    }

    /** @return resource */
    private function handle()
    {
        if ($this->failure !== null) {
            throw new \RuntimeException(sprintf('Archiwum %s jest niekompletne po wcześniejszym błędzie: %s', $this->path, $this->failure->getMessage()), 0, $this->failure);
        }
        if (!is_resource($this->handle)) {
            throw new \RuntimeException(sprintf('Archiwum %s jest już zamknięte.', $this->path));
        }
        return $this->handle;
    }

    /**
     * Zapisuje nagłówek, dane ($writeData) i dopełnienie wpisu. Błąd w trakcie zostawia archiwum w niespójnym
     * stanie, więc zamyka plik i blokuje dalsze operacje - close() nie może dopisać bloków końcowych do uszkodzonego archiwum.
     *
     * @param resource $handle
     * @param callable(): void $writeData
     */
    private function writeEntry($handle, string $header, int $size, callable $writeData): void
    {
        try {
            $this->write($handle, $header);
            $writeData();
            $this->pad($handle, $size);
        } catch (\RuntimeException $e) {
            $this->fail($handle, $e);
            throw $e;
        }
    }

    /** @param resource $handle */
    private function fail($handle, \RuntimeException $e): void
    {
        $this->failure = $e;
        $this->handle = null;
        fclose($handle);
    }

    /** @param resource $handle */
    private function pad($handle, int $size): void
    {
        $rest = $size % TarHeader::BLOCK;
        if ($rest !== 0) {
            $this->write($handle, str_repeat("\0", TarHeader::BLOCK - $rest));
        }
    }

    /** @param resource $handle */
    private function write($handle, string $bytes): void
    {
        error_clear_last();
        $written = @fwrite($handle, $bytes);
        if ($written !== strlen($bytes)) {
            throw new \RuntimeException(sprintf('Błąd zapisu archiwum %s (zapisano %d z %d bajtów): %s', $this->path, (int) $written, strlen($bytes), self::lastError()));
        }
    }

    private static function lastError(): string
    {
        return error_get_last()['message'] ?? 'nieznany błąd';
    }
}
