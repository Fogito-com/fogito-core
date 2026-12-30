<?php
declare(strict_types=1);

// Sign-in: Core's answer is kept once and never renewed by the requests in between.
// Company filter: an account signed in without a company matches nothing; visitors and jobs are unchanged.
// Each case runs in its own process because of the constants. With TEST_MONGOD set to a mongod
// binary, the filters also run against a private temporary database.
namespace Fogito\Models {
    class CoreSettings {
        public static int $asked = 0;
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

    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    if (!isset($argv[1])) {
        foreach (['cache', 'company', 'none', 'visitor', 'job', 'skip'] as $case) {
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $case, $code);
            if ($code !== 0) exit(1);
        }
        echo "Sign-in cache and company filter checks passed.\n";
        exit;
    }

    spl_autoload_register(static function ($class) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (str_starts_with($class, 'Fogito\\') && is_file($file)) require $file;
    });
    $case = $argv[1];
    $same = static function ($expected, $actual, string $label) use ($case): void {
        if ($expected !== $actual)
            throw new RuntimeException("$case: $label: expected " . json_encode($expected) . ', got ' . json_encode($actual));
    };
    $app = new Fogito\App();
    $app->set('config', new Fogito\Config(['skipped_filtering_collections' => [], 'skip_filter_business_type' => false,
        'skip_filter_company_id' => $case === 'skip']));
    $store = new class {
        public array $rows = [], $writes = [];
        public function get($key) { return $this->rows[$key] ?? false; }
        public function set($key, $value, $time) { $this->writes[] = $time; $this->rows[$key] = $value; return true; }
    };
    Cache::$data = $store;
    $_COOKIE = $case === 'visitor' ? [] : ['ut' => 'token', 'token_user' => 'me'];
    $answer = static fn(string $company, string $right) => json_encode(['status' => 'success', 'data' => [
        'account' => ['id' => 'me'], 'company' => ['id' => $company, 'business_model' => 0],
        'permissions' => ['list_view' => ['allow' => true, 'selected' => [$right]]]]]);

    if ($case === 'cache') {
        CoreSettings::$answer = $answer('home', 'all');
        Auth::init();
        CoreSettings::$answer = $answer('home', 'self');
        Auth::init();
        Auth::init();
        $same([1, [30]], [CoreSettings::$asked, $store->writes], 'one answer, saved once for 30 seconds');
        $same(['me', true], [Auth::getId(), Auth::checkPermission('list_view', 'all')], 'served from the cache');
        $store->rows = []; // expired
        Auth::init();
        $same([2, [30, 30]], [CoreSettings::$asked, $store->writes], 'asked again after that');
        $same(false, Auth::checkPermission('list_view', 'all'), 'new rights apply');

        $store->rows = $store->writes = [];
        CoreSettings::$answer = json_encode(['status' => 'error', 'error_code' => 1001, 'description' => 'no']);
        Auth::init();
        Auth::init();
        $same([3, [4]], [CoreSettings::$asked, $store->writes], 'a refusal is saved once for 4 seconds');
        $same(1001, Auth::getError()['code'], 'and is an error');

        $store->rows = $store->writes = [];
        CoreSettings::$answer = false;
        Auth::init();
        $same([4, []], [CoreSettings::$asked, $store->writes], 'an outage is not saved');
        echo "ok $case\n";
        exit;
    }

    if ($case !== 'job') {
        CoreSettings::$answer = $case === 'visitor'
            ? json_encode(['status' => 'success', 'data' => ['account' => false, 'account_error' => ['error_code' => 1001]]])
            : $answer($case === 'company' ? 'home' : '', 'all');
        Auth::init();
        $same(['company' => 'home', 'none' => '', 'skip' => '', 'visitor' => false][$case], COMPANY_ID, 'constant');
    }

    class PrivateRows extends Fogito\Db\ModelManager {
        public static function getSource() { return 'private_rows'; }
    }
    class SharedRows extends Fogito\Db\ModelManager {
        protected static $_shared = true;
        public static function getSource() { return 'shared_rows'; }
    }
    $nothing = ['$in' => []];
    $private = ['company' => ['company_id' => 'home'], 'none' => ['company_id' => $nothing]][$case] ?? [];
    $shared = ['company' => ['company_ids' => ['$in' => ['home']]], 'none' => ['company_ids' => $nothing], 'skip' => ['company_ids' => $nothing]][$case] ?? [];
    PrivateRows::setSource('private_rows');
    $same($private, PrivateRows::filterBinds([]), 'private records');
    $same($private ?: ['company_id' => null], PrivateRows::filterBinds(['company_id' => null]), 'an empty condition is no condition');
    $same(['company_id' => 'chosen'], PrivateRows::filterBinds(['company_id' => 'chosen']), "a query's own condition stays");
    $same($shared, SharedRows::filterBinds([]), 'shared records');
    $same(['company_ids' => ['chosen']], SharedRows::filterBinds(['company_ids' => ['chosen']]), "a query's own shared condition stays");

    if ($mongod = getenv('TEST_MONGOD')) {
        $dir = sys_get_temp_dir() . '/fogito-core-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $port = random_int(30000, 60000);
        $server = proc_open([$mongod, '--dbpath', $dir, '--port', (string)$port, '--bind_ip', '127.0.0.1', '--quiet'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        try {
            $manager = new MongoDB\Driver\Manager("mongodb://127.0.0.1:$port", ['serverSelectionTryOnce' => false, 'serverSelectionTimeoutMS' => 15000]);
            $rows = static function (string $name) use ($manager): array {
                return array_map(static fn($row) => $row->value, $manager->executeQuery("test.$name", new MongoDB\Driver\Query([], ['sort' => ['_id' => 1]]))->toArray());
            };
            foreach ([PrivateRows::class => $private, SharedRows::class => $shared] as $model => $expected) {
                $name = $model::getSource();
                $write = new MongoDB\Driver\BulkWrite();
                foreach (['home', 'other'] as $i => $company)
                    $write->insert(['_id' => $i, 'company_id' => $company, 'company_ids' => [$company], 'value' => 1]);
                $manager->executeBulkWrite("test.$name", $write);
                $filter = $model::filterBinds([]);
                $all = $expected === [] ? 2 : ($case === 'company' ? 1 : 0);
                $same($all, count($manager->executeQuery("test.$name", new MongoDB\Driver\Query($filter))->toArray()), "$name read");
                $update = new MongoDB\Driver\BulkWrite();
                $update->update($filter ?: (object)[], ['$set' => ['value' => 2]], ['multi' => true]);
                $manager->executeBulkWrite("test.$name", $update);
                $same([$all > 0 ? 2 : 1, $all > 1 ? 2 : 1], $rows($name), "$name change");
                $delete = new MongoDB\Driver\BulkWrite();
                $delete->delete($filter ?: (object)[]);
                $manager->executeBulkWrite("test.$name", $delete);
                $same(2 - $all, count($rows($name)), "$name delete");
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
    echo "ok $case\n";
}
