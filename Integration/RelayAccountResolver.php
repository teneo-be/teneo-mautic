<?php

declare(strict_types=1);

namespace MauticPlugin\TeneoMailerBundle\Integration;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\TeneoMailerBundle\Mailer\Factory\TeneoTransportFactory;
use MauticPlugin\TeneoMailerBundle\Mailer\TeneoCredentials;
use Symfony\Component\Mailer\Transport\Dsn;

/**
 * Which Teneo relay account does this Mautic send through? Bounces of any other account must not touch its contacts.
 *
 * 1. The setting "Relay account" on Settings > Plugins > Teneo, when filled in.
 * 2. Else the mailer DSN, the same way in both modes:
 *      teneo+smtp   the account is the login (orders, or mailclass-orders@tlsrelay.teneo.be). The mailclass option is
 *                   not looked at: the SMTP transport logs in with the login only, so the login decides.
 *      teneo+api    the mail class sent with every message: the mailclass option, else the login.
 *
 * Null when neither gives a name (the login is not in the mailclass-<name> form and no setting is filled in).
 */
class RelayAccountResolver
{
    public function __construct(
        private readonly TeneoSettings $settings,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function resolve(): ?string
    {
        return $this->settings->relayAccount() ?? self::fromDsn((string) $this->coreParametersHelper->get('mailer_dsn'));
    }

    public static function fromDsn(string $dsnString): ?string
    {
        try {
            $dsn = Dsn::fromString($dsnString);
            if (!in_array($dsn->getScheme(), [TeneoTransportFactory::SCHEME_DEFAULT, TeneoTransportFactory::SCHEME_API, TeneoTransportFactory::SCHEME_SMTP], true)) {
                return null;
            }

            $override = TeneoTransportFactory::SCHEME_SMTP === $dsn->getScheme() ? null : $dsn->getOption('mailclass');

            return TeneoCredentials::fromDsnParts((string) $dsn->getUser(), (string) $dsn->getPassword(), $override)->mailClass;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
