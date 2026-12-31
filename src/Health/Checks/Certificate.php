<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Local check: the TLS certificate on SERVER_KIT_n_URL is valid for long enough. */
class Certificate extends Check
{
    public function name(): string
    {
        return 'certificate';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function group(): string
    {
        return 'website';
    }

    public function applies(Server $server): bool
    {
        return $server->url !== null
            && str_starts_with($server->url, 'https://');
    }

    public function advice(Server $server): ?string
    {
        $port = parse_url((string) $server->url, PHP_URL_PORT) ?: 443;

        return "Check that the domain points at this server and port {$port} is open: composer server health --server={$server->name} --check=dns,firewall,caddy";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $host = parse_url($server->url, PHP_URL_HOST);
        $port = parse_url($server->url, PHP_URL_PORT) ?: 443;

        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);

        $client = @stream_socket_client("ssl://{$host}:{$port}", $errno, $error, 10, STREAM_CLIENT_CONNECT, $context);
        if ($client === false) {
            return Result::fail("TLS connection to {$host}:{$port} failed: ".($error ?: "error {$errno}"));
        }

        $cert = openssl_x509_parse(stream_context_get_params($client)['options']['ssl']['peer_certificate']);
        fclose($client);

        $days = (int) floor(($cert['validTo_time_t'] - time()) / 86400);
        $issuer = $cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? 'unknown issuer';
        $min = (int) ($server->setting('app.certificate_min_days') ?? 14);
        $text = "{$host}: {$days} days left ({$issuer})";

        return match (true) {
            $days < 0 => Result::fail("{$host}: certificate expired"),
            $days < $min => Result::fail($text),
            $days < $min * 2 => Result::warn($text),
            default => Result::ok($text),
        };
    }
}
