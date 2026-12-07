<?php
// Run with PHP 8.1+ and mbstring. Real publishWhenReady, frozen input, merge, live changes,
// intent, and audit/replay code. Only Laravel persistence and accepted role readouts are doubles.
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Api {
    // The supplied source archive stores config and schemas beside the PHP files.
    class BaganrikiExpectedFiles {
        public static function path(string $name): string { return dirname(__DIR__,2).'/work/'.basename($name); }
    }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiCandidateSelection as Selection,BaganrikiTime,BaganrikiWorker};

spl_autoload_register(static function (string $class): void {
    $file = dirname(__DIR__,2).'/work/'.basename(str_replace('\\', '/', $class)).'.php';
    if (is_file($file)) { require_once $file; }
});
function env(string $key, mixed $default = null): mixed { return $default; }
function app(?string $class = null): object {
    if ($class !== null) { return (new ReflectionClass($class))->newInstanceWithoutConstructor(); }
    return new class { public function runningInConsole(): bool { return true; } };
}
class Schema { public static function hasTable(string $table): bool { return true; } }
class Log {
    public static function warning(string $message, array $details): void { throw new RuntimeException($message.json_encode($details)); }
    public static function info(string $message, array $details): void {}
    public static function error(string $message, array $details): void {
        if (isset($details['message'])) { throw new RuntimeException($details['message']); }
    }
}
class DB {
    public static array $rows = [];
    public static function table(string $table): Query { return new Query($table); }
    public static function transaction(callable $work): mixed { return $work(); }
}
class Query {
    private array $filters = [];
    public function __construct(private string $table) {}
    public function where(string $key, mixed $value): self { $this->filters[$key] = $value; return $this; }
    public function lockForUpdate(): self { return $this; }
    public function orderBy(string $column): self { return $this; } // Rows are inserted in increasing revision order.
    public function orderByDesc(string $column): self { return $this; } // Only empty per-attempt diagnostics here.
    public function get(?array $cols = null): array {
        $rows = [];
        foreach (DB::$rows[$this->table] ?? [] as $row) {
            foreach ($this->filters as $key => $value) {
                if (($row->$key ?? null) != $value) { continue 2; }
            }
            $rows[] = $row;
        }
        return $rows;
    }
    public function exists(): bool { return $this->get() !== []; }
    public function first(?array $cols = null): ?object { $row = $this->get()[0] ?? null; return $row ? clone $row : null; }
    public function value(string $key): mixed { return $this->first()->$key ?? null; }
    public function update(array $data): int {
        $rows = $this->get();
        foreach ($rows as $row) { foreach ($data as $key => $value) { $row->$key = $value; } }
        return count($rows);
    }
    public function insertGetId(array $data): int {
        $id = count(DB::$rows[$this->table] ?? []) + 1;
        DB::$rows[$this->table][] = (object)($data + ['id'=>$id]);
        return $id;
    }
    public function insert(array $data): bool { $this->insertGetId($data); return true; }
}
class TestPublisher extends AiController {
    public array $roles = [];
    public array $runners = [];
    public function acceptedHorsesOf(int $snapshotId, string $role): array {
        if (!isset($this->roles[$role])) { return ['ok'=>false, 'complete'=>false]; }
        $horses = [];
        foreach ($this->runners as $runner) {
            $n = $runner->horse_no;
            if (in_array($n, $this->roles[$role]['missing'] ?? [], true)) { continue; }
            $horse = ['horse_no'=>$n, 'band'=>$runner->band, 'eligibility'=>'NO_EVIDENCE'];
            if (in_array($n, $this->roles[$role]['eligible'] ?? [], true)) {
                $caps = Selection::scoreCaps();
                $horse['eligibility'] = 'ELIGIBLE';
                $horse += ['tier'=>'B', 'rank_basis'=>'SCORE', 'scores'=>array_fill_keys(array_keys($caps), 0),
                    'observed_sum'=>0, 'observed_cap'=>array_sum($caps), 'score_status'=>'complete', 'total_score'=>0,
                    'evidence'=>[['family'=>'market','facts'=>[['source_ref'=>'h4_win_odds_6']]]]];
            }
            $horses[$n] = $horse;
        }
        return ['ok'=>true, 'complete'=>true, 'merged'=>$horses];
    }
    public function markResponseUsed(int $snapshotId, string $role, array $accepted): array {
        $ranks = ['A'=>[], 'B'=>[], 'D'=>[]]; $candidates = [];
        foreach ($accepted['merged'] as $n => $horse) {
            if ($horse['eligibility'] === 'ELIGIBLE') { $ranks[$horse['band']][] = $n; $candidates[] = $n; }
        }
        return ['band_ranks'=>$ranks, 'public_candidates'=>$candidates];
    }
}
function expect(mixed $actual, mixed $wanted, string $what): void {
    if ($actual !== $wanted) { throw new RuntimeException($what.' expected '.json_encode($wanted).' got '.json_encode($actual, JSON_UNESCAPED_UNICODE)); }
}
function resultCode(array $result, string $code): void {
    if (($result['code'] ?? null) !== $code) { throw new RuntimeException('Expected '.$code.', returned '.json_encode($result, JSON_UNESCAPED_UNICODE)); }
}
function diagnoses(): array {
    return array_map(static fn ($r) => json_decode($r->diagnostics, true, 512, JSON_THROW_ON_ERROR),
        DB::table('baganriki_audit_events')->where('kind','PREDICTION_NOT_PUBLISHED')->get());
}

function initPublisher(string $common, array $roleQuotas): array {
    $input = json_decode($common, false, 512, JSON_THROW_ON_ERROR);
    $hash = hash('sha256',$common);
    $nums = array_column($input->runners, 'horse_no'); sort($nums);
    $clock = $input->time_contract;
    $snap = (object)['id'=>1, 'race_id'=>$input->race_id, 'generation'=>0, 'release_version'=>Selection::VERSION,
        'snapshot_hash'=>$hash, 'common_json'=>$common, 'frozen_nums'=>json_encode($nums),
        'mode_status'=>$input->mode_status, 'allocation_mode'=>$input->allocation_mode,
        'target_count'=>$input->target_count, 'sales_close_at'=>(new DateTimeImmutable($clock->sales_close_at))->format('Y-m-d H:i:s')];
    foreach ($roleQuotas as $role => $quota) {
        $roleInput = clone $input; $roleInput->snapshot_hash = $hash; $roleInput->ai_role = $role;
        $roleInput->role_cap = array_sum((array)$quota); $roleInput->role_quota = $quota;
        $snap->{'input_json_'.$role} = json_encode($roleInput, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
    $live = (object)['snapshot_id'=>1, 'state_revision'=>0, 'response_revision'=>0, 'publication_revision'=>0,
        'latest_publication_id'=>null, 'active_count'=>count($nums), 'cancellations'=>'[]',
        'live_quota'=>json_encode($input->quota),'live_target_count'=>$input->target_count,'live_close'=>null];
    $anchor = new DateTimeImmutable($clock->anchor_at);
    [, $meeting, $venue, $day, $race] = explode('-', $input->race_id);
    DB::$rows = [
        't_horse_odds_finder_races'=>[(object)['date'=>$anchor->format('Y-m-d'),'kaisuu'=>(int)$meeting,
            'basho'=>$venue,'day'=>(int)$day,'race'=>(int)$race,'start_time'=>$anchor->format('H:i:s')]],
        'baganriki_snapshots'=>[$snap],
        'baganriki_live_states'=>[$live],
    ];
    BaganrikiWorker::setTestNow(BaganrikiTime::us($clock->reply_deadline) + 5000000);
    $publisher = (new ReflectionClass(TestPublisher::class))->newInstanceWithoutConstructor();
    $publisher->runners = $input->runners;
    return [$publisher, $live];
}
function publishOnce(array $roles): array {
    global $live, $publisher;
    ++$live->response_revision; $publisher->roles = $roles;
    return $publisher->publishWhenReady(1);
}
}
