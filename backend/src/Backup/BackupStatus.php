<?php
declare(strict_types=1);

namespace App\Backup;

/** Stan kopii dla panelu admina (BackupService::status()). Archiwum: nazwa i rozmiar, gdy plik nadal jest na serwerze. */
final readonly class BackupStatus
{
    public function __construct(
        public ?\DateTimeImmutable $lastBackupAt,
        public ?string $archiveName,
        public ?int $archiveBytes,
        public ?\DateTimeImmutable $nextDueAt,
    ) {
    }
}
