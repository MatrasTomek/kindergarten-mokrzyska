<?php
declare(strict_types=1);

namespace App\Backup;

final class BackupCollections
{
    /**
     * Kolekcje w kopii zapasowej, w kolejności eksportu. Bez `sessions` i `login_attempts` (dane ulotne).
     *
     * @var list<string>
     */
    public const NAMES = ['posts', 'content_items', 'groups', 'themes', 'settings', 'users'];
}
