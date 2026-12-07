<?php

use App\Http\Controllers\Api\BaganrikiCandidateSelection;
use App\Http\Controllers\Api\BaganrikiFrozenInput;
use App\Http\Controllers\Api\BaganrikiRaceMetrics;
use App\Http\Controllers\Api\BaganrikiResponse;
use App\Http\Controllers\Api\BaganrikiSourceEvidence;

/** 凍結入力の全馬を含み、指定馬に発走6分前の単複の根拠を付けた試験用の生回答を作る。 */
function bandTestReply(string $json): string
{
    $input = BaganrikiFrozenInput::decodeForInspection($json, $typeMap);
    $envelopeFields = [
        'schema_version', 'prompt_version', 'race_id', 'snapshot_hash', 'ai_role',
        'selection_enabled', 'mode', 'mode_status', 'allocation_mode', 'mode_policy_id',
        'target_count', 'role_cap', 'quota', 'role_quota', 'learning_stage',
    ];
    $reply = array_intersect_key($input, array_flip($envelopeFields));
    $ranks = ['A' => [], 'B' => [], 'D' => []];
    $publicCandidates = [];
    $materialCache = [];
    $horses = [];
    $scoreKeys = array_keys(BaganrikiCandidateSelection::scoreCaps());

    foreach ($input['runners'] as $runner) {
        $horseNo = $runner['horse_no'];
        $band = $runner['band'];
        $isTestHorse = in_array($horseNo, $input['ai_role'] === '1st' ? [4, 7, 8, 11] : [1, 2, 9, 12], true);
        $availableRefs = BaganrikiSourceEvidence::availableRefs($input, $horseNo);
        $familyReviews = [];
        $evidence = [];
        $missingMaterial = false;

        foreach (['ability', 'market', 'gap', 'win_place', 'similar_value'] as $family) {
            $sourceRefs = [];
            $evidenceIds = [];
            if ($isTestHorse && $family === 'win_place') {
                $sourceRefs = ["h{$horseNo}_win_odds_6", "h{$horseNo}_place_min_6"];
                if (!BaganrikiSourceEvidence::familyKnown($input, $horseNo, $family, $sourceRefs, $materialCache, true)) {
                    throw new RuntimeException('no usable own prices');
                }
                $status = 'SUPPORTED';
                $reason = '同時点の単複に差。';
                $evidenceIds = ["e{$horseNo}_wp"];
                $evidence[] = [
                    'evidence_id' => "e{$horseNo}_wp",
                    'family' => 'win_place',
                    'dependency_group' => "h{$horseNo}_quotes",
                    'source_refs' => $sourceRefs,
                    'facts' => array_map(static fn($ref) => [
                        'source_ref' => $ref,
                        'value' => $input['source_registry'][$ref]['value'],
                    ], $sourceRefs),
                    'observation' => '発走6分前の同馬の単複オッズ。',
                    'interpretation' => '単勝と複勝の開きから今回の検査候補とした。',
                ];
            } elseif (BaganrikiSourceEvidence::familyKnown($input, $horseNo, $family, $availableRefs, $materialCache, false)) {
                $status = 'NO_SUPPORT';
                $reason = '該当資料を確認し、支持根拠を採らない。';
                $sourceRefs = $availableRefs;
                // この系統の資料を確認できる限り、余分な引用を末尾から外す。
                for ($index = count($sourceRefs) - 1; $index >= 0; $index--) {
                    $remainingRefs = $sourceRefs;
                    array_splice($remainingRefs, $index, 1);
                    if (BaganrikiSourceEvidence::familyKnown($input, $horseNo, $family, $remainingRefs, $materialCache, false)) {
                        $sourceRefs = $remainingRefs;
                    }
                }
            } else {
                $status = 'DATA_MISSING';
                $reason = '比較資料が不足。';
                $missingMaterial = true;
            }
            $familyReviews[$family] = [
                'status' => $status,
                'source_refs' => $sourceRefs,
                'evidence_ids' => $evidenceIds,
                'reason' => $reason,
            ];
        }

        if ($isTestHorse) {
            $eligibility = 'ELIGIBLE';
            $tier = 'B';
            $ranks[$band][] = $horseNo;
        } else {
            $eligibility = $missingMaterial ? 'UNVERIFIED' : 'NO_EVIDENCE';
            $tier = $missingMaterial ? 'UNVERIFIED' : 'C';
        }
        $chosen = $isTestHorse && $input['selection_enabled'] && $input['role_quota'][$band] > 0;
        if ($chosen) {
            $publicCandidates[] = $horseNo;
        }

        $horses[] = [
            'horse_no' => $horseNo,
            'band' => $band,
            'tier' => $tier,
            'eligibility' => $eligibility,
            'family_review' => $familyReviews,
            'evidence' => $evidence,
            'counterevidence' => [],
            'scores' => array_fill_keys($scoreKeys, null),
            'score_evidence' => array_fill_keys($scoreKeys, ['source_refs' => [], 'reason' => '精査できる採点根拠が不足。']),
            'score_status' => 'partial',
            'total_score' => null,
            'observed_sum' => 0,
            'observed_cap' => 0,
            'rank_basis' => $isTestHorse ? 'EVIDENCE' : 'NOT_RANKED',
            'rank_reason' => '検査対象の馬別根拠を確認。',
            'public_candidate' => $chosen,
            'nonselect_reason' => $chosen ? null : [
                'code' => BaganrikiCandidateSelection::nonselectCode($input, $eligibility),
                'reason' => '採用条件外。',
            ],
            'explanation' => '検査対象の馬別根拠を確認。',
            'evidence_rank_evidence_ids' => $isTestHorse ? ["e{$horseNo}_wp"] : [],
            'evidence_rank_reason' => '検査対象の馬別根拠を確認。',
        ];
    }

    foreach ($ranks as &$bandRanks) sort($bandRanks, SORT_NUMERIC);
    unset($bandRanks);
    $publicCandidates = [];
    foreach ($ranks as $band => $bandRanks) {
        array_push($publicCandidates, ...array_slice($bandRanks, 0, $input['role_quota'][$band] ?? 0));
    }
    $reply += [
        'horses' => $horses,
        'band_ranks' => $ranks,
        'evidence_band_ranks' => $ranks,
        'selection_ranks' => $ranks,
        'public_candidates' => $publicCandidates,
        'shortfalls' => [],
        'validation_issues' => [],
    ];
    foreach ($ranks as $band => $eligibleHorses) {
        $quota = $input['role_quota'][$band] ?? 0;
        $eligibleCount = count($eligibleHorses);
        $reply['expected_reviews'][$band] = [
            'incumbent' => null,
            'challenger' => null,
            'decision' => $input['selection_enabled'] ? 'NO_BOUNDARY' : 'SELECTION_DISABLED',
        ];
        if ($quota > $eligibleCount) {
            $reply['shortfalls'][] = [
                'band' => $band,
                'requested' => $quota,
                'eligible' => $eligibleCount,
                'missing' => $quota - $eligibleCount,
                'reason' => '適格馬が枠に届かない。',
            ];
        }
    }
    if (BaganrikiRaceMetrics::enabled($input) && $input['ai_role'] === '1st') {
        $reply['race_metrics'] = array_fill_keys(BaganrikiRaceMetrics::KEYS, [
            'value' => null,
            'source_refs' => [],
            'reason' => '本試験では指標の根拠が不足。',
        ]);
    }

    $encoded = json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    return BaganrikiResponse::BEGIN . "\n" . $encoded . "\n" . BaganrikiResponse::END;
}
