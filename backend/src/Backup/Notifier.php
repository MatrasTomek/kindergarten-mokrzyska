<?php
declare(strict_types=1);

namespace App\Backup;

/** Powiadomienie właściciela o wyniku kopii zapasowej. */
interface Notifier
{
    /** @return bool false, gdy wiadomości nie udało się przekazać do wysłania */
    public function send(string $subject, string $body): bool;
}
