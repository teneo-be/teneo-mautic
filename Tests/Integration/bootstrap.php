<?php

declare(strict_types=1);

// Bootstrap for the Mautic integration tests. They run inside a Mautic installation (see Tests/Integration/README.txt),
// never in the plain "composer install" checkout. MAUTIC_ROOT defaults to the path used in the Mautic docker image.
$root = getenv('MAUTIC_ROOT') ?: '/var/www/html';

require $root.'/vendor/autoload.php';
require_once $root.'/docroot/app/AppKernel.php';
