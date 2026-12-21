<?php
declare(strict_types=1);

namespace App\Backup;

use App\Database;
use App\Support\Clock;
use App\Support\MongoUriRedactor;

/**
 * Kopia zapasowa bazy i uploads/ do jednego archiwum tar co ~14 dni (cron OVH woła codziennie, decyduje last-backup.json).
 * Archiwum powstaje jako `.part`, jest sprawdzane i dopiero wtedy przemianowane; poprzednia kopia znika na samym końcu.
 */
final class BackupService
{
    private const TIMEZONE = 'Europe/Warsaw';
    /** Margines na cron uruchomiony kilka minut wcześniej niż 14 dni temu. */
    private const INTERVAL = '+13 days +12 hours';
    private const STATE_FILE = 'last-backup.json';
    private const LOCK_FILE = '.lock';
    /** Szacunek rozmiaru eksportu bazy przy sprawdzaniu wolnego miejsca. */
    private const DB_ESTIMATE_BYTES = 50 * 1024 * 1024;
    private const SPACE_FACTOR = 1.2;
    private const MB = 1024 * 1024;

    private readonly string $backupDir;
    private readonly BackupArchive $archive;

    /**
     * @param ?string $fallbackDir bezwzględna ścieżka katalogu kopii wewnątrz folderu strony (bin/backup.php: <api>/backups),
     *        podpowiadana, gdy $backupDir nie da się utworzyć (open_basedir); null = ogólna podpowiedź
     * @param ?BackupArchive $archive tylko dla testów (np. zmiana plików między listą a kopiowaniem); null = archiwum z $db i $uploadDir
     */
    public function __construct(
        Database $db,
        string $uploadDir,
        string $backupDir,
        private readonly Clock $clock,
        private readonly Notifier $notifier,
        private readonly ?string $fallbackDir = null,
        ?BackupArchive $archive = null,
    ) {
        $this->backupDir = rtrim($backupDir, '/');
        $this->archive = $archive ?? new BackupArchive($db, $uploadDir);
    }

    public function run(bool $force = false): BackupResult
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));
        if (!str_starts_with($this->backupDir, '/')) {
            // Względna ścieżka zależałaby od katalogu, z którego cron uruchamia skrypt - tego na OVH nie wiadomo.
            return $this->failed($now, sprintf(
                'BACKUP_DIR musi być ścieżką bezwzględną (zaczynać się od /), a jest: %s. Ustaw w .env pełną ścieżkę, np. BACKUP_DIR=%s',
                $this->backupDir,
                $this->fallbackDir ?? '/home/<login>/<folder>/api/backups'
            ));
        }
        // @: open_basedir zgłasza ostrzeżenie dla ścieżek poza folderem strony - zamiast niego jest czytelny komunikat.
        if (!@is_dir($this->backupDir)) {
            @mkdir($this->backupDir, 0700, true);
        }
        if (!@is_dir($this->backupDir) || !is_writable($this->backupDir)) {
            return $this->failed($now, sprintf(
                'Nie można utworzyć katalogu kopii %s albo brak prawa zapisu. Ustaw w .env BACKUP_DIR=%s '
                . '(OVH może blokować zapis poza folderem strony – open_basedir).',
                $this->backupDir,
                $this->fallbackDir ?? '<folder>/api/backups'
            ));
        }
        $lockPath = $this->backupDir . '/' . self::LOCK_FILE;
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            return $this->failed($now, sprintf('Nie można utworzyć pliku blokady %s.', $lockPath));
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return $this->failed($now, sprintf('Inna kopia jest w trakcie (blokada %s).', $lockPath), locked: true);
            }
            $nextDue = $force ? null : $this->nextDue();
            if ($nextDue !== null && $now < $nextDue) {
                return BackupResult::skipped($nextDue);
            }
            return $this->backup($now);
        } finally {
            fclose($lock); // zwalnia też flock
        }
    }

    private function backup(\DateTimeImmutable $now): BackupResult
    {
        $date = $now->format('Y-m-d');
        $name = 'backup-' . $date . '.tar';
        $final = $this->backupDir . '/' . $name;
        $part = $final . '.part';
        try {
            $this->removeStaleParts();
            $this->assertFreeSpace(array_sum(array_column($this->archive->uploadFiles(), 1)));
            $manifest = $this->archive->write($part, $now);
            $this->archive->verify($part, $manifest);
            $this->publish($part, $final, $name, $now);
        } catch (\Throwable $e) {
            @unlink($part);
            return $this->failed($now, $e->getMessage());
        }
        $counts = $manifest['collections'];
        $sent = $this->notifier->send('Kopia zapasowa gotowa – ' . $date, $this->successBody($final, $counts, $manifest['files']));
        return BackupResult::done($final, $counts, $manifest['files'], $manifest['bytes'], $sent ? null : 'Kopia jest gotowa, ale nie udało się wysłać powiadomienia e-mail.');
    }

    /** Każda nieudana próba kończy się e-mailem do właściciela (pominięte dni - nie). */
    private function failed(\DateTimeImmutable $now, string $message, bool $locked = false): BackupResult
    {
        // Komunikaty wyjątków (np. sterownika MongoDB) mogą zawierać adres bazy z hasłem; idą do e-maila i raportu crona.
        $message = MongoUriRedactor::redact($message);
        $date = $now->format('Y-m-d');
        $body = "Nie udało się utworzyć kopii zapasowej strony ($date).\n\nBłąd: $message\n\n"
            . "Poprzednia kopia (jeśli była) została bez zmian.\n";
        if (!$this->notifier->send('Kopia zapasowa NIEUDANA – ' . $date, $body)) {
            $message .= ' Nie udało się też wysłać powiadomienia e-mail.';
        }
        return BackupResult::failed($message, $locked);
    }

    /**
     * Stan dla panelu admina (tylko odczyt, bez blokady): data ostatniej kopii z last-backup.json, archiwum,
     * jeśli nadal leży w katalogu kopii, i termin następnej kopii z crona. Bez pliku stanu - same null.
     */
    public function status(): BackupStatus
    {
        $state = $this->state();
        if ($state === null) {
            return new BackupStatus(null, null, null, null);
        }
        [$createdAt, $name] = $state;
        // Nazwa z pliku stanu tylko w formacie nadawanym przez backup() - nic spoza katalogu kopii.
        $path = $name !== null && preg_match('/^backup-\d{4}-\d{2}-\d{2}\.tar$/', $name) === 1 ? $this->backupDir . '/' . $name : null;
        $size = $path !== null && @is_file($path) ? @filesize($path) : false;
        $onServer = is_int($size); // właściciel mógł już pobrać i usunąć plik
        return new BackupStatus($createdAt, $onServer ? $name : null, $onServer ? $size : null, self::dueAfter($createdAt));
    }

    /** Termin następnej kopii z last-backup.json; null (kopia potrzebna), gdy pliku nie ma lub jest nieczytelny. */
    private function nextDue(): ?\DateTimeImmutable
    {
        $state = $this->state();
        return $state === null ? null : self::dueAfter($state[0]);
    }

    /** @return ?array{\DateTimeImmutable, ?string} data ostatniej kopii (strefa Europe/Warsaw) i nazwa archiwum; null, gdy brak lub nieczytelny */
    private function state(): ?array
    {
        if (!str_starts_with($this->backupDir, '/')) {
            return null; // run() zgłasza błąd konfiguracji; względnej ścieżki nie czytamy
        }
        $path = $this->backupDir . '/' . self::STATE_FILE;
        $state = @is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (!is_array($state) || !is_string($state['createdAt'] ?? null)) {
            return null;
        }
        try {
            $createdAt = new \DateTimeImmutable($state['createdAt']);
        } catch (\Exception) {
            return null;
        }
        $name = is_string($state['archive'] ?? null) ? $state['archive'] : null;
        return [$createdAt->setTimezone(new \DateTimeZone(self::TIMEZONE)), $name];
    }

    private static function dueAfter(\DateTimeImmutable $createdAt): \DateTimeImmutable
    {
        return $createdAt->modify(self::INTERVAL);
    }

    /** Resztki przerwanych przebiegów (np. limit czasu crona). */
    private function removeStaleParts(): void
    {
        foreach ($this->backupDirEntries() as $entry) {
            $path = $this->backupDir . '/' . $entry;
            if (str_ends_with($entry, '.part') && is_file($path) && !@unlink($path)) {
                throw new \RuntimeException(sprintf('Nie można usunąć niedokończonej kopii %s.', $path));
            }
        }
    }

    private function assertFreeSpace(int $uploadBytes): void
    {
        $free = function_exists('disk_free_space') ? @disk_free_space($this->backupDir) : false;
        if (!is_float($free)) {
            return; // hosting nie podaje wolnego miejsca - ewentualny brak wyjdzie jako błąd zapisu
        }
        $needed = self::SPACE_FACTOR * ($uploadBytes + self::DB_ESTIMATE_BYTES);
        if ($free < $needed) {
            throw new \RuntimeException(sprintf(
                'Za mało miejsca na kopię w %s: wolne %s MB, potrzeba %s MB.',
                $this->backupDir,
                self::megabytes($free),
                self::megabytes($needed)
            ));
        }
    }

    /** Nadaje końcową nazwę, zapisuje stan i dopiero potem usuwa starsze kopie. */
    private function publish(string $part, string $final, string $name, \DateTimeImmutable $now): void
    {
        if (!@rename($part, $final)) {
            throw new \RuntimeException(sprintf('Nie można przemianować %s na %s.', $part, $final));
        }
        $state = $this->backupDir . '/' . self::STATE_FILE;
        $json = json_encode(['createdAt' => $now->format(\DateTimeInterface::ATOM), 'archive' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($state . '.tmp', $json . "\n") === false || !@rename($state . '.tmp', $state)) {
            throw new \RuntimeException(sprintf('Kopia %s jest gotowa, ale nie można zapisać %s.', $final, $state));
        }
        foreach ($this->backupDirEntries() as $entry) {
            if ($entry !== $name && str_starts_with($entry, 'backup-') && str_ends_with($entry, '.tar') && !@unlink($this->backupDir . '/' . $entry)) {
                throw new \RuntimeException(sprintf('Kopia %s jest gotowa, ale nie można usunąć starszej kopii %s.', $final, $entry));
            }
        }
    }

    /** @return list<string> */
    private function backupDirEntries(): array
    {
        $entries = scandir($this->backupDir);
        if ($entries === false) {
            throw new \RuntimeException(sprintf('Nie można odczytać katalogu kopii %s.', $this->backupDir));
        }
        return array_values(array_diff($entries, ['.', '..']));
    }

    /** @param array<string, int> $counts */
    private function successBody(string $archive, array $counts, int $files): string
    {
        $lines = ["Kopia zapasowa strony jest gotowa.", '', 'Plik: ' . $archive, 'Rozmiar: ' . self::megabytes((float) filesize($archive)) . ' MB', '', 'Dokumenty w bazie:'];
        foreach ($counts as $collection => $count) {
            $lines[] = '  ' . $collection . ': ' . $count;
        }
        $lines[] = 'Pliki z uploads: ' . $files;
        $lines[] = '';
        $lines[] = 'Pobierz plik FileZillą i przenieś na dysk sieciowy.';
        return implode("\n", $lines) . "\n";
    }

    private static function megabytes(float $bytes): string
    {
        return number_format($bytes / self::MB, 1, ',', ' ');
    }
}
