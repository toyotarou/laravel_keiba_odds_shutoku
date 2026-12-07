<?php
// W2 freeze replay using synthetic pre-race quotes and in-memory framework services.
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Api {
    // BaganrikiWorker::setTestNow uses elapsed wall time. Advance the simulated
    // test clock only when the simulated provider or patrol is scheduled.
    function gettimeofday(bool $asFloat = false) {
        return ['sec'=>1700000000,'usec'=>0];
    }
}
namespace Illuminate\Console { class Command {} }
namespace App\Constants {
    class Constants {
        public const ODDS_DB_FIRST = 999;
        public const ODDS_DB_LAST = 0;
    }
}
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiPrompt, BaganrikiTime, BaganrikiWorker};

const RACE_DATE = '2026-11-28';
const RACE_ID = '20261128-5-05-7-1';
const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) return;
    $path = getenv('PREMIUM_AUDIT_BASE') . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) require_once $path;
});
require_once getenv('PREMIUM_AUDIT_SCORE');

function storage_path(string $name): string {
    return getenv('PREMIUM_AUDIT_BASE') . '/storage/' . $name;
}
function app(?string $class = null): object {
    return $class === null
        ? new class { public function runningInConsole(): bool { return true; } }
        : (new ReflectionClass($class))->newInstanceWithoutConstructor();
}
function env(string $name, mixed $default = null): mixed {
    return match ($name) {
        'BAGANRIKI_PREDICTION_EXPECTED_DIR' => getenv('RECHECK_CONTRACT_ROOT') ?: $default,
        'BAGANRIKI_PREDICTION_EXPECTED' => getenv('RECHECK_FORCE_VERSION')==='w1'?'0':'1',
        'BAGANRIKI_PREDICTION_QUEUE' => 'on', 'BAGANRIKI_PREDICTION_PUBLIC' => '1', 'BAGANRIKI_PREDICTION_TARGETS' => getenv('AUDIT_RACES'),
        'BAGANRIKI_PREDICTION_BUDGET_USD_DAY' => getenv('AUDIT_DAILY_BUDGET') ?: $default,
        'BAGANRIKI_PREDICTION_PROMPT' => '1',
        'BAGANRIKI_PREDICTION_PROMPT_DIR' => $GLOBALS['promptDir'],
        default => $default,
    };
}
function response() { return new class { function json($body,$status=200,$headers=[]) { return $body; } }; }
class Cache { public static function get($k) { return null; } public static function put($k,$v,$time) {} }
class Log {
    public static function warning($message,$details=[]) {}
    public static function info($message, $details): void {}
    public static function error($message, $details): void {
        if (isset($details['message'])) $GLOBALS['caught'][] = [$message, $details['message']];
    }
}
class Schema {
    public static function hasTable($name): bool { return array_key_exists($name, DB::$rows); }
}
class DB {
    public static array $rows = [];
    public static int $depth = 0;
    public static function table(string $table): Query { return new Query($table); }
    public static function transaction(callable $work): mixed {
        $prior = unserialize(serialize(self::$rows));
        ++self::$depth;
        try {
            return $work();
        } catch (Throwable $error) {
            self::$rows = $prior;
            throw $error;
        } finally {
            --self::$depth;
        }
    }
}
class ResultRows extends ArrayObject {
    public function each(callable $function): self {
        foreach ($this as $index => $row) $function($row, $index);
        return $this;
    }
    public function keyBy(string $field): array {
        $byField = [];
        foreach ($this as $row) $byField[$row->$field] = $row;
        return $byField;
    }
}
// Small in-memory adapter for the reads and writes exercised by this single-process replay.
class Query {
    private array $filters = [];
    private ?string $targetRace = null;
    private array $order = [];
    private ?int $maxRows = null;
    public function __construct(private string $table) {}
    public function where($field, $value, $bound = null): self {
        if ($field === 'race_id' && is_string($value)) $this->targetRace = $value;
        if (func_num_args() === 2) return $this->whereIn($field, [$value]);
        $this->filters[] = match ($value) {
            '>=' => static fn ($r) => isset($r->$field) && $r->$field >= $bound,
            '<' => static fn ($r) => isset($r->$field) && $r->$field < $bound,
            default => throw new RuntimeException("Unimplemented comparison $value"),
        };
        return $this;
    }
    public function whereIn($field, $values): self {
        if ($this->table === 't_horse_odds_finder_races' && $field === 'basho') {
            $group = in_array('01', $values, true) ? 'ALL' : 'TEST';
            if (($GLOBALS['failGroup'] ?? null) === $group) {
                $GLOBALS['failGroup'] = null;
                throw new RuntimeException('synthetic one-shot venue list failure for '.$group);
            }
        }
        $this->filters[] = static fn ($r) => in_array($r->$field ?? null, $values);
        return $this;
    }
    public function whereNull($field): self {
        $this->filters[] = static fn($r) => !isset($r->$field);
        return $this;
    }
    public function whereNotNull($field): self {
        $this->filters[] = static fn ($r) => isset($r->$field);
        return $this;
    }
    public function whereBetween($field, $bounds): self {
        $this->filters[] = static fn ($r) => isset($r->$field) && $r->$field >= $bounds[0] && $r->$field <= $bounds[1];
        return $this;
    }
    public function orderBy($field): self { $this->order[] = [$field, 1]; return $this; }
    public function orderByDesc($field): self { $this->order[] = [$field, -1]; return $this; }
    public function limit($n): self { $this->maxRows = $n; return $this; }
    public function distinct(): self { return $this; } // The queried odds table is empty.
    public function lockForUpdate(): self {
        if (DB::$depth === 0) throw new RuntimeException('Row lock outside transaction');
        return $this;
    }
    public function get($columns = null): ResultRows {
        $rows = DB::$rows[$this->table] ?? [];
        foreach ($this->filters as $filter) $rows = array_filter($rows, $filter);
        if ($this->order) {
            usort($rows, function ($a, $b) {
                foreach ($this->order as [$field, $direction]) {
                    $cmp = ($a->$field ?? null) <=> ($b->$field ?? null);
                    if ($cmp !== 0) return $direction * $cmp;
                }
                return 0;
            });
        }
        return new ResultRows(array_slice($rows, 0, $this->maxRows));
    }
    public function count($field = null): int { return count($this->get()); }
    public function exists(): bool {
        if ($this->table === 'baganriki_snapshots' && $this->targetRace === RACE_ID && !empty($GLOBALS['inject_failure'])) {
            $GLOBALS['inject_failure'] = false;
            throw new RuntimeException('simulated single DB read failure for first race');
        }
        return $this->count() > 0;
    }
    public function first($columns = null): ?object {
        $row = $this->get()[0] ?? null;
        return $row ? clone $row : null;
    }
    public function value($field): mixed { return $this->first()->$field ?? null; }
    public function insertGetId($data): int {
        $id = count(DB::$rows[$this->table] ?? []) + 1;
        DB::$rows[$this->table][] = (object) ($data + ['id' => $id]);
        return $id;
    }
    public function insert($data): bool { return $this->insertGetId($data) > 0; }
    public function insertOrIgnore($data): int { return $this->insertGetId($data); }
    public function update($data): int {
        $rows = $this->get();
        foreach ($rows as $row) {
            foreach ($data as $key => $value) $row->$key = $value;
        }
        return count($rows);
    }
}

function timeUs(string $clock): int {
    return BaganrikiTime::us(RACE_DATE . 'T' . $clock . '+09:00');
}
function prepareField(): object {
    DB::$rows = array_fill_keys([
        'baganriki_snapshots', 'baganriki_live_states', 'baganriki_race_runs', 'baganriki_audit_events',
        'baganriki_acquisition_batches', 't_horse_odds_finder_odds', 't_horse_odds_finder_expected_score',
        't_horse_odds_finder_race_result_history',
    ], []);
    $key = ['date' => RACE_DATE, 'kaisuu' => 5, 'basho' => '05', 'day' => 7, 'race' => 1];
    $race = (object) ($key + [
        'start_time' => '10:00:00', 'course' => '芝', 'dist' => '1600', 'grade' => '', 'race_name' => '3歳以上1勝クラス',
    ]);
    DB::$rows['t_horse_odds_finder_races'] = [$race];
    $quotes = [];
    foreach (range(1, 14) as $no) {
        DB::$rows['t_horse_odds_finder_horses'][] = (object) ($key + ['num' => $no, 'name' => 'H' . $no]);
        $quotes[] = ['num' => (string) $no, 'tan' => number_format($no + 1, 1, '.', ''), 'fuku_min' => '1.2', 'fuku_max' => '2.0'];
    }
    $raw = json_encode($quotes, JSON_FLAGS);
    foreach ([6, 9, 12, 15, 18, 21] as $slot) {
        $scheduled = timeUs('10:00:00') - $slot * 60_000_000;
        DB::$rows['baganriki_acquisition_batches'][] = (object) [
            'race_id' => RACE_ID, 'slot' => $slot, 'batch_id' => $slot === 6 ? 'ordinary-six' : 'ordinary-' . $slot,
            'slot_scheduled_at' => BaganrikiWorker::toDb($scheduled), 'request_started_at' => BaganrikiWorker::toDb($scheduled),
            'response_received_at' => BaganrikiWorker::toDb($scheduled + 1_000_000),
            'available_at' => BaganrikiWorker::toDb($scheduled + 2_000_000), 'source_updated_at' => null,
            'committed' => 1, 'payload_hash' => hash('sha256', $raw), 'raw_payload' => $raw,
        ];
    }
    return $race;
}
// The base contains the W2 prompt texts. Its earlier W1 builder also checks these markers.
$promptDir = sys_get_temp_dir() . '/baganriki-market-test-' . bin2hex(random_bytes(6));
mkdir($promptDir, 0700);
$markers = implode("\n", [BaganrikiPrompt::BEGIN, BaganrikiPrompt::END, BaganrikiPrompt::SCHEMA_VERSION,
    BaganrikiPrompt::PROMPT_VERSION, '【最優先規則】', '【出力形式】', '【実入力】']);
foreach (BaganrikiPrompt::FILES as $name) file_put_contents("$promptDir/$name", $markers);
register_shutdown_function(static function () use ($promptDir) {
    foreach (BaganrikiPrompt::FILES as $name) unlink("$promptDir/$name");
    rmdir($promptDir);
});
}
