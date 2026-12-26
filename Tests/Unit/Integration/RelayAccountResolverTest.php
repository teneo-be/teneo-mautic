<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Tests\Unit\Integration;

use MauticPlugin\TeneoMailerBundle\Integration\RelayAccountResolver;
use MauticPlugin\TeneoMailerBundle\Integration\TeneoSettings;
use PHPUnit\Framework\TestCase;

final class RelayAccountResolverTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function dsns(): array
    {
        return [
            'api, short name'                  => ['teneo+api://orders:pw@default', 'orders'],
            'default scheme'                   => ['teneo://orders:pw@default', 'orders'],
            'smtp, short name'                 => ['teneo+smtp://orders:pw@default', 'orders'],
            'smtp, full login'                 => ['teneo+smtp://mailclass-orders%40tlsrelay.teneo.be:pw@default', 'orders'],
            'api, full login'                  => ['teneo+api://mailclass-orders%40tlsrelay.teneo.be:pw@default', 'orders'],
            'api, mailclass option wins'       => ['teneo+api://orders:pw@default?mailclass=billing', 'billing'],
            // SMTP logs in with the login only, so the mailclass option says nothing about the account
            'smtp, mailclass option ignored'   => ['teneo+smtp://orders:pw@default?mailclass=billing', 'orders'],
            'smtp, login without mailclass-'   => ['teneo+smtp://someone%40example.com:pw@default', null],
            'api, such a login plus mailclass' => ['teneo+api://someone%40example.com:pw@default?mailclass=billing', 'billing'],
            'not a Teneo DSN'                  => ['smtp://user:pw@smtp.example.com', null],
            'garbage'                          => ['not a dsn', null],
            'empty'                            => ['', null],
        ];
    }

    /**
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dsns')]
    public function testReadsTheAccountFromTheDsn(string $dsn, ?string $expected): void
    {
        self::assertSame($expected, RelayAccountResolver::fromDsn($dsn));
    }

    public function testSecretsAreSplitOnSpacesCommasAndNewLines(): void
    {
        self::assertSame(['whsec_a', 'whsec_b', 'whsec_c'], TeneoSettings::splitSecrets("whsec_a, whsec_b\nwhsec_c  "));
        self::assertSame([], TeneoSettings::splitSecrets('  '));
    }
}
