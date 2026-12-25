<?php
declare(strict_types=1);

use GeoIp2\Database\Reader;

function geo_lookup(string $ip): array {
    $ip = normalize_ip($ip);
    $cfg = $GLOBALS['CFG']['geo'];
    $out = [
        'country_code' => null, 'country_name' => null,
        'city' => null, 'region' => null,
        'latitude' => null, 'longitude' => null,
        'asn' => null, 'asn_org' => null,
    ];
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return $out;

    static $cityReader = null, $asnReader = null, $cityErr = false, $asnErr = false;

    if ($cityReader === null && !$cityErr) {
        try { $cityReader = new Reader($cfg['city']); }
        catch (\Throwable $e) { $cityErr = true; error_log('geo city open: ' . $e->getMessage()); }
    }
    if ($asnReader === null && !$asnErr) {
        try { $asnReader = new Reader($cfg['asn']); }
        catch (\Throwable $e) { $asnErr = true; error_log('geo asn open: ' . $e->getMessage()); }
    }

    if ($cityReader) {
        try {
            $r = $cityReader->city($ip);
            $out['country_code'] = $r->country->isoCode;
            $out['country_name'] = $r->country->name;
            $out['city']         = $r->city->name;
            $out['region']       = $r->mostSpecificSubdivision->name;
            $out['latitude']     = $r->location->latitude;
            $out['longitude']    = $r->location->longitude;
        } catch (\GeoIp2\Exception\AddressNotFoundException $e) {
            // private IP / not in DB — silent
        } catch (\Throwable $e) {
            error_log('geo city lookup ' . $ip . ': ' . $e->getMessage());
        }
    }

    if ($asnReader) {
        try {
            $r = $asnReader->asn($ip);
            $out['asn']     = $r->autonomousSystemNumber;
            $out['asn_org'] = $r->autonomousSystemOrganization;
        } catch (\GeoIp2\Exception\AddressNotFoundException $e) {
            // private IP — silent
        } catch (\Throwable $e) {
            error_log('geo asn lookup ' . $ip . ': ' . $e->getMessage());
        }
    }

    return $out;
}
