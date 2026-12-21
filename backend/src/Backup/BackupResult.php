<?php
declare(strict_types=1);

namespace App\Backup;

/**
 * Wynik BackupService::run(). Przy `done` niepusty $message oznacza nieudane powiadomienie e-mail.
 * Przy `failed` $locked = true oznacza, że inna kopia jest w trakcie (blokada zajęta), a nie błąd samej kopii.
 */
final readonly class BackupResult
{
    /**
     * @param 'done'|'skipped'|'failed' $status
     * @param array<string, int> $counts liczba dokumentów na kolekcję
     */
    private function __construct(
        public string $status,
        public ?string $archivePath = null,
        public ?string $message = null,
        public ?\DateTimeImmutable $nextDue = null,
        public array $counts = [],
        public int $files = 0,
        public int $bytes = 0,
        public bool $locked = false,
    ) {
    }

    /** @param array<string, int> $counts */
    public static function done(string $archivePath, array $counts, int $files, int $bytes, ?string $message = null): self
    {
        return new self('done', $archivePath, $message, null, $counts, $files, $bytes);
    }

    public static function skipped(\DateTimeImmutable $nextDue): self
    {
        return new self('skipped', nextDue: $nextDue);
    }

    public static function failed(string $message, bool $locked = false): self
    {
        return new self('failed', message: $message, locked: $locked);
    }
}
