Mautic integration tests
========================

These tests run inside a real Mautic (5, 6 or 7) with its database. They create their own contacts and e-mail stats,
and remove them again. They never contact Teneo: the console API is a mock HTTP client, the webhook batches are signed
here, and no mail is sent. Run them against a test Mautic only, never against a production database.

PHPUnit is not part of Mautic. Put a PHPUnit 10 or 11 vendor directory next to it, for example the one of this plugin
after "composer install" copied to /tmp/pv, then, from the Mautic root:

  php /tmp/pv/bin/phpunit --no-configuration --bootstrap docroot/plugins/TeneoMailerBundle/Tests/Integration/bootstrap.php \
      docroot/plugins/TeneoMailerBundle/Tests/Integration

The default "vendor/bin/phpunit" of the plugin runs the unit tests only (Tests/Unit).
