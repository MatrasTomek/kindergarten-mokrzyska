<?php
declare(strict_types=1);

namespace Tests;

use App\Backup\Notifier;

/** Atrapa powiadomień do testów: zapamiętuje wiadomości i zwraca ustalony wynik wysyłki. */
final class RecordingNotifier implements Notifier
{
    /** @var list<array{subject: string, body: string}> */
    public array $sent = [];

    public function __construct(private readonly bool $result = true)
    {
    }

    public function send(string $subject, string $body): bool
    {
        $this->sent[] = ['subject' => $subject, 'body' => $body];
        return $this->result;
    }
}
