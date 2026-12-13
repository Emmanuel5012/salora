<?php

// A throwaway TLS server for tests: php tls_server.php <pem-with-cert-and-key> <port-file> <seconds>. Picks a free port, writes it to <port-file>, then
// completes TLS handshakes for a few seconds so the certificate checker has something real to connect to.
[, $pem, $portFile, $seconds] = $argv;
$ctx = stream_context_create(['ssl' => ['local_cert' => $pem, 'allow_self_signed' => true, 'verify_peer' => false]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (! $server) {
    exit(1);
}
file_put_contents($portFile, (string) parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT));
$until = time() + (int) $seconds;
while (time() < $until) {
    $c = @stream_socket_accept($server, 1);
    if ($c) {
        fclose($c);
    }
}
