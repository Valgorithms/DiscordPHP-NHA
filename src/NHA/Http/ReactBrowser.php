<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-NHA project.
 *
 * Copyright (c) 2025-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace NHA\Http;

use React\Dns\Config\Config as DnsConfig;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Socket\Connector;

/**
 * Factory for standalone ReactPHP {@see Browser} clients ({@see \NHA\Brain\OllamaClient},
 * `upstream-watch.php`) and shared non-blocking DNS discovery.
 *
 * On current Windows builds `wmic` has been removed, causing `react/dns`'s
 * `Config::loadSystemConfigBlocking()` to emit stderr noise and PHP 8.6
 * deprecation warnings, while `DiscordPHP`'s PowerShell fallback spawns a
 * ~480 ms `powershell.exe` subprocess on every unconfigured client construction.
 * This helper resolves nameservers once per process (via `NHA_REACT_DNS` or
 * native `ipconfig /all`, falling back to `8.8.8.8`) and skips DNS setup
 * completely when targeting a literal IP endpoint.
 */
final class ReactBrowser
{
    private static ?DnsConfig $cachedSystemDns = null;

    /**
     * Creates a {@see Browser} with safe, cached DNS resolution.
     */
    public static function create(?LoopInterface $loop = null): Browser
    {
        $loop ??= Loop::get();

        return new Browser(new Connector(self::socketOptions(), $loop), $loop);
    }

    /**
     * Creates a {@see Browser} tailored for `$baseUrl`, disabling DNS entirely
     * when the target host is already a literal IPv4/IPv6 address (e.g. a local
     * or LAN `OLLAMA_URL` such as `http://192.168.0.91:11434/v1`).
     */
    public static function forUrl(string $baseUrl, ?LoopInterface $loop = null): Browser
    {
        $loop ??= Loop::get();
        $host = trim((string) parse_url($baseUrl, PHP_URL_HOST), '[]');
        $options = ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) !== false)
            ? ['dns' => false]
            : self::socketOptions();

        return new Browser(new Connector($options, $loop), $loop);
    }

    /**
     * Returns a process-cached {@see DnsConfig} suitable for both ReactPHP
     * `Connector` options and DiscordPHP's `dnsConfig` client option.
     */
    public static function dnsConfig(?string $configured = null): DnsConfig
    {
        $env = $configured ?? (getenv('NHA_REACT_DNS') !== false ? (string) getenv('NHA_REACT_DNS') : '');
        $address = trim($env);
        if ($address !== '') {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException('NHA_REACT_DNS must be a numeric IPv4 or IPv6 address.');
            }
            $config = new DnsConfig();
            $config->nameservers[] = $address;

            return $config;
        }

        if (self::$cachedSystemDns !== null) {
            return clone self::$cachedSystemDns;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $config = DnsConfig::loadSystemConfigBlocking();
            if ($config->nameservers === []) {
                $config->nameservers[] = '8.8.8.8';
            }

            return clone (self::$cachedSystemDns = $config);
        }

        $config = new DnsConfig();
        if (function_exists('shell_exec')) {
            $output = @shell_exec('ipconfig /all 2>NUL');
            if (is_string($output)) {
                $config->nameservers = self::parseIpconfigDns($output);
            }
        }
        if ($config->nameservers === []) {
            $config->nameservers[] = '8.8.8.8';
        }

        return clone (self::$cachedSystemDns = $config);
    }

    /**
     * Socket connector options avoiding `wmic` on Windows.
     *
     * @return array{dns: DnsConfig}
     */
    public static function socketOptions(?string $configured = null): array
    {
        return ['dns' => self::dnsConfig($configured)];
    }

    /**
     * Extracts nameserver IPs from `ipconfig /all` output across Windows locales,
     * ordering IPv4 ahead of IPv6.
     *
     * @return list<string>
     */
    public static function parseIpconfigDns(string $output): array
    {
        $ipv4 = [];
        $ipv6 = [];
        if (! preg_match_all('/DNS[^:\r\n]*:\s*([^\r\n]+(?:\r?\n[ \t]{20,}[^\r\n:]+)*)/iu', $output, $blocks)) {
            return [];
        }

        foreach ($blocks[1] as $block) {
            foreach (preg_split('/\s+/', trim($block)) ?: [] as $candidate) {
                $ip = trim($candidate);
                if (str_contains($ip, ':') && ($zone = strpos($ip, '%')) !== false) {
                    $ip = substr($ip, 0, $zone);
                }
                if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                if (str_contains($ip, ':')) {
                    $ipv6[$ip] = $ip;
                } else {
                    $ipv4[$ip] = $ip;
                }
            }
        }

        return [...array_values($ipv4), ...array_values($ipv6)];
    }
}
