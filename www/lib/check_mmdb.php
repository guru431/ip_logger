<?php
// CLI-only validation of a staged database. Never loads application secrets.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $kind = $argv[2] ?? '';
    if (!in_array($kind, ['city', 'asn'], true)) throw new RuntimeException('expected city or asn');
    $reader = new GeoIp2\Database\Reader($argv[1] ?? '');
    try {
        $metadata = $reader->metadata();
        $found = false;
        foreach (['1.0.0.1', '1.1.1.1', '8.8.8.8', '81.2.69.160', '2001:4860:4860::8888'] as $ip) {
            if ($metadata->ipVersion === 4 && str_contains($ip, ':')) continue;
            try {
                if ($kind === 'city') {
                    $row = $reader->city($ip);
                    $valid = $row->country->isoCode !== null || $row->city->name !== null
                        || $row->location->latitude !== null;
                } else {
                    $row = $reader->asn($ip);
                    $valid = $row->autonomousSystemNumber !== null;
                }
            } catch (GeoIp2\Exception\AddressNotFoundException $e) {
                continue;
            }
            if (!$valid) throw new RuntimeException('unexpected record format');
            $found = true;
        }
        if (!$found) throw new RuntimeException('no usable lookup records');
    } finally {
        $reader->close();
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'MMDB validation failed: ' . $e->getMessage() . "\n");
    exit(1);
}
