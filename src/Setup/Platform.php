<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * Which hosting platform a server runs on, so that a backup vault isn't on the platform of the servers it protects: one
 * outage, one closed or stolen account, takes both. A cloud server's firmware says who made it (DMI, read over SSH:
 * nothing is looked up anywhere else). A platform that can't be told from that is named in .env: SERVER_KIT_n_PROVIDER.
 */
final class Platform
{
    /** Where DMI is on a Linux server: vendor, product and the chassis tag (Azure's is fixed), then a Pi's model. */
    public const COMMAND = <<<'SH'
    d=/sys/class/dmi/id
    echo "vendor=$(cat $d/sys_vendor 2>/dev/null | head -1)"
    echo "product=$(cat $d/product_name 2>/dev/null | head -1)"
    echo "tag=$(cat $d/chassis_asset_tag 2>/dev/null | head -1)"
    echo "model=$(tr -d '\0' 2>/dev/null </proc/device-tree/model | head -1)"
    SH;

    /** Strings (lowercase) in the vendor or product name => the platform. */
    private const VENDORS = [
        'digitalocean' => 'digitalocean',
        'hetzner' => 'hetzner',
        'amazon ec2' => 'aws',
        'google' => 'gcp',
        'vultr' => 'vultr',
        'scaleway' => 'scaleway',
        'upcloud' => 'upcloud',
        'oraclecloud' => 'oracle',
        'alibaba cloud' => 'alibaba',
    ];

    private const AZURE_TAG = '7783-7084-3265-9085-8269-3286-77';

    /**
     * @param  array<string, string>  $found  vendor, product, tag, model as COMMAND prints them
     * @return ?string null when it can't be told (a generic KVM guest, or a platform not on the list)
     */
    public static function detect(array $found): ?string
    {
        if (stripos($found['model'] ?? '', 'raspberry pi') !== false) {
            return 'own-hardware';
        }
        if (($found['tag'] ?? '') === self::AZURE_TAG) {
            return 'azure';
        }
        $text = strtolower(($found['vendor'] ?? '').' '.($found['product'] ?? ''));
        foreach (self::VENDORS as $needle => $platform) {
            if (str_contains($text, $needle)) {
                return $platform;
            }
        }

        return null;
    }

    /** What .env says (SERVER_KIT_n_PROVIDER), lowercase, or null. */
    public static function declared(Server $server): ?string
    {
        $value = strtolower(trim((string) $server->setting('provider', '')));

        return $value === '' ? null : $value;
    }

    /** The line to add to .env. */
    public static function line(Server $server, string $platform): string
    {
        return "SERVER_KIT_n_PROVIDER={$platform}   (in the lines of {$server->name})";
    }
}
