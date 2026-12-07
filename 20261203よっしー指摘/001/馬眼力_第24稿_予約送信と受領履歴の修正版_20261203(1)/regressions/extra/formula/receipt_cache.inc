function metricsForCurrentView(bool $dailyFirst): array {
    $detail = static fn() => checkRead('W1',[1,2,7])['second'];
    $daily = static fn() => (new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(
        new \Illuminate\Http\Request())['data'][0]['second'];
    $views = $dailyFirst ? [$daily(),$detail()] : [$detail(),$daily()];
    foreach ($views as $one) {
        if (($one['prediction']['published_candidate_nos'] ?? null) !== [1,2,7]) { throw new RuntimeException('Missing original candidates'); }
    }
    return array_map(static fn($one)=>$one['race_metrics']['波乱度']??null, $views);
}

$pub = DB::$data['baganriki_publications'][0];
$pub->published_at = '9:53:00.000000';
$firstMetric->received_at = '2099-11-28 09:52:00.000000';
$fixMetric->received_at = '2099-11-28 09:52:30.000000';
$plain = clone $firstMetric;
$plain->raw_response = "<<<BAGANRIKI_V041_R8_BEGIN>>>\n{}\n<<<BAGANRIKI_V041_R8_END>>>";
$plain->response_hash = hash('sha256',$plain->raw_response);
foreach ([
    'original_receipt_conflicts'=>[$firstMetric,$firstMetric,'2099-11-28 09:53:00.000001','1st',true],
    'correction_receipt_conflicts'=>[$plain,$fixMetric,'2099-11-28 09:53:00.000001','1st',true],
    'matching_original'=>[$firstMetric,$firstMetric,$firstMetric->received_at,'1st',true],
    'matching_correction'=>[$plain,$fixMetric,$fixMetric->received_at,'1st',true],
    'unrelated_peer'=>[$firstMetric,$firstMetric,'2099-11-28 09:53:00.000001','2nd',true],
    'different_response_hash'=>[$firstMetric,$firstMetric,'2099-11-28 09:53:00.000001','1st',false],
] as $label=>[$initial,$attempt,$observed,$role,$sameHash]) {
    DB::$data['baganriki_ai_attempts'] = [$initial,$fixMetric];
    DB::$data['baganriki_audit_events'] = [];
    Cache::$values=[];
    $before=metricsForCurrentView(false);
    if (Cache::$values === []) { throw new RuntimeException('Original read did not populate the normal cache'); }
    $event = (object)['snapshot_id'=>3,'race_id'=>$metricSnap->race_id, 'kind'=>'QUEUE_RECEIVED', 'related_id'=>$role.'#'.$attempt->attempt_no,
        'diagnostics'=>json_encode(['role'=>$role,'attempt_no'=>$attempt->attempt_no,'complete'=>true,
                                     'response_hash'=>$sameHash?$attempt->response_hash:str_repeat('a',64)]),
        'happened_at'=>$observed];
    DB::$data['baganriki_audit_events'] = [$event];
    $warm = metricsForCurrentView(true);
    Cache::$values=[];
    $fresh = metricsForCurrentView(false);
    echo json_encode(['case'=>$label,'before'=>$before,'warm'=>$warm,'fresh'=>$fresh,'published'=>[1,2,7]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR), PHP_EOL;
}
}
