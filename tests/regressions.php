<?php
// Offline regressions for untrusted fingerprint/query input and legacy visits.
declare(strict_types=1);
namespace IpLoggerRegression;

require_once dirname(__DIR__) . '/www/inc/util.php';
require_once dirname(__DIR__) . '/www/inc/notify.php';

// Exercise the production writer with a recording PDO, without a MySQL server.
class RecordingStatement extends \PDOStatement {
    public function __construct(private RecordingPDO $pdo, private string $sql) {}
    public function execute(?array $params = null): bool {
        $this->pdo->writes[] = [$this->sql, $params];
        return true;
    }
}
class RecordingPDO extends \PDO {
    public array $writes = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): \PDOStatement|false {
        return new RecordingStatement($this, $query);
    }
    public function lastInsertId(?string $name = null): string|false { return '42'; }
}
function db(): \PDO { return $GLOBALS['regression_pdo']; }
$src = (string)file_get_contents(dirname(__DIR__) . '/www/inc/db.php');
eval('namespace IpLoggerRegression; ' . substr($src, strpos($src, 'function attach_fingerprint(')));

$failed = 0;
function check(string $name, callable $test): void {
    global $failed;
    try {
        if (!$test()) throw new \RuntimeException('unexpected result');
        echo "  ok   $name\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "  FAIL $name — {$e->getMessage()}\n";
    }
}
set_error_handler(function (int $level, string $message, string $file, int $line): never {
    throw new \ErrorException($message, 0, $level, $file, $line);
});

check('fingerprint ignores nested list values and preserves valid fields', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    $id = attach_fingerprint(7, [
        'fonts' => ['Arial', ['bad'], (object)['bad' => 1], 'Mono'],
        'langs' => ['ru', ['bad'], 'en'], 'hlSig' => [['bad'], 'webdriver'],
        'canvas' => '0123456789abcdef0123456789abcdef', 'cores' => 8,
        'tz' => ['bad'], 'plat' => ['bad'], 'dnt' => ['bad'], 'gpu' => [['bad'], ['bad']],
    ]);
    [$sql, $values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    return $id === 42 && $row['fonts'] === 'Arial,Mono' && $row['languages'] === 'ru,en'
        && $row['headless_signals'] === 'webdriver' && $row['cpu_cores'] === 8
        && $row['timezone'] === '' && $row['platform'] === '' && $row['do_not_track'] === ''
        && $row['webgl_vendor'] === '' && $row['webgl_renderer'] === ''
        && $row['canvas_hash'] === '0123456789abcdef' && $pdo->writes[1][1] === [42, 7];
});
check('fingerprint accepts legacy scalar lists and missing optional fields', function (): bool {
    $pdo = $GLOBALS['regression_pdo'] = new RecordingPDO();
    attach_fingerprint(8, ['fonts' => 'Arial', 'langs' => 'ru', 'hlSig' => null]);
    [$sql, $values] = $pdo->writes[0];
    preg_match('~INSERT INTO fingerprints \(([^)]+)\)~', $sql, $match);
    $row = array_combine(explode(',', $match[1]), $values);
    return $row['fonts'] === 'Arial' && $row['languages'] === 'ru' && $row['headless_signals'] === null;
});
check('redact_query masks mixed legacy separators and encoded keys', fn(): bool =>
    \redact_query('msg=user42;token=secret&%61pi_key=secret;lang=ru')
        === 'msg=user42&token=REDACTED&%61pi_key=REDACTED&lang=ru');
check('redact_query preserves encoded punctuation in marker values', fn(): bool =>
    \redact_query('msg=a%3Bb%26c&key=secret') === 'msg=a%3Bb%26c&key=REDACTED');
check('legacy browser with NULL version formats without a PHP warning', function (): bool {
    $visit = array_fill_keys(['slug', 'country_code', 'city', 'region', 'country_name',
        'asn_org', 'asn', 'is_proxy', 'browser_v', 'os', 'device', 'accept_lang'], null)
        + ['kind' => 'pixel', 'browser' => 'Chrome', 'ip_str' => '203.0.113.7'];
    return str_contains(\format_visit_message($visit), '🌐 Chrome');
});
restore_error_handler();
exit($failed === 0 ? 0 : 1);
