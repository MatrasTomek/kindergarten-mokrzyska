<?php
declare(strict_types=1);

namespace App\Auth;

final class PasswordVerifier
{
    /** Skrót losowego, nigdzie niezapisanego hasła; koszt jak PASSWORD_DEFAULT w PHP 8.4. */
    private const DUMMY_HASH = '$2y$12$9WxsGkRLy0y.1JZ.0dgpT.BQYbeVswt2kJFCzIqeomR6gy1/IKITW';

    private readonly \Closure $verify;

    /** @param (\Closure(string, string): bool)|null $verify podmieniane tylko w testach */
    public function __construct(?\Closure $verify = null)
    {
        $this->verify = $verify ?? password_verify(...);
    }

    /**
     * Hasło porównujemy zawsze, także bez konta albo z kontem nieaktywnym: inaczej krótszy czas odpowiedzi
     * zdradzałby, które adresy e-mail mają konto.
     *
     * @param array<string,mixed>|null $user
     */
    public function matches(?array $user, string $password): bool
    {
        $same = ($this->verify)($password, $user['passwordHash'] ?? self::DUMMY_HASH);
        return $same && $user !== null && $user['active'];
    }
}
