<?php
declare(strict_types=1);

namespace App\Backup;

/** Powiadomienie przez mail() (dostępne na hostingu OVH), zwykły tekst w UTF-8. */
final class PhpMailNotifier implements Notifier
{
    public function __construct(private readonly string $to)
    {
    }

    public function send(string $subject, string $body): bool
    {
        return mail($this->to, self::encodeSubject($subject), $body, self::headers());
    }

    /** Temat jako encoded-word RFC 2047 - polskie znaki i półpauza przechodzą przez nagłówek ASCII. */
    public static function encodeSubject(string $subject): string
    {
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }

    /** @return array<string, string> */
    public static function headers(): array
    {
        return [
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ];
    }
}
