<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MediumCourseSelectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * MediumCourseController
 *
 * 20261201 追加：medium（ミディアム）の公開候補を、アプリに返す。
 *
 * 【動き】
 *   ① ログイン中の人のコースを確かめる（見られないコースには返さない）
 *   ② 保存済み（t_horse_odds_finder_medium_selections）があれば、それを返す
 *   ③ 無ければ、凍結データ（発走6分前）から計算して保存し、返す（AI は使わない）
 *      凍結データがまだ無いレース（6分前より前など）は、何も保存せずに not_ready を返す
 *
 * 【決まり】
 *   ・保存したものを正とする（履歴の表は直近10走で入れ替わるので、後から計算し直さない）。
 *   ・cron では動かさない（アプリから最初に求められたときに計算する）。
 *   ・有効期限（course_expires_at）は、まだ見ていない（出し分けの最後の段で入れる）。
 *   ・user_id は今はアプリが送ってくる値をそのまま使う（ほかの API と同じ。販売前の API の鍵の件で一緒に直す）。
 */
class MediumCourseController extends Controller
{
    /**
     * medium の候補を見られるコース。
     *   20261201 豊田さん決定 A：medium の人だけ。premium・special の人には、今まで通り AI予想だけを見せる。
     */
    // private const COURSES_ALLOWED = ['medium', 'premium', 'special'];   // 旧（20261201 仮の形）
    private const COURSES_ALLOWED = ['medium'];

    /**
     * @param  Request $request  user_id, date（YYYY-MM-DD）, kaisuu, basho（場コード 2桁）, day, race
     * @return \Illuminate\Http\JsonResponse  success / message / data（race_id・target_count・status・selected・note）
     */
    public function getHorseOddsFinderMediumSelection(Request $request)
    {
        $userId = trim((string) $request->input('user_id', ''));
        $date   = trim((string) $request->input('date', ''));
        $kaisuu = trim((string) $request->input('kaisuu', ''));
        $basho  = trim((string) $request->input('basho', ''));
        $day    = trim((string) $request->input('day', ''));
        $race   = trim((string) $request->input('race', ''));

        if ($userId === ''
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || !preg_match('/^\d{1,2}$/', $kaisuu)
            || !preg_match('/^\d{2}$/', $basho)
            || !preg_match('/^\d{1,2}$/', $day)
            || !preg_match('/^\d{1,2}$/', $race)) {
            return response()->json(['success' => false, 'message' => 'invalid_parameter']);
        }

        // ① コースの確かめ（空欄は standard として扱う）
        $user = DB::table('t_horse_odds_finder_login_users')
            ->where('user_id', $userId)
            ->where('is_delete', 0)
            ->first(['course', 'is_admin']);
        if ($user === null) {
            return response()->json(['success' => false, 'message' => 'user_not_found']);
        }
        // $course = ($user->course === null || $user->course === '') ? 'standard' : (string) $user->course;   // 旧（20261203 まで）
        // @ANCHOR-20261203-COURSE-SPECIAL  premium の上のコースの名前を eternal から special に変えた（豊田さん 12/3）。
        //   決まった4つ以外の文字が入っていても困らないよう読み替える：昔の名前 eternal は special、空・知らない文字は standard。
        $rawCourse = (string) ($user->course ?? '');
        $course = in_array($rawCourse, ['standard', 'medium', 'premium', 'special'], true)
            ? $rawCourse
            : ($rawCourse === 'eternal' ? 'special' : 'standard');
        // 20261201 管理者で special の人（豊田さん・よっしーさん）も、管理メニューから medium の候補を見られる（豊田さん）
        $isSpecialAdmin = ($course === 'special' && (int) $user->is_admin === 1);
        if (!in_array($course, self::COURSES_ALLOWED, true) && !$isSpecialAdmin) {
            return response()->json(['success' => false, 'message' => 'course_not_allowed']);
        }

        $raceId      = str_replace('-', '', $date) . '-' . (int) $kaisuu . '-' . $basho . '-' . (int) $day . '-' . (int) $race;
        $ruleVersion = MediumCourseSelectionService::RULE_VERSION;

        // ② 保存済みがあれば、それを返す
        $saved = $this->findSaved($raceId, $ruleVersion);
        if ($saved !== null) {
            return response()->json(['success' => true, 'data' => json_decode((string) $saved->public_json, true), 'computed_at' => (string) $saved->computed_at]);
        }

        // ③ 凍結データから計算して保存する
        $result = MediumCourseSelectionService::selectForRace($raceId);
        $snapshotId = $result['material']['snapshot_id'] ?? null;
        if ($snapshotId === null) {
            // 凍結データがまだ無い（6分前より前など）。何も保存しない
            return response()->json(['success' => false, 'message' => 'not_ready']);
        }

        $flags = JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        DB::table('t_horse_odds_finder_medium_selections')->insertOrIgnore([
            'race_id'       => $raceId,
            'snapshot_id'   => $snapshotId,
            'rule_version'  => $ruleVersion,
            'status'        => (string) $result['public']['status'],
            'target_count'  => $result['public']['target_count'],
            'public_json'   => json_encode($result['public'], $flags),
            'trace_json'    => json_encode($result['trace'], $flags),
            'material_json' => json_encode($result['material'], $flags),
            'computed_at'   => date('Y-m-d H:i:s'),
        ]);

        // 同時に求められて、先にほかの求めが保存した場合もあるので、保存されているものを読み直して返す
        $saved = $this->findSaved($raceId, $ruleVersion);
        if ($saved === null) {
            return response()->json(['success' => false, 'message' => 'save_failed']);
        }
        return response()->json(['success' => true, 'data' => json_decode((string) $saved->public_json, true), 'computed_at' => (string) $saved->computed_at]);
    }

    /** 保存済みの1行（そのレースの、いちばん古い凍結データのもの）。無ければ null。 */
    private function findSaved(string $raceId, string $ruleVersion): ?object
    {
        return DB::table('t_horse_odds_finder_medium_selections')
            ->where('race_id', $raceId)
            ->where('rule_version', $ruleVersion)
            ->orderBy('snapshot_id')
            ->first(['public_json', 'computed_at']);
    }
}
