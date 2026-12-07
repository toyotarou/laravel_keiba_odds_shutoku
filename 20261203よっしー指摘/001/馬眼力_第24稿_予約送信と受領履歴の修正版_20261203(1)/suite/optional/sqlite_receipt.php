<?php
/* Run: php optional/sqlite_receipt.php [path/to/work]
 * PHP 8+ with pdo_sqlite. Two connections share one SQLite WAL database.
 * The real sender, receiver, usage recorder and restart cleanup run locally.
 * The provider returns a deliberately truncated correction. No network is used.
 */
namespace App\Http\Controllers { class Controller {} }
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiTime,BaganrikiWorker};

if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR,"Optional test requires pdo_sqlite\n"); exit(2); }
$work=realpath($argv[1] ?? dirname(__DIR__).'/work');
if (!$work || !is_file($work.'/AiController.php')) throw new RuntimeException('Expected work/AiController.php');
spl_autoload_register(static function(string $class) use ($work) {
    $path=$work.'/'.basename(str_replace('\\','/',$class)).'.php';
    if (is_file($path)) require_once $path;
});
const RACE_ID='20261128-5-05-7-1';
function env($key,$default=null) {
    return ['BAGANRIKI_PREDICTION_QUEUE'=>'on','BAGANRIKI_PREDICTION_TARGETS'=>RACE_ID][$key] ?? $default;
}
function app(?string $class=null): object {
    return $class ? (new ReflectionClass($class))->newInstanceWithoutConstructor()
                  : new class { function runningInConsole(): bool { return true; } };
}
class Log {
    static function info($message,$context) {}
    static function warning($message,$context) {}
    static function error($message,$context) {
        if (isset($context['message'])) throw new RuntimeException($message.' '.$context['message']);
    }
}
function sql(string $query,array $parameters=[]): PDOStatement {
    $statement=DB::$pdo->prepare($query);
    $statement->execute($parameters);
    return $statement;
}
class Schema {
    static function hasTable($name): bool {
        return (bool)sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?",[$name])->fetchColumn();
    }
}
class DB {
    static ?PDO $pdo=null;
    static ?Closure $beforeUsage=null;
    static ?Closure $beforeSettlement=null;
    static bool $inTransaction=false;
    static function table(string $name): Query { return new Query($name); }
    static function transaction(callable $fn) {
        if (self::$inTransaction) return $fn();
        self::$pdo->exec('BEGIN IMMEDIATE');
        self::$inTransaction=true;
        try { $result=$fn(); self::$pdo->exec('COMMIT'); return $result; }
        catch (Throwable $e) { self::$pdo->exec('ROLLBACK'); throw $e; }
        finally { self::$inTransaction=false; }
    }
}
class Query {
    private array $filters=[], $args=[], $order=[];
    function __construct(private string $table) {}
    function where(string $key,$value): self {
        $this->filters[]=$key.'=?'; $this->args[]=$value; return $this;
    }
    function lockForUpdate(): self { return $this; } // BEGIN IMMEDIATE takes the SQLite write lock.
    function orderByDesc(string $key): self { $this->order[]=$key.' DESC'; return $this; }
    function orderBy(string $key): self { $this->order[]=$key; return $this; }
    private function condition(): string { return $this->filters ? ' WHERE '.implode(' AND ',$this->filters) : ''; }
    private function select(string $cols,string $limit=''): PDOStatement {
        $order=$this->order ? ' ORDER BY '.implode(',',$this->order) : '';
        return sql('SELECT '.$cols.' FROM '.$this->table.$this->condition().$order.$limit,$this->args);
    }
    function get(array $cols=['*']): array { return $this->select(implode(',',$cols))->fetchAll(PDO::FETCH_OBJ); }
    function first(array $cols=['*']) { return $this->select(implode(',',$cols),' LIMIT 1')->fetchObject() ?: null; }
    function exists(): bool { return (bool)$this->select('1',' LIMIT 1')->fetchColumn(); }
    function insert(array $row): void {
        if ($this->table==='baganriki_audit_events' && $row['kind']==='R122_ROLE_SETTLED' && DB::$beforeSettlement!==null) {
            (DB::$beforeSettlement)();
        }
        if ($this->table==='baganriki_audit_events' && $row['kind']==='R122_USAGE' && DB::$beforeUsage!==null) {
            $hook=DB::$beforeUsage; DB::$beforeUsage=null; $hook();
        }
        $columns=implode(',',array_keys($row));
        $parameters=implode(',',array_fill(0,count($row),'?'));
        sql("INSERT INTO $this->table ($columns) VALUES ($parameters)",array_values($row));
    }
    function update(array $fields): int {
        $assignments=implode(',',array_map(static fn($key)=>$key.'=?',array_keys($fields)));
        return sql("UPDATE $this->table SET $assignments".$this->condition(),array_merge(array_values($fields),$this->args))->rowCount();
    }
}
class LocalProvider extends AiController {
    const BYTES='{"horses":[';
    public int $calls=0, $arrival;
    public function assembleCorrectionRequest(int $snapshotId,string $role,array $insp): array {
        return ['ok'=>true,'system'=>'test','user'=>'{}','user_bytes'=>2,'sha256'=>hash('sha256','{}')];
    }
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        ++$this->calls;
        $sent=BaganrikiWorker::nowUs();
        BaganrikiWorker::setTestNow($this->arrival+100);
        return ['ok'=>true,'code'=>'OK','raw'=>self::BYTES,'complete'=>false,'sent_at_us'=>$sent,'sent_at'=>BaganrikiTime::toJst($sent),
            'arrived'=>['us'=>$this->arrival,'sha256'=>hash('sha256',self::BYTES)]];
    }
}
function expect($actual,$expected,string $description): void {
    if ($actual!==$expected) throw new RuntimeException($description.': expected '.json_encode($expected).', got '.json_encode($actual));
}
function checkBoundary(PDO $writer,PDO $reader,int $offset): void {
    DB::$pdo=$writer;
    $tables=[
        't_horse_odds_finder_races'=>'date, kaisuu INTEGER, basho, day INTEGER, race INTEGER, start_time',
        'baganriki_snapshots'=>'race_id,sales_close_at,release_version,frozen_nums',
        'baganriki_live_states'=>'snapshot_id INTEGER,cancellations,active_count INTEGER,response_revision INTEGER,state_revision INTEGER,publication_revision INTEGER,updated_at,live_close',
        'baganriki_ai_attempts'=>'snapshot_id INTEGER,role,attempt_no INTEGER,token UNIQUE,status,complete INTEGER,reserved_at,received_at,raw_response,response_hash,failure_reason',
        'baganriki_audit_events'=>'race_id,snapshot_id INTEGER,kind,happened_at,old_revision INTEGER,new_revision INTEGER,diagnostics,related_id'
    ];
    foreach ($tables as $name=>$columns) {
        $writer->exec("CREATE TABLE IF NOT EXISTS $name (id INTEGER PRIMARY KEY,$columns)");
        $writer->exec("DELETE FROM $name");
    }
    DB::table('t_horse_odds_finder_races')->insert(['date'=>'2026-11-28','kaisuu'=>5,'basho'=>'05','day'=>7,'race'=>1,'start_time'=>'15:01:00']);
    DB::table('baganriki_snapshots')->insert(['id'=>1,'race_id'=>RACE_ID,'sales_close_at'=>'2026-11-28 15:00:00.000000','release_version'=>'legacy','frozen_nums'=>'[1,2]']);
    DB::table('baganriki_live_states')->insert(['snapshot_id'=>1,'state_revision'=>0,'response_revision'=>0,'publication_revision'=>0,'cancellations'=>'[]','active_count'=>2]);
    $start=BaganrikiWorker::dbUs('2026-11-28 14:54:00');
    $deadline=BaganrikiWorker::dbUs('2026-11-28 14:58:30');
    BaganrikiWorker::setTestNow($start);
    foreach (['1st','2nd'] as $role) {
        $reserved=BaganrikiWorker::reserve(1,$role,0,$start);
        expect($reserved['code'],'OK','initial reservation');
        expect(BaganrikiWorker::allowSend($reserved['token'],$start+1)['code'],'OK','initial authorization');
        // An abort at the last write must undo both the raw response and the revision bump.
        if ($role==='1st') {
            $before = (int)$reader->query("SELECT response_revision FROM baganriki_live_states")->fetchColumn();
            $writer->exec("CREATE TRIGGER interrupt_receipt BEFORE INSERT ON baganriki_audit_events WHEN NEW.kind='QUEUE_RECEIVED' BEGIN SELECT RAISE(ABORT,'receipt audit interrupted'); END");
            try {
                BaganrikiWorker::receive($reserved['token'],'{"role":"1st"}',true,$start+2);
                throw new RuntimeException('fault injection did not interrupt the write');
            } catch (PDOException $failure) {
                if (!str_contains($failure->getMessage(),'receipt audit interrupted')) throw $failure;
            }
            $state=$reader->query("SELECT status,raw_response FROM baganriki_ai_attempts WHERE role='1st' AND attempt_no=0")->fetch(PDO::FETCH_NUM);
            expect($state,['SENT',null],'other connection sees a fully rolled back receipt');
            expect((int)$reader->query("SELECT response_revision FROM baganriki_live_states")->fetchColumn(),$before,'failed receipt rolls back its revision');
            $writer->exec('DROP TRIGGER interrupt_receipt');
        }
        expect(BaganrikiWorker::receive($reserved['token'],'{"role":"'.$role.'"}',true,$start+2)['code'],'OK','initial receipt');
        expect(BaganrikiWorker::receive($reserved['token'],'{"role":"'.$role.'"}',true,$start+2)['code'],'IDEMPOTENT','exact duplicate after recovery');
        expect(BaganrikiWorker::receive($reserved['token'],'different',true,$start+2)['code'],'RESPONSE_MISMATCH','different duplicate after recovery');
        expect((int)$reader->query("SELECT COUNT(*) FROM baganriki_audit_events WHERE kind='QUEUE_RECEIVED'")->fetchColumn(),$role==='1st'?1:2,'one receipt event per initial response');
    }
    BaganrikiWorker::setTestNow($start+1000);
    $provider=app(LocalProvider::class);
    $provider->arrival=$deadline+$offset;
    $onTime=$offset<=0;
    DB::$beforeUsage=static function() use ($reader,$writer,$deadline,$provider,$onTime) {
        expect(DB::$inTransaction,false,'sender released the receipt transaction before accounting');
        try {
            DB::$pdo=$reader;
            $saved=DB::table('baganriki_ai_attempts')->where('role','1st')->where('attempt_no',1)->first();
            expect($saved->status,$onTime?'RECEIVED':'SENT','second connection sees the correct committed state');
            if ($onTime) {
                expect([$saved->raw_response,$saved->response_hash,(int)$saved->complete,$saved->received_at],
                    [LocalProvider::BYTES,hash('sha256',LocalProvider::BYTES),0,BaganrikiWorker::toDb($provider->arrival)],'truncated receipt and arrival');
            }
            expect((int)sql("SELECT COUNT(*) FROM baganriki_audit_events WHERE kind='R122_USAGE'")->fetchColumn(),0,'usage not yet written');
            expect((int)sql("SELECT COUNT(*) FROM baganriki_audit_events WHERE kind='QUEUE_RECEIVED' AND related_id='1st#1'")->fetchColumn(),(int)$onTime,'committed receipt event');
            BaganrikiWorker::setTestNow($deadline+100000);
            expect(BaganrikiWorker::resume(1,$deadline+100000)['unknown'],$onTime?[]:['1st#1'],'cleanup result on second connection');
        } finally { DB::$pdo=$writer; }
    };
    $result=$provider->sendCorrectionRequest(1,'1st',[]);
    expect(DB::$beforeUsage,null,'usage hook ran');
    expect($result['code'],$onTime?'OK':'DEADLINE_PASSED','correction at offset '.$offset);
    DB::$pdo=$reader;
    expect(DB::table('baganriki_ai_attempts')->where('role','1st')->where('attempt_no',1)->first()->status,
        $onTime?'RECEIVED':'UNKNOWN_RESULT','final correction state');
    expect((int)sql("SELECT COUNT(*) FROM baganriki_ai_attempts WHERE attempt_no=0 AND status='RECEIVED'")->fetchColumn(),2,'both initial receipts retained');
    expect([$provider->calls,(int)sql("SELECT COUNT(*) FROM baganriki_audit_events WHERE kind='R122_USAGE'")->fetchColumn()],[1,1],'one provider call and one usage record');
}

/** Pause the first worker after its final check while a second process opens the same role and revision. */
function checkConcurrentSettlement(string $file,string $version): void {
    $spawn=static function(bool $pause) use ($file,$version) {
        $pipes=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
        if ($pipes===false) throw new RuntimeException('Could not open settlement control socket');
        $pid=pcntl_fork();
        if ($pid<0) throw new RuntimeException('Could not fork settlement worker');
        if ($pid===0) {
            fclose($pipes[0]); $socket=$pipes[1]; stream_set_timeout($socket,8);
            try {
                DB::$pdo=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                DB::$pdo->exec('PRAGMA busy_timeout=6000');
                if ($pause) {
                    DB::$beforeSettlement=static function() use ($socket) {
                        fwrite($socket,"inserting\n");
                        if (fgets($socket)!=="continue\n") throw new RuntimeException('Missing settlement release');
                    };
                } else {
                    fwrite($socket,"started\n");
                }
                $reply=AiController::markRoleSettled(1,'2nd',['resolve_ok'=>true,'resolve_code'=>'OK','merged'=>1],null,$version);
                fwrite($socket,json_encode($reply)."\n");
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR,$error->getMessage().PHP_EOL);
                exit(1);
            }
        }
        fclose($pipes[1]); stream_set_timeout($pipes[0],8);
        return [$pid,$pipes[0]];
    };
    [$firstPid,$first]=$spawn(true);
    expect(fgets($first),"inserting\n",'first worker is about to write the settlement');
    [$secondPid,$second]=$spawn(false);
    expect(fgets($second),"started\n",'second worker has started its settlement');
    $read=[$second]; $write=$except=null;
    $ready=stream_select($read,$write,$except,0,400000);
    fwrite($first,"continue\n");
    $firstReply=json_decode(trim((string)fgets($first)),true);
    $secondReply=json_decode(trim((string)fgets($second)),true);
    pcntl_waitpid($firstPid,$firstStatus); pcntl_waitpid($secondPid,$secondStatus);
    fclose($first); fclose($second);
    expect([pcntl_wexitstatus($firstStatus),pcntl_wexitstatus($secondStatus)],[0,0],'settlement workers exited normally');
    expect($ready,0,'the second settlement waits for the first');
    expect([$firstReply['marked'],$secondReply['already']],[true,true],'one worker writes, the other observes the same settlement');
    $reader=new PDO('sqlite:'.$file);
    expect((int)$reader->query("SELECT COUNT(*) FROM baganriki_audit_events WHERE kind='R122_ROLE_SETTLED'")->fetchColumn(),1,'one committed settlement');
}

$file=tempnam(sys_get_temp_dir(),'baganriki-receipt-');
if ($file===false) throw new RuntimeException('Cannot create a temporary SQLite file');
try {
    $writer=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $writer->exec('PRAGMA journal_mode=WAL');
    $reader=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    foreach ([-1,0,1] as $offset) checkBoundary($writer,$reader,$offset);
    $sqlite=$reader->query('SELECT sqlite_version()')->fetchColumn();
    $settlement='';
    if (function_exists('pcntl_fork') && function_exists('stream_socket_pair')) {
        $version=AiController::roleResponseVersion(1,'2nd');
        DB::$pdo=null; unset($writer,$reader);
        checkConcurrentSettlement($file,$version);
        $settlement=', one settlement from two workers';
    }
    echo "PASS PHP ".PHP_VERSION." SQLite ".$sqlite.": two independent connections, receipt rollback and redelivery, corrections at -1/0/+1 microseconds, cleanup and usage".$settlement."\n";
} finally {
    DB::$beforeUsage=null; DB::$pdo=null; unset($writer,$reader);
    foreach ([$file,$file.'-wal',$file.'-shm'] as $path) if (is_file($path)) unlink($path);
}
}
