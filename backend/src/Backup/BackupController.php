<?php
declare(strict_types=1);

namespace App\Backup;

use App\Config;
use App\Database;
use App\Http\ApiException;
use App\Http\Json;
use App\Support\Clock;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Kopia zapasowa z panelu admina: stan i „Zrób kopię teraz” (ta sama kopia co z crona, z --force).
 * Archiwum nie jest udostępniane przez HTTP (zawiera hashe haseł) - właściciel pobiera je FileZillą.
 */
final class BackupController
{
    /** @param array<string, mixed> $env zmienne konfiguracji ($_ENV + $_SERVER), jak w bin/backup.php */
    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly array $env,
        private readonly string $apiRoot,
    ) {
    }

    public function status(Request $req, Response $res): Response
    {
        $status = $this->service()->status();
        return Json::write($res, [
            'lastBackupAt' => $status->lastBackupAt?->format(\DateTimeInterface::ATOM),
            'archive' => $status->archiveName === null ? null : ['name' => $status->archiveName, 'sizeBytes' => $status->archiveBytes],
            'nextDueAt' => $status->nextDueAt?->format(\DateTimeInterface::ATOM),
        ]);
    }

    public function run(Request $req, Response $res): Response
    {
        $service = $this->service();
        // Zamknięta karta nie przerywa kopii; limitu czasu OVH może nie zdjąć - wtedy stara kopia zostaje bez zmian.
        ignore_user_abort(true);
        @set_time_limit(0);
        $result = $service->run(force: true);
        if ($result->status !== 'done' || $result->archivePath === null) {
            $message = $this->hidePaths((string) $result->message);
            throw $result->locked ? new ApiException(409, 'BACKUP_RUNNING', $message) : new ApiException(500, 'BACKUP_FAILED', $message);
        }
        clearstatcache(true, $result->archivePath);
        return Json::write($res, [
            'status' => 'done',
            'archive' => ['name' => basename($result->archivePath), 'sizeBytes' => (int) @filesize($result->archivePath)],
            'files' => $result->files,
            // Przy `done` komunikat oznacza nieudaną wysyłkę; bez BACKUP_NOTIFY_EMAIL nic nie wysłano.
            'mailSent' => BackupServiceFactory::notifyEmail($this->env) !== null && $result->message === null,
        ]);
    }

    private function service(): BackupService
    {
        try {
            return BackupServiceFactory::create($this->config, $this->db, $this->clock, $this->env, $this->apiRoot);
        } catch (\RuntimeException $e) {
            throw new ApiException(500, 'BACKUP_FAILED', $this->hidePaths($e->getMessage()));
        }
    }

    /**
     * Komunikaty BackupService są pisane dla crona (pełne ścieżki na serwerze, adres bazy już ukryty);
     * w odpowiedzi HTTP ścieżki zastępują nazwy katalogów.
     */
    private function hidePaths(string $message): string
    {
        $backupDir = BackupServiceFactory::backupDir($this->env, $this->apiRoot);
        // strtr podmienia najpierw najdłuższe dopasowanie: BACKUP_DIR=<api>/backups to „[katalog kopii]”, nie „[folder api]/backups”.
        // Względnych ścieżek nie ma czego ukrywać (i mogłyby trafić w zwykłe słowa komunikatu).
        return strtr($message, array_filter([
            $backupDir => '[katalog kopii]',
            rtrim($backupDir, '/') => '[katalog kopii]',
            $this->config->uploadDir => '[katalog uploads]',
            $this->apiRoot => '[folder api]',
        ], fn (string $from): bool => str_starts_with($from, '/'), ARRAY_FILTER_USE_KEY));
    }
}
