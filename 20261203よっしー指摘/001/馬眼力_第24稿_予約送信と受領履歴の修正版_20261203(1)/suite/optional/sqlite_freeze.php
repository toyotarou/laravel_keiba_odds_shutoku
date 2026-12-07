<?php
/* Optional Linux CLI integration test; PHP 8+, pdo_sqlite, mbstring, pcntl.
 * Run: php optional/sqlite_freeze.php [path/to/work]
 * Both processes call the real freezePredictionInput(). SQLite BEGIN IMMEDIATE serializes
 * database writers; it does not implement InnoDB row locks or test MySQL isolation.
 */
namespace App\Http\Controllers { class Controller {} }
namespace App\Constants { class Constants { const ODDS_DB_FIRST=999; const ODDS_DB_LAST=0; } }
namespace App\Http\Controllers\Api {
    class BaganrikiExpectedFiles { static function path(string $file): string { return $GLOBALS['work'].'/'.basename($file); } }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiPrompt,BaganrikiTime,BaganrikiWorker};
foreach (['pdo_sqlite','mbstring','pcntl'] as $extension) {
    if (!extension_loaded($extension)) { fwrite(STDERR,"Optional test requires $extension\n"); exit(2); }
}
$work=realpath($argv[1] ?? dirname(__DIR__).'/work');
if (!$work || !is_file($work.'/AiController.php')) { throw new RuntimeException('Pass the directory containing AiController.php'); }
spl_autoload_register(static function($class) use ($work) {
    $file=$work.'/'.basename(str_replace('\\','/',$class)).'.php'; if (is_file($file)) require_once $file;
});
function env($name,$default=null) { return ['BAGANRIKI_PREDICTION_PROMPT'=>'on','BAGANRIKI_PREDICTION_PROMPT_DIR'=>$GLOBALS['tmp']][$name] ?? $default; }
function app(?string $class=null): object {
    return $class ? (new ReflectionClass($class))->newInstanceWithoutConstructor() : new class { function runningInConsole(): bool { return true; } };
}
class Log { static function info($s,$ctx) {} static function error($s,$ctx) { if (isset($ctx['message'])) throw new RuntimeException($ctx['message']); } }
class Schema { static function hasTable($t): bool { return (bool)sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?",[$t])->fetchColumn(); } }
function sql(string $query,array $args=[]): PDOStatement {
    $stmt=DB::$pdo->prepare($query); $stmt->execute($args); return $stmt;
}
class DB {
    static ?PDO $pdo=null;
    static ?\Closure $beforeBegin=null, $afterBegin=null;
    static function table($name): Query { return new Query($name); }
    static function transaction(callable $fn) {
        $before=self::$beforeBegin; self::$beforeBegin=null; if ($before) $before();
        self::$pdo->exec('BEGIN IMMEDIATE');
        try {
            $after=self::$afterBegin; self::$afterBegin=null; if ($after) $after();
            $out=$fn(); self::$pdo->exec('COMMIT'); return $out;
        } catch (Throwable $e) { self::$pdo->exec('ROLLBACK'); throw $e; }
    }
}
class Query {
    private array $where=[], $args=[]; private string $order=''; private bool $distinct=false;
    function __construct(private string $name) {}
    function where($key,$value): self {
        $this->where[]=$key.($value===null ? ' IS NULL' : '=?'); if ($value!==null) $this->args[]=$value; return $this;
    }
    function whereIn($key,$values): self {
        $this->where[]=$key.' IN ('.implode(',',array_fill(0,count($values),'?')).')'; array_push($this->args,...$values); return $this;
    }
    function lockForUpdate(): self { return $this; } // SQLite's single-writer reservation was acquired at BEGIN.
    function orderBy($key): self { $this->order=' ORDER BY '.$key; return $this; }
    function distinct(): self { $this->distinct=true; return $this; }
    private function select(string $cols,string $limit=''): PDOStatement {
        $condition=$this->where ? ' WHERE '.implode(' AND ',$this->where) : '';
        return sql('SELECT '.$cols.' FROM '.$this->name.$condition.$this->order.$limit,$this->args);
    }
    function get($cols=['*']) { return $this->select(implode(',',$cols))->fetchAll(PDO::FETCH_OBJ); }
    function first($cols=['*']) { return $this->select(implode(',',$cols),' LIMIT 1')->fetchObject() ?: null; }
    function exists(): bool { return (bool)$this->select('1',' LIMIT 1')->fetchColumn(); }
    function count($col='*'): int { return (int)$this->select('COUNT('.($this->distinct?'DISTINCT ':'').$col.')')->fetchColumn(); }
    private function write(array $data,string $verb): void {
        sql($verb.' INTO '.$this->name.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));
    }
    function insert($data) { $this->write($data,'INSERT'); }
    function insertOrIgnore($data) { $this->write($data,'INSERT OR IGNORE'); }
    function insertGetId($data): int { $this->insert($data); return (int)DB::$pdo->lastInsertId(); }
}
function connect(string $file): PDO {
    $p=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $p->exec('PRAGMA busy_timeout=5000'); return $p;
}
function seed(): void {
    $raceKeys='date TEXT, kaisuu INTEGER, basho TEXT, day INTEGER, race INTEGER';
    $schemas=[
        't_horse_odds_finder_races'=>"$raceKeys, start_time TEXT",
        't_horse_odds_finder_horses'=>"$raceKeys, num INTEGER, name TEXT",
        't_horse_odds_finder_odds'=>"$raceKeys, num INTEGER, minutes_before_start INTEGER, odds, fuku_min, fuku_max",
        'baganriki_acquisition_batches'=>'race_id TEXT, slot INTEGER, batch_id TEXT UNIQUE, slot_scheduled_at, request_started_at, response_received_at, available_at, source_updated_at, committed INTEGER, payload_hash, raw_payload',
        'baganriki_snapshots'=>'race_id TEXT NOT NULL, generation INTEGER NOT NULL, run_id, release_version, common_json, input_json_1st, input_json_2nd, snapshot_hash, frozen_nums, frozen_rank, mode, mode_status, allocation_mode, mode_policy_id, display_rating, signals, s_min, s_max, s0, target_count, quota_1st, quota_2nd, quota_adjustments, collection_audit, coverage, anchor_at, cutoff_at, input_freeze_at, frozen_at, sales_close_at, input_invalid_code, input_invalid_reason, created_at, UNIQUE(race_id,generation)',
        'baganriki_race_runs'=>'run_id TEXT UNIQUE, race_id, generation INTEGER, run_kind, status, entry_count, acquired_count, frozen_count, active_count, invalid_code, invalid_reason, release_version, created_at, updated_at',
        'baganriki_live_states'=>'snapshot_id INTEGER UNIQUE, cancellations, active_count, live_target_count, live_quota, live_close, state_revision, response_revision, publication_revision, latest_publication_id, updated_at',
        'baganriki_audit_events'=>'race_id, snapshot_id INTEGER, kind, happened_at, old_revision, new_revision, diagnostics, related_id'
    ];
    foreach ($schemas as $t=>$columns) DB::$pdo->exec("CREATE TABLE $t (id INTEGER PRIMARY KEY, $columns)");
    $key=['date'=>'2026-11-28','kaisuu'=>5,'basho'=>'05','day'=>7,'race'=>1];
    DB::table('t_horse_odds_finder_races')->insert($key+['start_time'=>'10:00:00']);
    $odds=[];
    foreach (range(1,8) as $n) {
        DB::table('t_horse_odds_finder_horses')->insert($key+['num'=>$n,'name'=>'H'.$n]);
        $odds[]=['num'=>(string)$n,'tan'=>($n+1).'.0','fuku_min'=>'1.2','fuku_max'=>'2.0'];
    }
    $raw=json_encode($odds,JSON_THROW_ON_ERROR);
    DB::table('baganriki_acquisition_batches')->insert(['race_id'=>'20261128-5-05-7-1','slot'=>6,'batch_id'=>'six',
        'slot_scheduled_at'=>'2026-11-28 09:54:00','request_started_at'=>'2026-11-28 09:54:00',
        'response_received_at'=>'2026-11-28 09:54:01','available_at'=>'2026-11-28 09:54:02','committed'=>1,'payload_hash'=>hash('sha256',$raw),'raw_payload'=>$raw]);
}
function freezeKind(string $kind): array {
    BaganrikiWorker::setTestNow(BaganrikiTime::us('2026-11-28T09:55:10+09:00'));
    $result=app(AiController::class)->freezePredictionInput('2026-11-28',5,'05',7,1,[],$kind,false);
    if (!($result['ok'] ?? false)) throw new RuntimeException('Freeze failed: '.json_encode($result,JSON_UNESCAPED_UNICODE));
    return $result;
}
function readMessage($socket,string $want): void {
    $value=trim((string)fgets($socket)); if ($value!==$want) throw new RuntimeException("Expected $want; received $value");
}
$tmp=sys_get_temp_dir().'/freeze-sqlite-'.bin2hex(random_bytes(8));
mkdir($tmp,0700); $owner=getmypid();
register_shutdown_function(static function() use ($tmp,$owner) {
    if (getmypid()!==$owner) return;
    DB::$pdo=null; foreach (glob($tmp.'/*') as $f) unlink($f); rmdir($tmp);
});
$body=implode("\n",[BaganrikiPrompt::BEGIN,BaganrikiPrompt::END,BaganrikiPrompt::SCHEMA_VERSION,BaganrikiPrompt::PROMPT_VERSION,'【最優先規則】','【出力形式】','【実入力】']);
foreach (BaganrikiPrompt::FILES as $file) file_put_contents($tmp.'/'.$file,$body);
$file=$tmp.'/test.sqlite'; DB::$pdo=connect($file); DB::$pdo->exec('PRAGMA journal_mode=WAL'); seed(); DB::$pdo=null;
[$parent,$child]=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
$pid=pcntl_fork(); if ($pid<0) throw new RuntimeException('fork failed');
if ($pid===0) {
    fclose($parent); stream_set_timeout($child,8); DB::$pdo=connect($file);
    try {
        DB::$beforeBegin=static function() use ($child) {
            fwrite($child,"ready\n"); readMessage($child,'winner-locked');
            DB::$pdo->exec('PRAGMA busy_timeout=0');
            try { DB::$pdo->exec('BEGIN IMMEDIATE'); throw new RuntimeException('Writer lock did not block'); }
            catch (PDOException $e) { if (($e->errorInfo[1] ?? null)!==5) throw $e; }
            fwrite($child,"SQLITE_BUSY\n"); DB::$pdo->exec('PRAGMA busy_timeout=5000');
        };
        $x=freezeKind('REPLAY'); fwrite($child,json_encode([$x['skipped'],$x['snapshot_hash']])."\n"); exit(0);
    } catch (Throwable $e) { fwrite($child,'failed: '.$e->getMessage()."\n"); exit(1); }
}
fclose($child); stream_set_timeout($parent,8); DB::$pdo=connect($file);
try {
    DB::$beforeBegin=static fn()=>readMessage($parent,'ready');
    DB::$afterBegin=static function() use ($parent) { fwrite($parent,"winner-locked\n"); readMessage($parent,'SQLITE_BUSY'); };
    $winner=freezeKind('REPLAY');
    $received=trim((string)fgets($parent));
    if (json_decode($received,true)!==[true,$winner['snapshot_hash']] || $winner['skipped']) {
        throw new RuntimeException('Concurrent retry did not reuse the exact snapshot: '.$received);
    }
    $prod=null;
    $other=connect($file);
    DB::$beforeBegin=static function() use ($other,&$prod) {
        $initial=DB::$pdo;
        DB::$pdo=$other;
        try { $prod=freezeKind('PRODUCTION'); } finally { DB::$pdo=$initial; }
    };
    $resume=app(AiController::class)->resumePredictionFreeze('2026-11-28',5,'05',7,1);
    if ([$resume['ran'],$resume['code'],$resume['snapshot_hash']]!==[false,'ALREADY',$prod['snapshot_hash']]) {
        throw new RuntimeException('Resume counted another connection\'s committed production freeze as its own: '.json_encode($resume));
    }
    $generations=array_map('intval',sql('SELECT generation FROM baganriki_snapshots ORDER BY generation')->fetchAll(PDO::FETCH_COLUMN));
    if ($prod['generation']!==0 || $generations!==[0,900] || (int)sql('SELECT COUNT(*) FROM baganriki_race_runs')->fetchColumn()!==2) {
        throw new RuntimeException('Expected one saved row and one run for each generation');
    }
    echo "PASS PHP ".PHP_VERSION." with SQLite ".sql('SELECT sqlite_version()')->fetchColumn().": two processes/connections, SQLITE_BUSY observed, one shared replay, concurrent production resume returned ALREADY\n";
} finally { fclose($parent); pcntl_waitpid($pid,$status); }
if (!pcntl_wifexited($status) || pcntl_wexitstatus($status)!==0) throw new RuntimeException('Child did not complete');
}
