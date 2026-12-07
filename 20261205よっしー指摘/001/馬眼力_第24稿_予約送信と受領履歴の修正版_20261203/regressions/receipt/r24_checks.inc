putenv('BAGANRIKI_PREDICTION_EXPECTED=1');
function compareR24(string $label, array $candidates, ?string $chosen, array $prices, ?string $code = null): void {
    global $anchor;
    DB::$data['baganriki_acquisition_batches'] = array_merge([batch(12,'numeric',2)],$candidates);
    DB::$data['baganriki_audit_events'] = [];
    $g = AiController::gatherPredictionContext('2026-11-28',5,'05',7,1,['input_freeze_us'=>$anchor-300_000_000]);
    if (!$g['ok'] || ($g['ctx']['audit'][6]['batch_id'] ?? null) !== $chosen) throw new RuntimeException($label.' '.json_encode($g));
    if ($code && !in_array($code,array_column($g['acquisition_rejections'],'code'),true)) throw new RuntimeException($label.' rejection');
    foreach (['1st','2nd'] as $role) {
        $built = BaganrikiPrompt::buildInput($g['ctx'],$role);
        if ($built['ok'] !== ($chosen !== null)) throw new RuntimeException("$label $role build");
        if (!$built['ok']) continue;
        $wire = \App\Http\Controllers\Api\BaganrikiJson::decode(BaganrikiPrompt::canonical($built['input']));
        if (!$wire['ok']) throw new RuntimeException("$label $role JSON");
        foreach ($prices as $field => $expected) {
            $ref = 'h1_'.$field.'_6';
            $path = \App\Http\Controllers\Api\BaganrikiJson::pathKey(['source_registry',$ref,'value']);
            $number = $wire['map']['num'][$path]['decimal'] ?? null;
            if ($number !== $expected || isset($wire['value']['source_registry'][$ref]) !== ($expected !== null)) {
                throw new RuntimeException("$label $role $field wrong quote or type");
            }
        }
    }
    echo "PASS R24 $label\n";
}
$next = changedBatch(batch(6,'numeric',8),'later',[1=>['tan'=>'3.4']]);
$first = changedBatch(batch(6,'numeric',3),'first',[1=>['tan'=>'02.10', 'fuku_min'=>'1.3000000000000001','fuku_max'=>'2.5000000000000000001']]);
$prices = ['win_odds'=>'2.1','place_min'=>'1.3000000000000001','place_max'=>'2.5000000000000000001'];
foreach (['valid'=>'ADOPTED','old-null'=>null,'old-absent'=>null] as $label=>$state) {
    $r = clone $first;
    if ($label !== 'old-absent') $r->validation_result = $state;
    compareR24($label,[$r,$next],'first',$prices);
}
foreach ([1,0] as $commit) {
    $r = clone $first;
    $r->validation_result = 'REJECTED'; $r->committed = $commit;
    compareR24('rejected commit='.$commit,[$r,$next],'later',['win_odds'=>'3.4'],'ACQUISITION_REJECTED');
    compareR24('rejected only commit='.$commit,[$r],null,[],'ACQUISITION_REJECTED');
}
$lowWin = changedBatch($first,'subunit',[1=>['tan'=>'0.9999999999999999999']]);
compareR24('exact floor',[$lowWin,$next],'later',['win_odds'=>'3.4']);
$bounds = changedBatch($first,'inverted',[1=>['fuku_min'=>'1.700000000000000002','fuku_max'=>'1.700000000000000001']]);
compareR24('inverted close bounds',[$bounds,$next],'inverted',['win_odds'=>'2.1','place_min'=>null,'place_max'=>null]);
$excess = changedBatch($first,'excess',[1=>['tan'=>'2.'.str_repeat('1',128)]]);
compareR24('unrepresentable candidate',[$excess,$next],'later',['win_odds'=>'3.4'],'ODDS_PRECISION_EXCEEDED');
foreach ([str_repeat('7',129), '2.'.str_repeat('1',129), '2.'.str_repeat('1',128), '0.'.str_repeat('0',128).'1'] as $i=>$bad) {
    $row = changedBatch($first,'bad',[1=>['fuku_min'=>$bad]]);
    compareR24('place normalization overflow '.$i,[$row,$next],'later',['win_odds'=>'3.4'],'ODDS_PRECISION_EXCEEDED');
}
$equivalent = changedBatch($first,'padded',[1=>['fuku_min'=>str_repeat('0',220).'1.30'.str_repeat('0',240)]]);
compareR24('extended padding',[$equivalent,$next],'padded',array_replace($prices,['place_min'=>'1.3']));
$below = changedBatch($first,'subunit-place',[1=>['fuku_min'=>str_repeat('0',190).'.90'.str_repeat('0',180)]]);
compareR24('padded subunit place',[$below,$next],'subunit-place',['win_odds'=>'2.1','place_min'=>null]);
foreach ([null,'','---','取消','除外',false,'0.000'] as $i=>$missing) {
    $row = changedBatch($first,'unavailable',[1=>['fuku_min'=>$missing]]);
    compareR24('missing or marker '.$i,[$row,$next],'unavailable',['win_odds'=>'2.1','place_min'=>null]);
}

}
