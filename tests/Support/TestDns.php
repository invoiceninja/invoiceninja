<?php

namespace Tests\Support;

final class TestDns
{
    public static function records(string $hostname, int $type): array
    {
        $host = strtolower(rtrim($hostname, '.'));
        if (!in_array($host, ['gmail.com', 'example.org', 'example.net', 'example.com'], true)) {
            return [];
        }

        $records = [];
        if ($type & DNS_A) {
            $records[] = ['host' => $host, 'type' => 'A', 'ip' => '93.184.216.34'];
        }
        if ($type & DNS_MX) {
            $records[] = ['host' => $host, 'type' => 'MX', 'pri' => 10, 'target' => 'mail.example.test'];
        }

        return $records;
    }
}
