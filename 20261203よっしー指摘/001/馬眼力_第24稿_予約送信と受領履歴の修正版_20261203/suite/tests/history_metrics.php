<?php
// The positive control uses the original Kyoto 2R first-role JSON and publication 1068.
namespace App\Http\Controllers { class Controller {} }
namespace {
    $source = $argv[1] ?? dirname(__DIR__).'/work';
    spl_autoload_register(static function (string $class) use ($source): void {
        $file = $source.'/'.basename(str_replace('\\','/',$class)).'.php';
        if (is_file($file)) require_once $file;
    });
    function env($key, $default = null) { return $default; }
    class Schema { public static function hasTable($name): bool { return false; } }
    class DB {
        public static object $snapshot;
        public static string $firstRaw;
        public static int $rawReads = 0;
        public static function table(string $name): Query { return new Query($name); }
    }
    class Query {
        private array $where = [];
        public function __construct(private string $table) {}
        public function where(string $key, mixed $value): self { $this->where[$key]=$value; return $this; }
        public function orderBy(...$args): self { return $this; }
        public function orderByDesc(...$args): self { return $this; }
        public function first(...$args): ?object { return $this->table==='baganriki_snapshots' ? DB::$snapshot : null; }
        public function value(...$args): mixed { return null; }
        public function get(...$args): array {
            if ($this->table==='baganriki_ai_attempts' && ($this->where['role']??null)==='1st'
                && ($this->where['snapshot_id']??null)===DB::$snapshot->id) {
                ++DB::$rawReads;
                return [(object)['raw_response'=>DB::$firstRaw]];
            }
            return [];
        }
    }
}
namespace App\Http\Controllers\Api {
    final class MetricsHistoryController extends AiController {
        public function __construct() {}
        public function acceptedHorsesOf(int $snapshotId, string $role): array { return ['ok'=>false]; }
    }
    function checkMetrics(bool $condition, string $label): void {
        if (!$condition) throw new \RuntimeException($label);
    }
    function renderMetrics(object $snapshot, object $publication, ?int $race = null): array {
        \DB::$snapshot = $snapshot;
        \DB::$rawReads = 0;
        $render = new \ReflectionMethod(AiController::class,'predictionPublishedAnswer');
        if (PHP_VERSION_ID < 80100) { $render->setAccessible(true); }
        [$day,$meeting,$course,$session,$raceNo]=explode('-',$snapshot->race_id);
        $date=substr($day,0,4).'-'.substr($day,4,2).'-'.substr($day,6,2);
        $view = $render->invoke(new MetricsHistoryController,$snapshot,$publication,[],$date,(int)$meeting,$course,(int)$session,$race ?? (int)$raceNo);
        checkMetrics($view['first']['race_metrics'] === $view['second']['race_metrics'], 'Roles show different metrics');
        return $view['second'];
    }
    function changedGeneration(object $snapshot, array $frozen, string $version, int $n, int $rows): object {
        $copy=clone $snapshot;
        $copy->release_version=$version;
        $frozen['prompt_version']=$version;
        $frozen['schema_version']=$version===BaganrikiPrompt::PROMPT_VERSION ? BaganrikiPrompt::SCHEMA_VERSION : 'baganriki-v041-r12-2-w2-score7-yellow-v2';
        $frozen['N']=$n;
        $frozen['runners']=[];
        for ($i=1;$i<=$rows;++$i) {
            $frozen['runners'][]=['horse_no'=>$i,'win_rank'=>$i,'band'=>BaganrikiAllocation::v04Band($i)];
        }
        unset($copy->input_json_1st);
        $copy->common_json=json_encode($frozen,JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
        $copy->snapshot_hash=hash('sha256',$copy->common_json);
        return $copy;
    }

    $raw=file_get_contents(__DIR__.'/fixtures/metrics_1068_1st.json');
    $entry=json_decode(file_get_contents(__DIR__.'/fixtures/metrics_1068_publication.json'),true,512,JSON_THROW_ON_ERROR);
    $stored=$entry['evidence'];
    $pub=(object)$entry;
    foreach (['evidence','candidates','publication_quota','shortfalls'] as $key) $pub->$key=json_encode($entry[$key],JSON_THROW_ON_ERROR);
    $parsed=BaganrikiJson::decode($raw);
    $in=$parsed['value'];
    $snapshot=(object)['id'=>$pub->snapshot_id,'race_id'=>$in['race_id'],'release_version'=>$in['prompt_version'],
        'snapshot_hash'=>$in['snapshot_hash'],'input_json_1st'=>$raw,'quota_1st'=>$pub->publication_quota];
    foreach (BaganrikiPrompt::HASH_EXCLUDE as $key) unset($in[$key]);
    $common=BaganrikiJson::encode($in,$parsed['map']);
    checkMetrics(hash('sha256',$common)===$snapshot->snapshot_hash,'Original common hash');
    \DB::$firstRaw="<<<BAGANRIKI_V041_R8_BEGIN>>>\n".'{"race_metrics":{"wave_level":5,"lower_entry":4,"big_gap_entry":3}}'."\n<<<BAGANRIKI_V041_R8_END>>>";
    $expected=['波乱度'=>3,'下位進入度'=>2,'大穴進入度'=>1];
    $fromRole=renderMetrics($snapshot,$pub);
    checkMetrics($fromRole['race_metrics']===$expected && \DB::$rawReads===0,'1068 role-only published 3/2/1');
    $snapshot->common_json=$common;
    $fromCommon=renderMetrics($snapshot,$pub);
    checkMetrics($fromCommon['race_metrics']===$expected && str_contains($fromCommon['analysis_text'],'レース指標|波乱度: 3|下位進入度: 2|大穴進入度: 1'),'1068 common input, values and history text');
    $bad=clone $pub; $bad->snapshot_id+=1;
    checkMetrics(renderMetrics($snapshot,$bad)['race_metrics']===null,'Other snapshot publication');
    checkMetrics(renderMetrics($snapshot,$pub,1)['race_metrics']===null,'Wrong race requested');
    foreach (['snapshot_hash','score','source'] as $broken) {
        $bad=clone $pub;$ev=$stored;
        if ($broken==='snapshot_hash') $ev['race_metrics']['snapshot_hash']=str_repeat('a',64);
        if ($broken==='score') $ev['race_metrics']['values']['wave_level']=7;
        if ($broken==='source') $ev['race_metrics']['assessments']['wave_level']['source_refs']=['unavailable'];
        $bad->evidence=json_encode($ev,JSON_THROW_ON_ERROR);
        checkMetrics(renderMetrics($snapshot,$bad)['race_metrics']===null, 'Corrupt stored metric: '.$broken);
    }
    $shadow=clone $snapshot;
    $inner=$in; $inner['snapshot_hash']=$snapshot->snapshot_hash;
    $shadow->common_json=json_encode($inner,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    $shadow->snapshot_hash=hash('sha256',$shadow->common_json);
    checkMetrics(renderMetrics($shadow,$pub)['race_metrics']===null,'An embedded hash cannot override the verified SHA-256');
    $wrong=clone $snapshot;$wrong->release_version='unregistered';
    checkMetrics(renderMetrics($wrong,$pub)['race_metrics']===null && \DB::$rawReads===0,'Different release cannot read the first answer');

    $mislabelled=clone $snapshot;$mislabelled->release_version=BaganrikiPrompt::PROMPT_VERSION;
    checkMetrics(renderMetrics($mislabelled,$pub)['race_metrics']===null && \DB::$rawReads===0,'Archive with contradictory legacy release label');

    $premium='baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24';
    $na=['波乱度'=>null,'下位進入度'=>null,'大穴進入度'=>'対象外'];
    $unknown=['波乱度'=>null,'下位進入度'=>null,'大穴進入度'=>null];
    $nine=changedGeneration($snapshot,$in,$premium,9,9);
    $server=renderMetrics($nine,$pub);
    checkMetrics($server['race_metrics']===$na && \DB::$rawReads===0 && str_contains($server['analysis_text'],'波乱度: 未算出'),'Server-computed release ignores raw 5/4/3');
    $incomplete=changedGeneration($snapshot,$in,$premium,13,9);
    checkMetrics(renderMetrics($incomplete,$pub)['race_metrics']===$unknown && \DB::$rawReads===0,'An incomplete roster cannot certify an absent band');
    $legacy=changedGeneration($snapshot,$in,BaganrikiPrompt::PROMPT_VERSION,9,9);
    checkMetrics(renderMetrics($legacy,$pub)['race_metrics']===['波乱度'=>5,'下位進入度'=>4,'大穴進入度'=>'対象外'] && \DB::$rawReads===1,'Known raw-metric legacy format still works');
    $legacy=changedGeneration($snapshot,$in,BaganrikiPrompt::PROMPT_VERSION,13,9);
    checkMetrics(renderMetrics($legacy,$pub)['race_metrics']===['波乱度'=>5,'下位進入度'=>4,'大穴進入度'=>3],'Incomplete legacy roster does not create false N/A');
    unset($legacy->common_json,$legacy->input_json_1st,$legacy->input_json_2nd);
    checkMetrics(renderMetrics($legacy,$pub)['race_metrics']===['波乱度'=>5,'下位進入度'=>4,'大穴進入度'=>3],'Early legacy record without archived inputs still reads its first response');
    echo "PASS historical race metrics: original 1068 3/2/1 through common and role JSON, source/identity checks, R24 separation, known legacy format\n";
}
