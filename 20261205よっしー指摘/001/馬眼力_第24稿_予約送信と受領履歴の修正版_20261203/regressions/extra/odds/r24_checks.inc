putenv('BAGANRIKI_PREDICTION_EXPECTED=1');
$cases = require getenv('ODDS_NUMERIC_CASES');
foreach ($cases as $label => [$token,$price,$code]) {
    foreach ($code === null ? [true] : [true,false] as $hasLater) {
        $first = changedBatch(batch(6,'numeric',3),'first',[1=>['fuku_min'=>'TOKEN_SLOT']]);
        $first->raw_payload = str_replace('"TOKEN_SLOT"',$token,$first->raw_payload);
        $first->payload_hash = hash('sha256',$first->raw_payload);
        $next = changedBatch(batch(6,'numeric',8),'later',[1=>['fuku_min'=>'1.2']]);
        DB::$data['baganriki_acquisition_batches'] = $hasLater ? [batch(12,'numeric',2),$first,$next] : [batch(12,'numeric',2),$first];
        DB::$data['baganriki_audit_events'] = [];
        $g=AiController::gatherPredictionContext('2026-11-28',5,'05',7,1,['input_freeze_us'=>$anchor-300_000_000]);
        $id=$hasLater ? ($code===null ? 'first':'later') : null;
        if (!$g['ok'] || ($g['ctx']['audit'][6]['batch_id'] ?? null)!==$id ||
            array_column($g['acquisition_rejections'],'code')!==($code===null ? [] : [$code]) ||
            array_column($g['acquisition_rejections'],'batch_id')!==($code===null ? [] : ['first'])) {
            throw new RuntimeException("R24 $label wrong batch/rejection");
        }
        foreach (['1st','2nd'] as $role) {
            $b=BaganrikiPrompt::buildInput($g['ctx'],$role);
            if ($b['ok']!==$hasLater) throw new RuntimeException("R24 $label $role build state");
            if (!$hasLater) continue;
            $d=\App\Http\Controllers\Api\BaganrikiJson::decode(BaganrikiPrompt::canonical($b['input']));
            $path=\App\Http\Controllers\Api\BaganrikiJson::pathKey(['source_registry','h1_place_min_6','value']);
            if (($d['map']['num'][$path]['decimal'] ?? null)!==$price || isset($d['value']['source_registry']['h1_place_min_6'])!==($price!==null)) {
                throw new RuntimeException("R24 $label $role value or type");
            }
        }
        echo "PASS R24 $label ".($hasLater ? 'with reserve' : 'without reserve')."\n";
    }
}
}
