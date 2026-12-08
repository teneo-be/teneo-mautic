<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Mailer;

/**
 * The relay login and the mail class of one Teneo relay account.
 *
 * The console shows the login as mailclass-<name>@tlsrelay.teneo.be. In a DSN you can write the short name
 * (teneo+api://orders:PASSWORD@default) or the whole login (the "@" must then be written as %40).
 */
final class TeneoCredentials
{
    public const LOGIN_DOMAIN = 'tlsrelay.teneo.be';

    private function __construct(
        public readonly string $login,
        public readonly string $password,
        public readonly string $mailClass,
    ) {
    }

    /**
     * @param string|null $mailClassOverride the DSN option "mailclass", wins over what the login says
     *
     * @throws \InvalidArgumentException when the user part is empty or no mail class can be derived
     */
    public static function fromDsnParts(string $user, string $password, ?string $mailClassOverride = null): self
    {
        $user = trim($user);
        if ('' === $user) {
            throw new \InvalidArgumentException('The Teneo relay login is empty.');
        }

        if (!str_contains($user, '@')) {
            $name  = $user;
            $login = 'mailclass-'.$name.'@'.self::LOGIN_DOMAIN;
        } else {
            $login = $user;
            $name  = preg_match('/^mailclass-(.+)@[^@]+$/i', $user, $m) ? $m[1] : '';
        }

        if (null !== $mailClassOverride && '' !== trim($mailClassOverride)) {
            $name = trim($mailClassOverride);
        }

        if ('' === $name || preg_match('/[\s@]/', $name)) {
            throw new \InvalidArgumentException('Cannot derive the Teneo mail class from the login. Use the short name (orders) or the full login (mailclass-orders@tlsrelay.teneo.be), or add the DSN option mailclass.');
        }

        return new self($login, $password, $name);
    }
}
