<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use DB;
use App\Constants\Constants;
use App\Services\AnthropicService;
use App\Services\LineService;

class AdminController extends Controller
{

    // @ANCHOR-20261201-MEMBER-NUMBER  会員番号の発行・パスワードを戻す・発行した会員番号の一覧（豊田さん 12/1 決定）
    //   よっしーさんがスマホの管理メニューから使う。ほかの管理用 API と違い、管理者の user_id とパスワードをサーバで確かめる
    //   （ログインなしで誰でも会員番号を作れないようにするため）。

    /**
     * 管理者の user_id とパスワードを確かめる。正しければ null、違えばそのまま返す応答を返す。
     */
    private function memberAdminCheck(Request $request): ?\Illuminate\Http\JsonResponse
    {
        $adminUserId   = trim((string) $request->input('admin_user_id', ''));
        $adminPassword = trim((string) $request->input('admin_password', ''));
        if ($adminUserId === '' || $adminPassword === '') {
            return response()->json(['success' => false, 'message' => 'admin_required'], 400);
        }
        $admin = DB::table('t_horse_odds_finder_login_users')
            ->where('user_id', $adminUserId)
            ->where('is_delete', 0)
            ->where('is_admin', 1)
            ->first();
        if (!$admin || !Hash::check($adminPassword, $admin->password)) {
            return response()->json(['success' => false, 'message' => 'admin_wrong_password'], 401);
        }
        return null;
    }

    /**
     * 会員番号を発行する（メールアドレスを持たない人用）
     *
     * 8桁のランダムな数字（今ある user_id と重ならないもの）を作り、初期パスワード「0000」で登録する。
     * メール確認は要らないので is_verified=1。発行の日時を initial_password_issued_at に入れる（7日で 0000 は使えなくなる）。
     *
     * @param  Request $request  admin_user_id, admin_password
     * @return \Illuminate\Http\JsonResponse  { success, user_id, expires_at }
     */
    public function issueMemberNumber(Request $request)
    {
        if ($ng = $this->memberAdminCheck($request)) { return $ng; }

        for ($try = 0; $try < 20; $try++) {
            $memberNumber = (string) random_int(10000000, 99999999);
            if (DB::table('t_horse_odds_finder_login_users')->where('user_id', $memberNumber)->exists()) {
                continue;
            }
            $now = now();
            DB::table('t_horse_odds_finder_login_users')->insert([
                'user_id'                    => $memberNumber,
                'email'                      => null,
                'password'                   => Hash::make(AuthController::INITIAL_PASSWORD),
                'is_delete'                  => 0,
                'is_verified'                => 1,
                'is_admin'                   => 0,
                'verify_token'               => null,
                'token_expires_at'           => null,
                'initial_password_issued_at' => $now,
            ]);
            return response()->json([
                'success'    => true,
                'user_id'    => $memberNumber,
                'expires_at' => $now->copy()->addDays(AuthController::INITIAL_PASSWORD_DAYS)->format('Y-m-d H:i'),
            ]);
        }
        return response()->json(['success' => false, 'message' => 'issue_failed'], 500);
    }

    /**
     * パスワードを「0000」に戻す（パスワードを忘れた人用）
     *
     * 管理者のパスワードは戻せない（管理者の乗っ取りを防ぐため）。戻した日時から、また7日使える。
     *
     * @param  Request $request  admin_user_id, admin_password, user_id
     * @return \Illuminate\Http\JsonResponse  { success, user_id, expires_at }
     */
    public function resetMemberPassword(Request $request)
    {
        if ($ng = $this->memberAdminCheck($request)) { return $ng; }

        $userId = trim((string) $request->input('user_id', ''));
        $user = DB::table('t_horse_odds_finder_login_users')
            ->where('user_id', $userId)
            ->where('is_delete', 0)
            ->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'not_found'], 404);
        }
        if ((int) $user->is_admin === 1) {
            return response()->json(['success' => false, 'message' => 'admin_cannot_reset'], 403);
        }

        $now = now();
        DB::table('t_horse_odds_finder_login_users')
            ->where('id', $user->id)
            ->update([
                'password'                    => Hash::make(AuthController::INITIAL_PASSWORD),
                'initial_password_issued_at'  => $now,
                'password_reset_requested_at' => null,   // @ANCHOR-20261201-PASSWORD-RESET  お願いは片付いた（赤い印を消す）
            ]);
        return response()->json([
            'success'    => true,
            'user_id'    => $user->user_id,
            'expires_at' => $now->copy()->addDays(AuthController::INITIAL_PASSWORD_DAYS)->format('Y-m-d H:i'),
        ]);
    }

    /**
     * パスワードを戻してほしいというお願いの件数（管理者の画面の赤い印に使う）
     * @ANCHOR-20261201-PASSWORD-RESET  件数だけを返す（どの会員かは返さない）ので、管理者の確かめはしない
     *
     * @return \Illuminate\Http\JsonResponse  { count }
     */
    public function getPasswordResetRequestCount()
    {
        $count = DB::table('t_horse_odds_finder_login_users')
            ->where('is_delete', 0)
            ->whereNotNull('password_reset_requested_at')
            ->count();
        return response()->json(['count' => $count]);
    }

    /**
     * @ANCHOR-20261204-PENDING-COURSE-BADGE  期限の入っていない「メールで自分で登録した人」の件数（管理者の画面の赤い印に使う。豊田さん 12/4）
     *   数えるのは：有効（is_delete=0）・メール認証済み・メールアドレスあり・コースの期限が空・special（昔の eternal）以外。
     *   メール認証まで済んだ人だけなので、使い捨てのいたずらは数えにくい。無効にするか期限を入れれば数えなくなる。
     *   件数だけを返す（どの会員かは返さない）ので、管理者の確かめはしない（getPasswordResetRequestCount と同じ）
     *
     * @return \Illuminate\Http\JsonResponse  { count }
     */
    public function getPendingCourseUserCount()
    {
        $count = DB::table('t_horse_odds_finder_login_users')
            ->where('is_delete', 0)
            ->where('is_verified', 1)
            ->whereNotNull('email')->where('email', '<>', '')
            ->whereNull('course_expires_at')
            ->where(function ($q) { $q->whereNull('course')->orWhereNotIn('course', ['special', 'eternal']); })
            ->count();
        return response()->json(['count' => $count]);
    }

    /**
     * 発行した会員番号（メールアドレスの無い会員）の一覧
     *
     * status は initial（0000 のまま・期限内）／expired（0000 のまま・期限切れ）／changed（自分のパスワードに変更済み）。
     *
     * @param  Request $request  admin_user_id, admin_password
     * @return \Illuminate\Http\JsonResponse  { success, data: [{user_id, issued_at, expires_at, status}] }
     */
    public function getMemberNumbers(Request $request)
    {
        if ($ng = $this->memberAdminCheck($request)) { return $ng; }

        $rows = DB::table('t_horse_odds_finder_login_users')
            // ->where('is_delete', 0)   // 旧（〜12/3）：無効にした会員番号は出さなかった
            // @ANCHOR-20261203-MEMBER-SHOW-DELETED  無効にした会員番号も出す（画面で「無効」と出して暗くする。豊田さん 12/3）。無効の人は下に並べる
            ->where(function ($q) { $q->whereNull('email')->orWhere('email', ''); })
            ->orderBy('is_delete')
            // ->orderByDesc('id')
            // ->get(['user_id', 'password', 'initial_password_issued_at']);   // 旧（20261201 午前）
            // @ANCHOR-20261201-PASSWORD-RESET  「戻してほしい」のお願いがある会員を先に並べる
            ->orderByRaw('password_reset_requested_at IS NULL')
            ->orderByDesc('id')
            // ->get(['user_id', 'password', 'initial_password_issued_at', 'password_reset_requested_at']);   // 旧（〜12/3）
            ->get(['user_id', 'password', 'initial_password_issued_at', 'password_reset_requested_at', 'is_delete']);

        $data = [];
        foreach ($rows as $r) {
            $isInitial = Hash::check(AuthController::INITIAL_PASSWORD, (string) $r->password);
            $issuedAt  = $r->initial_password_issued_at;
            $data[] = [
                'user_id'    => (string) $r->user_id,
                'issued_at'  => $issuedAt ? \Carbon\Carbon::parse((string) $issuedAt)->format('Y-m-d H:i') : null,
                'expires_at' => $issuedAt ? \Carbon\Carbon::parse((string) $issuedAt)->addDays(AuthController::INITIAL_PASSWORD_DAYS)->format('Y-m-d H:i') : null,
                'status'     => !$isInitial ? 'changed' : (AuthController::initialPasswordExpired($r) ? 'expired' : 'initial'),
                // @ANCHOR-20261201-PASSWORD-RESET  パスワードを戻してほしいというお願いの日時（無ければ null）
                'reset_requested_at' => $r->password_reset_requested_at
                    ? \Carbon\Carbon::parse((string) $r->password_reset_requested_at)->format('Y-m-d H:i') : null,
                // @ANCHOR-20261203-MEMBER-SHOW-DELETED  無効にした会員番号か
                'is_delete'  => (int) $r->is_delete === 1,
            ];
        }
        return response()->json(['success' => true, 'data' => $data]);
    }



    /**
     * ログインユーザー一覧を取得する（管理画面用）
     *
     * id・user_id・is_admin・is_delete のみを返す（パスワードなどの機密情報は除外）。
     *
     * @return \Illuminate\Http\JsonResponse  { data: [...] }
     */
    /**
     * @ANCHOR-20261214-OWN-USER-ONLY  自分の分だけ返す（アプリを開いたときに、自分のコース・管理者かどうかを知るため）。
     *   今までは、全員が利用者の一覧（getHorseOddsFinderLoginUsers）を丸ごと読んでいた。一覧は管理者だけが読む形に変えていく。
     *   返す形は一覧と同じ（data が配列）。見つからないときは空の配列。
     *
     * @param  Request $request  user_id
     */
    public function getMyLoginUser(Request $request)
    {
        $userId = trim((string) $request->input('user_id', ''));
        if ($userId === '') {
            return response()->json(['data' => []]);
        }
        $result = DB::table('t_horse_odds_finder_login_users')->select('id', 'user_id', 'is_admin', 'is_delete', 'course', 'course_expires_at')
            ->where('user_id', $userId)->limit(1)->get();
        return response()->json(['data' => $result]);
    }

    /**
     * @ANCHOR-20261214-OWN-USER-ONLY  利用者の一覧（管理者の user_id とパスワードを確かめてから返す）。中身は getHorseOddsFinderLoginUsers と同じ。
     *
     * @param  Request $request  admin_user_id, admin_password
     */
    public function getHorseOddsFinderLoginUsersForAdmin(Request $request)
    {
        $denied = $this->memberAdminCheck($request);
        if ($denied !== null) { return $denied; }
        return $this->getHorseOddsFinderLoginUsers();
    }

    /**
     * @ANCHOR-20261214-OWN-USER-ONLY  プッシュ通知の登録の一覧（管理者の user_id とパスワードを確かめてから返す）。中身は getHorseOddsFinderPushSubscriptions と同じ。
     *
     * @param  Request $request  admin_user_id, admin_password
     */
    public function getHorseOddsFinderPushSubscriptionsForAdmin(Request $request)
    {
        $denied = $this->memberAdminCheck($request);
        if ($denied !== null) { return $denied; }
        return $this->getHorseOddsFinderPushSubscriptions();
    }

    public function getHorseOddsFinderLoginUsers()
    {
        $result = DB::table('t_horse_odds_finder_login_users')->select('id', 'user_id', 'is_admin', 'is_delete', 'course', 'course_expires_at')->get();   // 20261201 course（コース）と course_expires_at（有効期限）も返す
        return response()->json(['data' => $result]);
    }

    
    /**
     * ユーザーの管理者権限を変更する（管理画面用）
     *
     * @param  Request $request  id, is_admin（0=一般 / 1=管理者）
     * @return void
     */
    public function changeAdmin(Request $request)
    {
        // @ANCHOR-20261201-ADMIN-GUARD  管理者の user_id とパスワードをサーバで確かめる（豊田さん 12/1）
        //   これが無いと、登録しただけの人がアプリを通さずに直接送って、自分を管理者・special にできてしまうため
        if ($error = $this->memberAdminCheck($request)) {
            return $error;
        }

        $id      = $request->input('id');
        $isAdmin = $request->input('is_admin');

        DB::table('t_horse_odds_finder_login_users')->where('id', $id)->update(['is_admin' => $isAdmin]);

        // 20261201 空の返事だとアプリ側が「予期せぬエラー」を出すため、成功を返す
        return response()->json(['result' => 'ok']);
    }

    
    /**
     * ユーザーの削除フラグを変更する（管理画面用）
     *
     * is_delete=1 にしてもレコードは残る（論理削除）。
     * サインイン時は is_delete=0 の場合のみ認証を通す。
     *
     * @param  Request $request  id, is_delete（0=有効 / 1=削除済み）
     * @return void
     */
    public function changeDelete(Request $request)
    {
        // @ANCHOR-20261201-ADMIN-GUARD  管理者の user_id とパスワードをサーバで確かめる（豊田さん 12/1）
        //   これが無いと、登録しただけの人がアプリを通さずに直接送って、自分を管理者・special にできてしまうため
        if ($error = $this->memberAdminCheck($request)) {
            return $error;
        }

        $id       = $request->input('id');
        $isDelete = $request->input('is_delete');
        
        DB::table('t_horse_odds_finder_login_users')->where('id', $id)->update(['is_delete' => $isDelete]);

        // 20261201 空の返事だとアプリ側が「予期せぬエラー」を出すため、成功を返す
        return response()->json(['result' => 'ok']);
    }


    /**
     * @ANCHOR-20261201-COURSE-CHANGE  ユーザーのコース（3分け）を変更する（管理画面用・利用者リスト）
     *
     * course は standard / medium / premium / special のどれか。それ以外は変えずに success=false を返す。
     * special（20261201 豊田さん）：premium と同じものが見られ、期限に関係なくずっと見られる（豊田さん・よっしーさん・2人が認めた人）。
     *   朝に足した is_lifetime_premium の列は、この special に置き換えたので使わない。
     * 有効期限（20261201 豊田さん）：course_expires_at に日付（YYYY-MM-DD）を渡すと、その日の 23:59:59 まで見られる期限にする。
     *   空を渡すと期限なし（＝まだ払っていない）にする。special のときは期限に関係なく見られるので、期限の列は触らない。
     *   形がおかしい日付は、何も変えずに success=false を返す。画面の出し分けはまだしない。
     *
     * @param  Request $request  id, course, course_expires_at（YYYY-MM-DD または空）
     * @return \Illuminate\Http\JsonResponse  success / message
     */
    public function changeCourse(Request $request)
    {
        // @ANCHOR-20261201-ADMIN-GUARD  管理者の user_id とパスワードをサーバで確かめる（豊田さん 12/1）
        //   これが無いと、登録しただけの人がアプリを通さずに直接送って、自分を管理者・special にできてしまうため
        if ($error = $this->memberAdminCheck($request)) {
            return $error;
        }

        $id     = (int) $request->input('id');
        $course = (string) $request->input('course');

        // @ANCHOR-20261203-COURSE-SPECIAL  premium の上のコースの名前を eternal から special に変えた（豊田さん 12/3）。新しく入れられるのはこの4つだけ
        if (!in_array($course, ['standard', 'medium', 'premium', 'special'], true)) {
            return response()->json(['success' => false, 'message' => 'invalid_course']);
        }

        $exists = DB::table('t_horse_odds_finder_login_users')->where('id', $id)->exists();
        if (!$exists) {
            return response()->json(['success' => false, 'message' => 'not_found']);
        }

        $update = ['course' => $course];

        if ($course !== 'special') {
            $expiresDate = trim((string) $request->input('course_expires_at', ''));
            if ($expiresDate === '') {
                $update['course_expires_at'] = null;
            } else {
                $date = \DateTime::createFromFormat('Y-m-d', $expiresDate);
                if ($date === false || $date->format('Y-m-d') !== $expiresDate) {
                    return response()->json(['success' => false, 'message' => 'invalid_expires_at']);
                }
                $update['course_expires_at'] = $expiresDate . ' 23:59:59';
            }
        }

        DB::table('t_horse_odds_finder_login_users')->where('id', $id)->update($update);

        $courseExpiresAt = DB::table('t_horse_odds_finder_login_users')->where('id', $id)->value('course_expires_at');

        return response()->json(['success' => true, 'course' => $course, 'course_expires_at' => $courseExpiresAt]);
    }



    /**
     * プッシュ通知サブスクリプション一覧を取得する（管理画面用）
     *
     * id・user_id・is_delete のみを返す。
     *
     * @return \Illuminate\Http\JsonResponse  { data: [...] }
     */
    public function getHorseOddsFinderPushSubscriptions()
    {
        $result = DB::table('t_horse_odds_finder_push_subscriptions')->select('id', 'user_id', 'is_delete')->get();
        return response()->json(['data' => $result]);
    }

    
    /**
     * プッシュ通知サブスクリプションの削除フラグを変更する（管理画面用）
     *
     * is_delete=1 にすることでそのユーザーへのプッシュ通知を停止する（論理削除）。
     *
     * @param  Request $request  id, is_delete（0=有効 / 1=停止）
     * @return void
     */
    public function changePushNotifierUserDelete(Request $request)
    {
        // @ANCHOR-20261201-ADMIN-GUARD  管理者の user_id とパスワードをサーバで確かめる（豊田さん 12/1）
        //   これが無いと、登録しただけの人がアプリを通さずに直接送って、自分を管理者・special にできてしまうため
        if ($error = $this->memberAdminCheck($request)) {
            return $error;
        }

        $id       = $request->input('id');
        $isDelete = $request->input('is_delete');
        
        DB::table('t_horse_odds_finder_push_subscriptions')->where('id', $id)->update(['is_delete' => $isDelete]);

        // 20261201 空の返事だとアプリ側が「予期せぬエラー」を出すため、成功を返す
        return response()->json(['result' => 'ok']);
    }


    /**
     * 各テーブルの日付別レコード件数を取得する（データ投入状況確認用）
     *
     * ─────────────────────────────────────────────────────────────
     * 【このAPIの目的】
     *   バッチ処理でデータが正しく投入されているかを日付単位で確認する。
     *   各テーブルの件数が揃っているかを一覧で確認できる。
     *
     * 【レスポンスの各フィールド】
     *   summary_count                    → t_horse_odds_finder_summary のレコード数
     *   history_count                    → t_horse_odds_finder_race_result_history の総レコード数
     *   history_popularity_rank_count    → popularity_rank が入っているレコード数
     *   history_finishing_position_count → finishing_position が入っているレコード数
     *   payout_count                     → t_horse_odds_finder_race_result_payout のレコード数
     *   ratio_count                      → t_horse_odds_finder_races_popularity_ratio のレコード数
     *
     * history と history_popularity_rank_count・history_finishing_position_count の
     * 差分が大きい場合はデータ投入が途中で止まっている可能性がある。
     * ─────────────────────────────────────────────────────────────
     *
     * @return \Illuminate\Http\JsonResponse  { data: [...] }
     */
    public function getHorseOddsFinderSummaryTableCount()
    {
        $sql = " select date, count(date) as count from t_horse_odds_finder_race_result_history group by date; ";
        $history = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $history[$v->date] = $v->count;
        }
        
        $sql = " select date, count(date) as count from t_horse_odds_finder_race_result_history where popularity_rank is not null group by date; ";
        $history_popularity_rank = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $history_popularity_rank[$v->date] = $v->count;
        }

        $sql = " select date, count(date) as count from t_horse_odds_finder_race_result_history where finishing_position is not null group by date; ";
        $history_finishing_position = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $history_finishing_position[$v->date] = $v->count;
        }
        
        $sql = " select date, count(date) as count from t_horse_odds_finder_race_result_payout group by date; ";
        $payout = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $payout[$v->date] = $v->count;
        }
        
        $sql = " select date, count(date) as count from t_horse_odds_finder_races_popularity_ratio group by date; ";
        $ratio = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $ratio[$v->date] = $v->count;
        }
        
        $sql = " select date, count(date) as count from t_horse_odds_finder_summary group by date; ";
        $summary = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $summary[$v->date] = $v->count;
        }

        $sql = " select date, count(date) as count from t_horse_odds_finder_popularity_rank_median group by date; ";
        $median = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $median[$v->date] = $v->count;
        }
        
        $sql = " select date, count(date) as count from t_horse_odds_finder_race_results group by date; ";
        $race_results = [];
        $result = DB::select($sql);
        foreach($result as $v){
            $race_results[$v->date] = $v->count;
        }
        
        //------------

        foreach($history as $date=>$count){
            $response[] = [
                "date" => $date,
                "summary_count" => (isset($summary[$date])) ? $summary[$date] : 0,
                "history_count" => $count,
                "history_popularity_rank_count" => (isset($history_popularity_rank[$date])) ? $history_popularity_rank[$date] : 0,
                "history_finishing_position_count" => (isset($history_finishing_position[$date])) ? $history_finishing_position[$date] : 0,
                "payout_count" => (isset($payout[$date])) ? $payout[$date] : 0,
                "ratio_count" => (isset($ratio[$date])) ? $ratio[$date] : 0,
                
                "median_count" => (isset($median[$date])) ? $median[$date] : 0,
                "race_results_count" => (isset($race_results[$date])) ? $race_results[$date] : 0
            ];
        }
        
        return response()->json(['data' => $response]);
    }

    


    /**
     * getHorseOddsFinderPushSendLogsDevelopperNews
     *
     * 【概要】
     *   t_horse_odds_finder_push_send_logs から developer 向け通知ログを取得し、
     *   コマンド種別（kind）ごとにグルーピングして返す。
     *   各レコードには、あらかじめ定義した想定実行時刻（kind_time）との差分秒数
     *   （diff_seconds）を付与する。プラスなら遅延、マイナスなら早着。
     *
     * 【kind_time について】
     *   各コマンドが "本来何時に動くべきか" を "H:i" 形式で定義したマップ。
     *   セパレータ（A〜G）は時間帯の区切りを示すだけで、値は空文字のため
     *   diff_seconds は null になる。
     *
     * 【レスポンス形式】
     *   {
     *     "data": {
     *       "CommandName": [
     *         { "kind": "...", "sent_at": "HH:ii:ss", "diff_seconds": 秒数|null },
     *         ...
     *       ],
     *       ...
     *     }
     *   }
     */
    public function getHorseOddsFinderPushSendLogsDeveloperNews()
    {
        $ary = [];

        // 各コマンドの想定実行時刻（"H:i" 形式）
        // A〜G はグループのセパレータで、diff_seconds は null になる
        $kind_time = [
            'DeleteKeibaTableRecords'             => '5:50',
            'A'                                  => '',       // ── セパレータ ──
            'ImportKeibaSchedule'                => '6:00',
            'SummaryRacesPopularityRatio'        => '6:10',
            'SummaryCalculateHorseScore'          => '6:20',
            'SummaryCalculateJockeyScore'         => '6:30',
            'SummaryMakeBaganrikiBrain'           => '6:40',   // @ANCHOR-20261214-CRON-TIME  0:00 → 6:40（夜から朝へ）
            'MakeRaceReplayList'                  => '6:50',   // @ANCHOR-20261214-CRON-TIME  0:20 → 6:50（夜から朝へ）
            'B'                                  => '',       // ── セパレータ ──
            'ImportKeibaBaseOdds'                => '7:00',
            'DeleteUnverifiedAccounts'            => '7:10',   // @ANCHOR-20261214-CRON-TIME  0:30 → 7:10（火〜金の朝。@ANCHOR-20261207-DELETE-UNVERIFIED-PUSH）
            'SummaryForecastFromLastRace'         => '7:30',
            'C'                                  => '',       // ── セパレータ ──
            'ImportRacesPopularityRatio'          => '7:20',   // @ANCHOR-20261214-CRON-TIME  8:00 → 7:20
            'SummaryPopularityRankMedian'         => '7:30',   // @ANCHOR-20261214-CRON-TIME  8:30 → 7:30
            'D'                                  => '',       // ── セパレータ ──
            'SummaryKeibaInfo'                   => '20:10',
            'ImportKeibaJraRaceResult'            => '20:20',
            'ImportKeibaRaceResultHistory'        => '20:30',
            'SummaryHistoryFinishingPosition'     => '20:40',
            'SummaryRacesIntrospection'           => '20:50',
            'E'                                  => '',       // ── セパレータ ──
            'SummaryHistoryPopularityRank'        => '21:00',
            'SummaryPopularityRankAverage'        => '21:10',
            'SummaryComputeOddsCorrection'        => '21:20',
            'SummaryPopularityHorseCheck'         => '21:30',
            'SummaryOddsPhasePatternRecoveryRate' => '21:40',
            'ImportKeibaRaceResultPayout'         => '21:30',   // @ANCHOR-20261214-CRON-TIME  21:50 → 21:30
            'F'                                  => '',       // ── セパレータ ──
            'SummaryFukuPopularityRankAverage'    => '21:40',   // @ANCHOR-20261214-CRON-TIME  22:00 → 21:40
            'ImportKeibaShutsubaHistory'          => '21:50',   // @ANCHOR-20261214-CRON-TIME  22:10 → 21:50
            'SummaryOddsGapRecoveryRate'          => '22:00',   // @ANCHOR-20261214-CRON-TIME  22:20 → 22:00
            'SummaryOpiRecoveryRate'              => '22:30',
            'ImportKeibaPayoutRaceCondition'      => '22:10',   // @ANCHOR-20261214-CRON-TIME  22:40 → 22:10（20261030 追加）
            'ImportKeibaPayoutCourseDist'         => '22:20',   // @ANCHOR-20261214-CRON-TIME  22:50 → 22:20
            'G'                                  => '',       // ── セパレータ ──
            'ImportKeibaPayoutInnerOuter'         => '22:30',   // @ANCHOR-20261214-CRON-TIME  23:00 → 22:30
            'ImportKeibaPayoutGrade'              => '22:40',   // @ANCHOR-20261214-CRON-TIME  23:10 → 22:40
            'SummarySimilarRaceStats'             => '22:50',   // @ANCHOR-20261214-CRON-TIME  23:20 → 22:50
            'SummaryAiAnalysisCompensate'         => '23:00',   // @ANCHOR-20261214-CRON-TIME  23:30 → 23:00
            'SummaryExpectedScore'                => '23:10',   // @ANCHOR-20261214-CRON-TIME  23:40 → 23:10
            'UpdateMlResultLabels'                => '23:50',   // 20261030 23:40 → 23:50
            'H'                                  => '',       // ── セパレータ（ここから翌日0時台。アプリ側で前日の列に表示する） ──
            // 'SummaryMakeBaganrikiBrain'           => '0:00',    // 旧（〜20261214）20261030 23:50 → 0:00
            'ImportHorsePedigree'                 => '0:10',    // 20261030 追加
            // 'MakeRaceReplayList'                  => '0:20',    // 旧（〜20261214）20261203 追加（crontab.txt に合わせた）
            // 'DeleteUnverifiedAccounts'            => '0:30',    // 旧（〜20261214）20261207 追加（火〜金の0:30＝月〜木の夜）
        ];
        // @ANCHOR-20261203-CRON-SYNC  crontab.txt（12/3）に合わせた。20261201 に止めた5つ（SummaryForecastFromLastRace・SummaryPopularityHorseCheck・
        //   SummaryOddsPhasePatternRecoveryRate・SummaryOpiRecoveryRate・UpdateMlResultLabels）は、止める前の送信ログが画面に残るので時刻は消さず、説明の先頭に「停止」と付ける
        $stopped = [
            'SummaryForecastFromLastRace'         => '20261201',
            'SummaryPopularityHorseCheck'         => '20261201',
            'SummaryOddsPhasePatternRecoveryRate' => '20261201',
            'SummaryOpiRecoveryRate'              => '20261201',
            'UpdateMlResultLabels'                => '20261201',
        ];

        $description = [
            'DeleteKeibaTableRecords'             => 'シーズン開始前などに使う開発・リセット用コマンド。複数のDBテーブルを一括削除し、関連するログファイルや一時ファイルもまとめてクリアして初期状態に戻すバッチ処理。',
            'ImportKeibaSchedule'                 => '外部スクリプト経由で当週の開催スケジュール・レース一覧・出走馬情報をスクレイピングし、曜日に応じて既存データを削除・再投入するインポートバッチ処理。',
            'SummaryRacesPopularityRatio'         => '過去レースの単勝オッズを人気順に並べ、隣り合うオッズの比率を算出・文字列化して、類似レース検索のマスタデータとして蓄積するバッチ処理。',
            'SummaryCalculateHorseScore'          => '一定回数以上の出走実績がある馬を対象に、着順と出走頭数から算出した相対的な強さのスコアを毎回全件再計算してDBに保存するバッチ処理。',
            'SummaryCalculateJockeyScore'         => '一定回数以上の騎乗実績がある騎手を対象に、着順と出走頭数から算出した相対的な強さのスコアを毎回全件再計算してDBに保存するバッチ処理。',
            'ImportKeibaBaseOdds'                 => '週初めに一度だけ実行し、当週全レースの単勝・複勝オッズをスクレイピングして「基準値」としてDBに保存するバッチ処理。以降の毎分オッズ取得の比較ベースラインとなる。',
            'SummaryForecastFromLastRace'         => '各馬の過去出走履歴をAIに渡し、可能性のある候補馬を選出させて結果をDBに保存するバッチ処理。レート制限対策としてバッチ並列送信とリトライ制御を実装している。',
            'ImportRacesPopularityRatio'          => '当日レースのオッズから人気順の比率パターンを計算し、過去レースのマスタデータと類似度を比較・スコアリングしてDBに保存するバッチ処理。',
            'SummaryPopularityRankMedian'         => '当日レースに類似する過去レース群を参照し、人気順位ごとの単勝オッズ中央値を算出してDBに保存するバッチ処理。オッズの期待値ベースラインとして機能する。',
            'SummaryKeibaInfo'                    => '当日の出走馬・オッズ・レース情報を統合して馬ごとのサマリーデータを生成しDBに保存するとともに、発走直前オッズをもとに人気順を算出してレース結果履歴テーブルにも反映するバッチ処理。',
            'ImportKeibaJraRaceResult'            => 'JRA公式サイトから当日の全レース着順をスクレイピングで取得し、サマリーテーブルの結果カラムを更新するとともにレース結果テーブルにも保存するバッチ処理。',
            'ImportKeibaRaceResultHistory'        => '指定年月の全開催・全レースの最終オッズをスクレイピングで取得し、過去実績データとして履歴テーブルに蓄積するバッチ処理。取得済みの開催はNode.js実行前にスキップして処理を効率化している。',
            'SummaryHistoryFinishingPosition'     => '着順が未取得の過去レース開催をスクレイピングで取得し、1開催分を1クエリで一括更新するバッチ処理。中止・除外馬は専用の値で記録して再処理対象から除外している。',
            'SummaryRacesIntrospection'           => '過去レースのオッズ推移と実際の着順をAIに送り、有力馬選出の振り返り（ピックアップ・結果・分析）を生成してDBに保存するバッチ。バッチ並列送信・リトライ・フォーマット自動補正付き。回収率向上を目的とした自己学習用。',
            'SummaryHistoryPopularityRank'        => '過去レース履歴の各馬に対して、単勝オッズの低い順に人気順位を計算し採番してDBを更新するバッチ処理。未設定のレースのみを対象に処理して効率化している。',
            'SummaryPopularityRankAverage'        => '過去レース履歴から人気順位ごとの単勝オッズ平均を算出するバッチ処理。元データが削除される運用に対応するため、加重平均の仕組みを使って新着分だけを既存の集計値に増分で反映している。',
            'SummaryComputeOddsCorrection'        => 'レース直前（6分前）のオッズと確定オッズを突き合わせ、人気順位ごとにオッズがどの方向にどれだけ動く傾向があるかの補正係数を集計してDBに保存するバッチ処理。',
            'SummaryPopularityHorseCheck'         => '類似レースの中央値オッズと実際のオッズの比率から候補馬を選出し、レースの実際の着順と照合してピックアップ精度を検証・記録するバッチ処理。',
            'SummaryOddsPhasePatternRecoveryRate' => 'レース前のオッズ推移を前半・後半に分けて上昇・横ばい・下落の9パターンに分類し、人気帯との組み合わせごとの勝率・単勝回収率を集計してDBに保存するバッチ処理。',
            'ImportKeibaRaceResultPayout'         => '指定年月の全開催・全レースの払戻金をスクレイピングで取得し、券種ごとに整形してDBに蓄積するバッチ処理。取得済みの開催はNode.js実行前にスキップして効率化している。',
            'SummaryFukuPopularityRankAverage'    => '過去レース履歴から人気順位ごとの複勝オッズ平均を算出するバッチ処理。単勝版と同じ加重平均の増分更新方式を採用しつつ、DB側で集計してからPHPに渡すことでメモリ消費を抑えている。',
            'ImportKeibaShutsubaHistory'          => '翌日（または指定日）の全開催・全レースの出馬表を取得し、各馬の前走〜4走前の出走履歴をスクレイピングしてDBに蓄積するバッチ。ロック管理・リトライ・WebPush通知付き。',
            'SummaryOddsGapRecoveryRate'          => '計測開始時点から6分前オッズへの変化率を9段階の変化率帯×4段階の人気帯に分類し、組み合わせごとの勝率・単勝回収率をSQL集計してDBに保存するバッチ。AI分析プロンプトの補助データとして利用される。',
            'SummaryOpiRecoveryRate'              => '過去平均6分前オッズと今回6分前オッズの比率（OPI）を算出し、OPI帯×人気帯別の単勝勝率・回収率をSQL集計してDBに保存するバッチ。市場の過大／過小評価パターンをAI分析プロンプトの補助データとして提供する。',
            'ImportKeibaPayoutCourseDist'         => '払戻金テーブルのコース・距離が未設定のレコードをスクレイピングで取得し、course/distが空のレコードのみを対象に一括補完するバッチ。取得済みはWHERE条件で自動スキップし冪等性を確保。',
            'ImportKeibaPayoutInnerOuter'         => '払戻金テーブルの内外コース区分が未設定のレコードをスクレイピングで補完するバッチ。対象は内外の概念がある4競馬場の芝コースのみで、障害レースと直線コースは除外。未設定分のみWHERE条件でスキップし冪等性を確保。',
            'ImportKeibaPayoutGrade'              => '払戻金テーブルのグレード（G1/G2/G3等）が未設定のレコードをスクレイピングで取得し補完するバッチ。通常の条件戦はmjs側で除外されるため、グレードレースのみを対象に絞り込み、未設定分だけWHERE条件で一括更新する。',
            'SummarySimilarRaceStats'             => '過去レースの人気順×頭数帯（小/中/大）ごとに3着以内率・5着以内率・平均着順をDB側GROUP BYで集計（最大54行）してDBに保存するバッチ。AI分析プロンプトで「過去の類似レース傾向」として参照される。',
            'SummaryAiAnalysisCompensate'         => '当日レースのAI予想未実行分を検知し、オッズ確認後に1st AI・2nd AIを順次補完実行する。空振り時もWebPushで通知する日次補完コマンド。',
            'UpdateMlResultLabels'                => 'レース結果の着順・人気順から断層パターン学習の正解ラベル（M1:上位完結／M2:下位進入／M3:大穴進入／M4:馬別5着以内）を算出しml_snapshotへ保存するバッチ。5着以内が揃わないレースはexcludedとして学習対象外にする。',
            'SummaryMakeBaganrikiBrain'           => '過去の振り返り分析テキストを30件ずつAIに送り、「有力馬の選び方の目線（脳みそ）」を段階的に統合・磨き上げてファイルに書き出すバッチ。次回のAI分析プロンプトの羅針盤として読み込まれ、回収率向上に活用される。',
            'ImportKeibaPayoutRaceCondition'      => '払戻金テーブルのクラス条件テキスト（race_condition）が未設定のレコードをスクレイピングで補完するバッチ。今後分のみが対象で、改良期待数値（E3/E5）の計算に使われる。',
            'SummaryExpectedScore'                => '改良期待数値（E3/E5）を計算してexpected_scoreテーブルへ保存するバッチ。非公開・比較用で、画面やAI予想には使わない。',
            'ImportHorsePedigree'                 => 'JBIS-サーチから馬の父・母を取得してhorse_scoresテーブルに保存するバッチ。未取得の馬だけが対象で、二重起動はMySQLのGET_LOCKで防いでいる。',
            'MakeRaceReplayList'                  => 'レース展開リプレイ（個人の Flutter アプリ）で再生できる成立レース・馬の一覧を public/race_replay に書き出すバッチ。DBは読むだけで、日付を使わない。',
            'DeleteUnverifiedAccounts'            => 'メール認証をしないまま、認証リンクの期限が切れて7日たったアカウント（いたずら登録を含む）を行ごと消すバッチ。火〜金の7:10に動く（12/14 までは火〜金の0:30）。消した人は laravel.log に残る。',
        ];
        foreach ($stopped as $kindKey => $stoppedDay) {
            $description[$kindKey] = "【{$stoppedDay} 停止】" . ($description[$kindKey] ?? '');
        }

        $SQL = " select * from t_horse_odds_finder_push_send_logs where title = 'develop' and body not like '%時刻修正%' order by body, sent_at; ";
        $result = DB::select($SQL);
        
        foreach($result as $v){
            $ex_body  = explode("::", $v->body);
            $kindKey  = trim($ex_body[0]);

            // kind_time（例: "5:30"）と sent_at との差分を秒数で計算する
            // sent_at は "2026-08-22 05:50:03" のようなフル日時形式のため、
            // substr で時刻部分（"05:50:03"）だけ切り出してから変換する
            $kindTimeStr = $kind_time[$kindKey] ?? null;
            $diffSeconds = null;
            if ($kindTimeStr !== null && $kindTimeStr !== '') {
                $ktParts     = explode(':', $kindTimeStr);
                $kindSeconds = (int)$ktParts[0] * 3600 + (int)$ktParts[1] * 60;

                $timePart    = substr($v->sent_at, 11, 8); // "HH:MM:SS" 部分のみ取得
                $saParts     = explode(':', $timePart);
                $sentSeconds = (int)$saParts[0] * 3600 + (int)$saParts[1] * 60 + (int)($saParts[2] ?? 0);

                $diffSeconds = $sentSeconds - $kindSeconds;
            }

            $ary[] = [
                'kind'         => $kindKey,
                'sent_date'    => substr($v->sent_at, 0, 10), // "YYYY-MM-DD" 部分のみ
                'diff_seconds' => $diffSeconds,
                'time'         => $kindTimeStr ?? '',
                'description'  => $description[$kindKey] ?? '',
            ];
        }
        
        return response()->json(['data' => $ary]);
    }

}
