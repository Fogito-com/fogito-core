<?php
// Sign-in: Core's answer is kept once and never renewed by the requests in between.
// Company filter: an account signed in without a company matches nothing; visitors and jobs are unchanged.
// Each case runs in its own process because of the constants. FOGITO_CORE names another copy of src to
// check. With TEST_MONGOD set to a mongod binary, reading, changing, deleting and bulk inserts also run
// against a private temporary database.
namespace Fogito\Models {
    class CoreSettings {
        public static $asked = 0;
        public static $answer;
        public static function getServer() { return 'https://core.test/s2s'; }
        public static function curl($url, $params = []) { self::$asked++; return self::$answer; }
        public static function setData($data) {}
    }
}
namespace {
    use Fogito\Lib\Auth;
    use Fogito\Lib\Cache;
    use Fogito\Models\CoreSettings;

    error_reporting(E_ERROR | E_PARSE); // the 1.x code reads missing keys
    if (!isset($argv[1])) {
        foreach (['cache', 'company', 'none', 'visitor', 'module', 'skip'] as $case) {
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $case, $code);
            if ($code !== 0) exit(1);
        }
        echo "Sign-in cache and company filter checks passed.\n";
        exit;
    }
    $src = getenv('FOGITO_CORE') ?: dirname(__DIR__) . '/src';
    spl_autoload_register(static function ($class) use ($src) {
        $file = $src . '/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (strpos($class, 'Fogito\\') === 0 && is_file($file)) require $file;
    });
    $case = $argv[1];
    $same = static function ($expected, $actual, $label) use ($case) {
        if ($expected !== $actual) {
            echo "FAILED $case: $label: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
            exit(1);
        }
    };
    $port = random_int(30000, 60000);
    Fogito\App::$di = (object)['config' => new Fogito\Config([
        'skipped_filtering_collections' => [], 'skip_filter_business_type' => false, 'skip_filter_company_id' => $case === 'skip',
        'databases' => ['default' => ['host' => '127.0.0.1', 'port' => $port, 'dbname' => 'test']]])];
    class Store {
        public $rows = [], $writes = [];
        public function get($key) { return $this->rows[$key] ?? false; }
        public function set($key, $value) { $this->writes[] = func_get_args()[count(func_get_args()) - 1]; $this->rows[$key] = $value; return true; }
    }
    $store = Cache::$data = new Store();
    $_COOKIE = $case === 'visitor' ? [] : ['ut' => 'token', 'token_user' => 'me'];
    $answer = static function ($company, $right) {
        return json_encode(['status' => 'success', 'data' => [
            'account' => ['id' => 'me'], 'company' => ['id' => $company, 'business_model' => 0, 'branch_ids' => []],
            'permissions' => ['list_view' => ['allow' => true, 'selected' => [$right]]]]]);
    };

    if ($case === 'cache') {
        CoreSettings::$answer = $answer('home', 'all');
        Auth::init();
        CoreSettings::$answer = $answer('home', 'self');
        @Auth::init();
        @Auth::init();
        $same([1, [30]], [CoreSettings::$asked, $store->writes], 'one answer, saved once for 30 seconds');
        $same(['me', true], [Auth::getId(), Auth::checkPermission('list_view', 'all')], 'served from the cache');
        $store->rows = []; // expired
        @Auth::init();
        $same([2, [30, 30]], [CoreSettings::$asked, $store->writes], 'asked again after that');
        $same(false, Auth::checkPermission('list_view', 'all'), 'new rights apply');
        $store->rows = $store->writes = [];
        CoreSettings::$answer = json_encode(['status' => 'error', 'error_code' => 1001, 'description' => 'no']);
        @Auth::init();
        @Auth::init();
        $same([3, [4]], [CoreSettings::$asked, $store->writes], 'a refusal is saved once for 4 seconds');
        echo "ok $case\n";
        exit;
    }

    if ($case === 'module') define('COMPANY_ID', ['$ne' => 0]); // as many Tasks modules and jobs do
    CoreSettings::$answer = $case === 'visitor'
        ? json_encode(['status' => 'success', 'data' => ['account' => false, 'account_error' => ['error_code' => 1001]]])
        : $answer($case === 'company' ? 'home' : '', 'all');
    @Auth::init();
    $same(['company' => 'home', 'none' => '', 'skip' => '', 'visitor' => false, 'module' => ['$ne' => 0]][$case], COMPANY_ID, 'constant');

    defined('ENABLE_INDEX_ASSISTANT') || define('ENABLE_INDEX_ASSISTANT', false); // read by Tasks' own copy
    class PrivateRows extends Fogito\Db\ModelManager {
        public static function getSource() { return 'private_rows'; }
    }
    PrivateRows::setSource('private_rows');
    $expected = ['company' => ['company_id' => 'home'], 'none' => ['company_id' => ['$in' => []]], 'module' => ['company_id' => ['$ne' => 0]]][$case] ?? [];
    $same($expected, PrivateRows::filterBinds([]), 'records');
    $same(['company_id' => 'chosen'], PrivateRows::filterBinds(['company_id' => 'chosen']), "a query's own condition stays");

    if ($mongod = getenv('TEST_MONGOD')) {
        $dir = sys_get_temp_dir() . '/fogito-core-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $null = [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']];
        $server = proc_open([$mongod, '--dbpath', $dir, '--port', (string)$port, '--bind_ip', '127.0.0.1', '--quiet'], $null, $pipes);
        register_shutdown_function(static function () use ($server, $dir) {
            proc_terminate($server);
            proc_close($server);
            exec('rm -rf ' . escapeshellarg($dir));
        });
        $raw = new MongoDB\Driver\Manager("mongodb://127.0.0.1:$port", ['serverSelectionTryOnce' => false, 'serverSelectionTimeoutMS' => 15000]);
        $rows = static function () use ($raw) {
            return array_map(static function ($row) { return $row->value; },
                $raw->executeQuery('test.private_rows', new MongoDB\Driver\Query([], ['sort' => ['_id' => 1]]))->toArray());
        };
        $write = new MongoDB\Driver\BulkWrite();
        foreach (['home', 'other'] as $i => $company) $write->insert(['_id' => $i, 'company_id' => $company, 'value' => 1]);
        $raw->executeBulkWrite('test.private_rows', $write);
        $seen = ['company' => 1, 'none' => 0][$case] ?? 2;
        $same($seen, count(PrivateRows::find([['value' => 1]])), 'read');
        $same($seen, (int)PrivateRows::count([['value' => 1]]), 'count');
        PrivateRows::update(['value' => 1], ['value' => 2]);
        $same([$seen > 0 ? 2 : 1, $seen > 1 ? 2 : 1], $rows(), 'change');
        PrivateRows::deleteRaw(['value' => ['$gt' => 0]]);
        $same(2 - $seen, count($rows()), 'delete');
        if ($case === 'none') {
            PrivateRows::insertBulk([['value' => 9]]);
            $new = $raw->executeQuery('test.private_rows', new MongoDB\Driver\Query(['value' => 9]))->toArray();
            $same([1, false], [count($new), isset($new[0]->company_id)], 'a bulk insert saves no condition');
        }
    }
    echo "ok $case\n";
}
