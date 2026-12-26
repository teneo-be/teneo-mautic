<?php

declare(strict_types=1);

/**
 * A tiny SMTP server for the TLS tests. Not part of the plugin, it only runs during tests, on 127.0.0.1.
 *
 * php smtp_server.php <mode> <logfile>
 *   mode "starttls"  offers STARTTLS, then AUTH after the upgrade
 *   mode "plain"     never offers STARTTLS, offers AUTH in clear (a server, or something in the middle, that strips STARTTLS)
 * Prints the port on the first line of stdout, writes every line it receives to the log file, serves one connection.
 */
[, $mode, $logFile] = $argv + [null, 'plain', 'smtp.log'];

// A throw-away self-signed certificate for this run, so no private key is kept in the repository.
// The small config file makes it work where PHP finds no openssl.cnf of its own (Windows).
$cnfFile = tempnam(sys_get_temp_dir(), 'teneo-smtp-cnf');
$pemFile = tempnam(sys_get_temp_dir(), 'teneo-smtp-pem');
file_put_contents($cnfFile, "[req]\ndistinguished_name = dn\n[dn]\n");
$opt = ['config' => $cnfFile, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
$key = openssl_pkey_new($opt);
$csr = false === $key ? false : openssl_csr_new(['commonName' => 'localhost'], $key, $opt);
$crt = false === $csr ? false : openssl_csr_sign($csr, null, $key, 1, $opt);
if (false === $crt || !openssl_x509_export($crt, $certPem) || !openssl_pkey_export($key, $keyPem, null, $opt)) {
    fwrite(STDERR, 'cannot make a test certificate: '.openssl_error_string()."\n");
    exit(1);
}
file_put_contents($pemFile, $certPem.$keyPem);
register_shutdown_function(static function () use ($cnfFile, $pemFile): void {
    @unlink($cnfFile);
    @unlink($pemFile);
});

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (false === $server) {
    fwrite(STDERR, "cannot listen: $errstr\n");
    exit(1);
}
echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
fflush(STDOUT);

$log = static function (string $line) use ($logFile): void {
    file_put_contents($logFile, $line."\n", FILE_APPEND);
};

$conn = @stream_socket_accept($server, 20);
if (false === $conn) {
    exit(0);
}
stream_set_timeout($conn, 20);
$say = static fn (string $text) => fwrite($conn, $text."\r\n");
$tls = false;

$say('220 test ESMTP');
while (false !== ($line = fgets($conn))) {
    $line = rtrim($line, "\r\n");
    $log(($tls ? '[tls] ' : '[clear] ').$line);
    $upper = strtoupper($line);

    if (str_starts_with($upper, 'EHLO')) {
        $say('250-test');
        if ('starttls' === $mode && !$tls) {
            $say('250-STARTTLS');
            $say('250 8BITMIME');
        } elseif ('starttls' === $mode) {
            $say('250-AUTH PLAIN LOGIN');
            $say('250 8BITMIME');
        } else {
            $say('250-AUTH PLAIN LOGIN');
            $say('250 8BITMIME');
        }
    } elseif ('STARTTLS' === $upper && 'starttls' === $mode) {
        $say('220 ready');
        stream_context_set_option($conn, 'ssl', 'local_cert', $pemFile);
        stream_context_set_option($conn, 'ssl', 'verify_peer', false);
        if (!stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
            $log('handshake failed');
            break;
        }
        $tls = true;
    } elseif (str_starts_with($upper, 'AUTH LOGIN')) {
        $say('334 VXNlcm5hbWU6');
        $log('[user] '.rtrim((string) fgets($conn)));
        $say('334 UGFzc3dvcmQ6');
        $log('[pass] '.rtrim((string) fgets($conn)));
        $say('235 ok');
    } elseif (str_starts_with($upper, 'AUTH')) {
        $say('235 ok');
    } elseif (str_starts_with($upper, 'MAIL') || str_starts_with($upper, 'RCPT') || 'RSET' === $upper) {
        $say('250 ok');
    } elseif ('DATA' === $upper) {
        $say('354 go');
        while (false !== ($d = fgets($conn)) && ".\r\n" !== $d) {
        }
        $say('250 queued');
    } elseif ('QUIT' === $upper) {
        $say('221 bye');
        break;
    } else {
        $say('250 ok');
    }
}
