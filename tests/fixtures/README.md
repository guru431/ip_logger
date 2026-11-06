# MMDB fixtures

`city.mmdb` is `GeoIP2-City-Test.mmdb`, and `asn.mmdb` is `GeoLite2-ASN-Test.mmdb`
from [MaxMind-DB test data](https://github.com/maxmind/MaxMind-DB/tree/main/test-data).
These are small synthetic databases, not production geolocation data.
Source license: [Apache 2.0](https://github.com/maxmind/MaxMind-DB/blob/main/LICENSE-APACHE).
The upstream license is included as `LICENSE-MaxMind.txt`.

Maintenance tests use the real Composer Reader. Install dependencies once with
`composer install --working-dir=www`; the tests themselves use no network.
