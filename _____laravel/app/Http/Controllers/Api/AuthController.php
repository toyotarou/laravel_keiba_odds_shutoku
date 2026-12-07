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

class AuthController extends Controller
{

    // @ANCHOR-20261201-MEMBER-NUMBER  メールアドレスを持たない人の会員番号（豊田さん 12/1 決定）
    //   会員番号は管理メニューで発行し（AdminController::issueMemberNumber）、初期パスワードは全員「0000」。
    //   「0000」でログインしてきたら成功を返さず、パスワードの変更を強制する（画面だけでなくサーバでも止める）。
    //   「0000」は、発行（またはパスワードを戻した）日時 initial_password_issued_at から7日で使えなくなる。
    public const INITIAL_PASSWORD = '0000';
    public const INITIAL_PASSWORD_DAYS = 7;
    public const NEW_PASSWORD_MIN_LENGTH = 4;

    /**
     * 初期パスワード（0000）の期限が切れているか
     *
     * 発行・戻しの日時が無い人（メールで登録して自分で 0000 を選んだ人など）は、期限切れにしない（変更の強制だけ）。
     */
    public static function initialPasswordExpired(object $user): bool
    {
        $issuedAt = $user->initial_password_issued_at ?? null;
        if ($issuedAt === null || $issuedAt === '') {
            return false;
        }
        return now()->greaterThan(\Carbon\Carbon::parse((string) $issuedAt)->addDays(self::INITIAL_PASSWORD_DAYS));
    }



    /**
     * 新規ユーザー登録
     *
     * user_id・email・password を受け取りアカウントを作成する。
     * 登録後、確認メールを送信しメール認証を要求する（未認証ではサインインできない）。
     *
     * 重複チェック: user_id・email どちらか一方でも既存なら 409 を返す。
     * verify_token は 64 文字の hex 文字列で、有効期限は 24 時間。
     *
     * @param  Request $request  user_id, email, password（全て必須）
     * @return \Illuminate\Http\JsonResponse
     */
    public function signup(Request $request)
    {
        $userId   = $request->input('user_id');
        $email    = $request->input('email');
        $password = $request->input('password');

        if (!$userId || !$email || !$password) {
            return response()->json(['success' => false, 'message' => 'user_id、email、passwordは必須です'], 400);
        }

        // @ANCHOR-20261204-SIGNUP-REUSE-EXPIRED（豊田さん 12/4）
        //   メール認証をしないまま期限（24時間）が切れた人は、同じ会員ID・メールアドレスで登録し直せるように、先に消す。
        //   （期限切れの画面で「もう一度アプリからサインアップしてください」と出しているため。
        //     消さないと下の重複チェックで 409 になり、登録し直せなかった）
        //   消すのは「認証していない・期限が切れている・管理者でない」行だけ。7日待たずに消す点以外は keiba:deleteUnverifiedAccounts と同じ条件。
        $expiredUnverified = DB::table('t_horse_odds_finder_login_users')
            ->where(function ($q) use ($userId, $email) { $q->where('user_id', $userId)->orWhere('email', $email); })
            ->where(function ($q) { $q->whereNull('is_verified')->orWhere('is_verified', '<>', 1); })
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<', now())
            ->where(function ($q) { $q->whereNull('is_admin')->orWhere('is_admin', '<>', 1); })
            ->get(['id', 'user_id', 'email', 'token_expires_at']);
        foreach ($expiredUnverified as $old) {
            DB::table('t_horse_odds_finder_login_users')->where('id', $old->id)->delete();
            \Log::info('[signup] 認証期限切れの登録を消して登録し直し', [
                'id' => $old->id, 'user_id' => $old->user_id, 'email' => $old->email, 'token_expires_at' => $old->token_expires_at,
            ]);
        }

        $exists = DB::table('t_horse_odds_finder_login_users')
            ->where('user_id', $userId)
            ->exists();

        if ($exists) {
            return response()->json(['success' => false, 'message' => 'すでに登録済みのuser_idです'], 409);
        }

        $emailExists = DB::table('t_horse_odds_finder_login_users')
            ->where('email', $email)
            ->exists();

        if ($emailExists) {
            return response()->json(['success' => false, 'message' => 'すでに登録済みのメールアドレスです'], 409);
        }

        $token = bin2hex(random_bytes(32));

        DB::table('t_horse_odds_finder_login_users')->insert([
            'user_id'          => $userId,
            'email'            => $email,
            'password'         => Hash::make($password),
            'is_delete'        => 0,
            'is_verified'      => 0,
            'is_admin'         => 0,
            'verify_token'     => $token,
            'token_expires_at' => now()->addHours(24),
        ]);

        $verifyUrl = url('/verify?token=' . $token);

        \Mail::raw(
            "馬眼力 Odds Finder にご登録いただきありがとうございます。\n\n"
            . "以下のリンクをクリックしてメール認証を完了してください。\n"
            . "（リンクの有効期限は24時間です）\n\n"
            . $verifyUrl . "\n\n"
            . "このメールに心当たりがない場合は無視してください。",
            function ($message) use ($email, $userId) {
                $message->to($email)->subject('【馬眼力 Odds Finder】メール認証のご案内');
            }
        );

        return response()->json(['success' => true, 'message' => 'メールを送信しました。確認してください。']);
    }

    
    /**
     * サインイン（ログイン認証）
     *
     * user_id と password を照合し、認証 OK なら user_id を返す。
     * メール未認証のユーザーは 'unverified' メッセージで 403 を返す。
     * フロント側はこの文字列を見てメール認証誘導画面に遷移する。
     *
     * @param  Request $request  user_id, password（全て必須）
     * @return \Illuminate\Http\JsonResponse
     */
    public function signin(Request $request)
    {
        $userId   = $request->input('user_id');
        $password = $request->input('password');

        if (!$userId || !$password) {
            return response()->json(['success' => false, 'message' => 'user_idとpasswordは必須です'], 400);
        }

        $user = DB::table('t_horse_odds_finder_login_users')
            ->where('user_id', $userId)
            ->where('is_delete', 0)
            ->first();

        if (!$user || !Hash::check($password, $user->password)) {
            return response()->json(['success' => false, 'message' => 'user_idまたはパスワードが間違っています'], 401);
        }

        if (!$user->is_verified) {
            return response()->json(['success' => false, 'message' => 'unverified'], 403);
        }

        // @ANCHOR-20261201-MEMBER-NUMBER  初期パスワード（0000）のままなら、ログインさせずにパスワードの変更を求める
        if ($password === self::INITIAL_PASSWORD) {
            if (self::initialPasswordExpired($user)) {
                return response()->json(['success' => false, 'message' => 'initial_password_expired'], 403);
            }
            return response()->json(['success' => false, 'message' => 'password_change_required'], 403);
        }

        return response()->json(['success' => true, 'user_id' => $user->user_id]);
    }


    /**
     * パスワードを変更する
     * @ANCHOR-20261201-MEMBER-NUMBER  会員番号の人が「0000」から自分のパスワードへ変えるときに使う（メールの人も使える）
     *
     * 今のパスワードが正しいときだけ変える。新しいパスワードは4文字以上で、「0000」と今のパスワードは使えない。
     * 今のパスワードが「0000」で、その期限（7日）が切れていたら変えさせない（管理者にパスワードを戻してもらう）。
     * 変えたら initial_password_issued_at を空にする。
     *
     * @param  Request $request  user_id, current_password, new_password（全て必須）
     * @return \Illuminate\Http\JsonResponse
     */
    public function changePassword(Request $request)
    {
        $userId          = trim((string) $request->input('user_id', ''));
        $currentPassword = trim((string) $request->input('current_password', ''));
        $newPassword     = trim((string) $request->input('new_password', ''));

        if ($userId === '' || $currentPassword === '' || $newPassword === '') {
            return response()->json(['success' => false, 'message' => 'required'], 400);
        }

        $user = DB::table('t_horse_odds_finder_login_users')
            ->where('user_id', $userId)
            ->where('is_delete', 0)
            ->first();

        if (!$user || !Hash::check($currentPassword, $user->password)) {
            return response()->json(['success' => false, 'message' => 'wrong_password'], 401);
        }

        if ($currentPassword === self::INITIAL_PASSWORD && self::initialPasswordExpired($user)) {
            return response()->json(['success' => false, 'message' => 'initial_password_expired'], 403);
        }

        if (mb_strlen($newPassword) < self::NEW_PASSWORD_MIN_LENGTH) {
            return response()->json(['success' => false, 'message' => 'too_short'], 422);
        }

        if ($newPassword === self::INITIAL_PASSWORD || $newPassword === $currentPassword) {
            return response()->json(['success' => false, 'message' => 'same_password'], 422);
        }

        DB::table('t_horse_odds_finder_login_users')
            ->where('id', $user->id)
            ->update([
                'password'                   => Hash::make($newPassword),
                'initial_password_issued_at' => null,
            ]);

        return response()->json(['success' => true, 'user_id' => $user->user_id]);
    }




    /**
    * メール認証トークンの検証
    *
    * signup で送信したメール内のリンクからアクセスされる。
    * トークンが正当かつ有効期限内であれば is_verified=1 に更新し、
    * 結果を HTML ページとして返す（API ではなくブラウザ表示用）。
    *
    * エラーケース:
    *   - トークンなし        → 400（HTML）
    *   - 存在しないトークン  → 400（HTML）
    *   - 有効期限切れ        → 400（HTML、再登録を促す）
    *   - 認証成功            → 200（HTML）
    *
    * @param  Request $request  query: token
    * @return \Illuminate\Http\Response  HTML レスポンス
    */
    public function verify(Request $request)
    {
    $token = $request->query('token');

    $html = function(string $icon, string $title, string $message, string $color, int $status = 400) {
    $body = <<<HTML
    <!DOCTYPE html>
    <html lang="ja">
    <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>馬眼力 Odds Finder</title>

    <style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body {min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #0f0f0f; font-family: -apple-system, BlinkMacSystemFont, 'Hiragino Sans', sans-serif; color: #e0e0e0; padding: 20px;}
    .card {background: #1c1c1e; border-radius: 16px; padding: 48px 40px; max-width: 480px; width: 100%; text-align: center; box-shadow: 0 8px 32px rgba(0,0,0,0.4); border: 1px solid #2c2c2e;}
    .icon { font-size: 64px; margin-bottom: 24px; }
    h1 { font-size: 18px; font-weight: 700; color: {COLOR}; margin-bottom: 12px; }
    p  { font-size: 12px; color: #9e9e9e; line-height: 1.6; }
    .app-name {margin-top: 40px; font-size: 12px; color: #555; letter-spacing: 0.05em; text-transform: uppercase;}
    </style>

    </head>

    <body>
    <div class="card">
    <div class="icon">{ICON}</div>
    <h1>{TITLE}</h1>
    <p>{MESSAGE}</p>
    <div class="app-name">馬眼力 Odds Finder</div>
    </div>
    </body>
    </html>
    HTML;

    $body = str_replace(['{ICON}','{TITLE}','{MESSAGE}','{COLOR}'], [$icon, $title, $message, $color], $body);
    return response($body, $status)->header('Content-Type', 'text/html; charset=UTF-8');
    };

    if (!$token) {
    return $html('🔗', 'トークンが見つかりません', 'URLが正しいか確認してください。', '#ff6b6b');
    }

    $user = DB::table('t_horse_odds_finder_login_users')->where('verify_token', $token)->first();

    if (!$user) {
    return $html('❌', '無効なトークンです', 'すでに認証済みか、URLが正しくありません。', '#ff6b6b');
    }

    if (now()->greaterThan($user->token_expires_at)) {
    return $html('⏰', 'リンクの有効期限が切れています', 'もう一度アプリからサインアップしてください。', '#ffa94d');
    }

    DB::table('t_horse_odds_finder_login_users')
    ->where('verify_token', $token)
    ->update(['is_verified' => 1, 'verify_token' => null, 'token_expires_at' => null]);

    return $html('✅', 'メール認証が完了しました', 'アプリに戻ってログインしてください。', '#69db7c', 200);
    }



    // =====================================================================
    // @ANCHOR-20261201-PASSWORD-RESET  パスワードをお忘れの方（豊田さん 12/1 決定 A・B）
    //   入口は1つ（会員番号またはメールアドレスを入れる）。
    //   ・メールアドレスの人：そのアドレスに「パスワードを決め直すリンク」を送る（24時間有効）。本人しか決め直せない。
    //   ・会員番号の人：0000 には戻さない。「戻してほしい」というお願いだけを記録し（password_reset_requested_at）、
    //     管理者（よっしーさん）が本人と確かめてから、管理メニューの「パスワードを戻す」を押す。通知は送らない（画面の赤い印だけ）。
    //   入れた番号・アドレスが実在するかどうかは、返事で分からないようにする（実在する番号を探す手がかりにさせない）。
    // =====================================================================

    public const PASSWORD_RESET_HOURS = 24;

    /**
     * パスワードを忘れたときの受付
     *
     * @param  Request $request  identifier（会員番号またはメールアドレス）
     * @return \Illuminate\Http\JsonResponse  いつも { success: true }（実在しなくても同じ）
     */
    public function requestPasswordReset(Request $request)
    {
        $identifier = trim((string) $request->input('identifier', ''));
        if ($identifier === '') {
            return response()->json(['success' => false, 'message' => 'required'], 400);
        }

        if (str_contains($identifier, '@')) {
            $user = DB::table('t_horse_odds_finder_login_users')
                ->where('email', $identifier)
                ->where('is_delete', 0)
                ->where('is_verified', 1)
                ->first();
            if ($user) {
                $token = bin2hex(random_bytes(32));
                DB::table('t_horse_odds_finder_login_users')->where('id', $user->id)->update([
                    'password_reset_token'      => $token,
                    'password_reset_expires_at' => now()->addHours(self::PASSWORD_RESET_HOURS),
                ]);
                $resetUrl = url('/reset-password?token=' . $token);
                try {
                    \Mail::raw(
                        "馬眼力 Odds Finder のパスワード再設定のご案内です。\n\n"
                        . "以下のリンクを開いて、新しいパスワードを決めてください。\n"
                        . "（リンクの有効期限は24時間です）\n\n"
                        . $resetUrl . "\n\n"
                        . "ユーザーID：" . $user->user_id . "\n\n"
                        . "このメールに心当たりがない場合は、何もせずに無視してください（パスワードは変わりません）。",
                        function ($message) use ($identifier) {
                            // $message->to($identifier)->subject('【馬眼力 Odds Finder】パスワードの決め直しのご案内');   // 旧（20261201 09:24）
                            $message->to($identifier)->subject('【馬眼力 Odds Finder】パスワード再設定のご案内');   // 12/1 豊田さん
                        }
                    );
                } catch (\Throwable $e) {
                    \Log::error('[PASSWORD-RESET] メールを送れません', ['user_id' => $user->user_id, 'message' => $e->getMessage()]);
                }
            }
        } else {
            $user = DB::table('t_horse_odds_finder_login_users')
                ->where('user_id', $identifier)
                ->where('is_delete', 0)
                ->where('is_admin', 0)
                ->where(function ($q) { $q->whereNull('email')->orWhere('email', ''); })
                ->first();
            if ($user) {
                DB::table('t_horse_odds_finder_login_users')->where('id', $user->id)
                    ->update(['password_reset_requested_at' => now()]);
            }
        }

        return response()->json(['success' => true]);
    }

    /**
     * パスワードを決め直す画面（メールのリンクから開く・ブラウザ用の HTML）
     *
     * @param  Request $request  query: token
     * @return \Illuminate\Http\Response  HTML
     */
    public function resetPasswordForm(Request $request)
    {
        $token = (string) $request->query('token', '');
        $user = ($token === '') ? null : DB::table('t_horse_odds_finder_login_users')
            ->where('password_reset_token', $token)->where('is_delete', 0)->first();
        $ok = ($user && $user->password_reset_expires_at && now()->lessThanOrEqualTo($user->password_reset_expires_at));

        $tokenJs = json_encode($token);
        $apiUrl  = json_encode(url('/api/resetPasswordByToken'));
        $body = $ok ? <<<HTML
<h1>新しいパスワードを決めてください</h1>
<p>ユーザーID：{$user->user_id}</p>
<input id="p1" type="password" placeholder="新しいパスワード（4文字以上）">
<input id="p2" type="password" placeholder="もう一度">
<button id="go">決定</button>
<p id="msg"></p>
<script>
document.getElementById('go').onclick = async function () {
  var p1 = document.getElementById('p1').value.trim(), p2 = document.getElementById('p2').value.trim(), m = document.getElementById('msg');
  if (p1.length < 4) { m.textContent = '4文字以上にしてください。'; return; }
  if (p1 === '0000') { m.textContent = '「0000」は使えません。'; return; }
  if (p1 !== p2) { m.textContent = '確認用のパスワードが一致しません。'; return; }
  this.disabled = true;
  try {
    var r = await fetch({$apiUrl}, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({token: {$tokenJs}, new_password: p1})});
    var d = await r.json();
    if (d.success) { document.body.innerHTML = '<div class="card"><h1>パスワードを決め直しました</h1><p>アプリに戻って、新しいパスワードでログインしてください。</p></div>'; return; }
    m.textContent = (d.message === 'expired') ? 'リンクの有効期限が切れています。アプリからもう一度お申し込みください。' : '決め直せませんでした。もう一度お試しください。';
  } catch (e) { m.textContent = '通信に失敗しました。'; }
  this.disabled = false;
};
</script>
HTML
        : '<h1>リンクが無効です</h1><p>有効期限（24時間）が切れているか、すでに使われたリンクです。アプリの「パスワードをお忘れの方はこちら」から、もう一度お申し込みください。</p>';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="ja"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>馬眼力 Odds Finder</title>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #0f0f0f; font-family: -apple-system, BlinkMacSystemFont, 'Hiragino Sans', sans-serif; color: #e0e0e0; padding: 20px; }
.card { background: #1c1c1e; border-radius: 16px; padding: 36px 28px; max-width: 480px; width: 100%; border: 1px solid #2c2c2e; }
h1 { font-size: 17px; margin-bottom: 14px; color: #69db7c; }
p { font-size: 13px; color: #9e9e9e; line-height: 1.6; margin-bottom: 12px; }
input { width: 100%; font-size: 16px; padding: 10px; margin-bottom: 12px; background: #2c2c2e; color: #fff; border: 1px solid #444; border-radius: 8px; }
button { width: 100%; font-size: 16px; padding: 12px; background: #2b8a3e; color: #fff; border: 0; border-radius: 8px; }
#msg { color: #ff6b6b; margin-top: 12px; }
</style></head>
<body><div class="card">{$body}</div></body></html>
HTML;
        return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * メールのリンクから、新しいパスワードを決める
     *
     * @param  Request $request  token, new_password
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetPasswordByToken(Request $request)
    {
        $token       = trim((string) $request->input('token', ''));
        $newPassword = trim((string) $request->input('new_password', ''));
        if ($token === '' || $newPassword === '') {
            return response()->json(['success' => false, 'message' => 'required'], 400);
        }
        $user = DB::table('t_horse_odds_finder_login_users')
            ->where('password_reset_token', $token)->where('is_delete', 0)->first();
        if (!$user || !$user->password_reset_expires_at || now()->greaterThan($user->password_reset_expires_at)) {
            return response()->json(['success' => false, 'message' => 'expired'], 403);
        }
        if (mb_strlen($newPassword) < self::NEW_PASSWORD_MIN_LENGTH || $newPassword === self::INITIAL_PASSWORD) {
            return response()->json(['success' => false, 'message' => 'too_short'], 422);
        }
        DB::table('t_horse_odds_finder_login_users')->where('id', $user->id)->update([
            'password'                   => Hash::make($newPassword),
            'password_reset_token'       => null,
            'password_reset_expires_at'  => null,
            'initial_password_issued_at' => null,
        ]);
        return response()->json(['success' => true]);
    }
}
