<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\WebPushService;

/**
 * DeleteUnverifiedAccounts
 * @ANCHOR-20261204-DELETE-UNVERIFIED-ACCOUNTS（豊田さん 12/4 決定：行ごと消す・7日）
 *
 * 【概要】
 *   アプリから新規登録したまま、メール認証をしなかった人のアカウントを片付ける。
 *   いたずら登録もここで片付く。
 *
 * 【片付ける人】
 *   t_horse_odds_finder_login_users のうち、次をすべて満たす人
 *     ・メール認証をしていない（is_verified が 1 でない）
 *     ・認証リンクの期限（token_expires_at。登録から24時間）が、--days 日より前に切れている
 *     ・管理者ではない
 *   メール認証をしていない人はサインインできないので、使った形跡（データ）はない。
 *
 * 【消し方】
 *   行ごと消す（is_delete=1 ではない）。
 *   残すと、同じ会員ID・メールアドレスでは二度と新規登録できないため。
 *   （signup は is_delete に関係なく、同じ user_id・email があると 409 を返す）
 *   消した人の id・会員ID・メールアドレス・期限は laravel.log に1行ずつ残す。
 *
 * 【使い方】
 *   php artisan keiba:deleteUnverifiedAccounts --dry-run   … 消す人を表示するだけ（消さない）
 *   php artisan keiba:deleteUnverifiedAccounts             … 本当に消す（7日）
 *   php artisan keiba:deleteUnverifiedAccounts --days=30   … 日数を変える
 */
class DeleteUnverifiedAccounts extends Command
{
    protected $signature   = 'keiba:deleteUnverifiedAccounts {--days=7 : 認証リンクの期限が切れてから何日たった人を消すか} {--dry-run : 表示だけして消さない}';
    protected $description = 'メール認証をしないまま期限が切れたアカウント（いたずら登録を含む）を消す';

    public function handle(): int
    {
        $days   = (int) $this->option('days');
        $dryRun = (bool) $this->option('dry-run');

        if ($days < 1) {
            $this->error('--days は 1 以上にしてください');
            return self::FAILURE;
        }

        $border = now()->subDays($days);
        $this->info('========== keiba:deleteUnverifiedAccounts 開始 ' . date('Y-m-d H:i:s')
            . '（期限が ' . $border->format('Y-m-d H:i:s') . ' より前に切れた人' . ($dryRun ? '・表示だけ' : '') . '）==========');

        $targets = $this->targetQuery($border)
            ->orderBy('id')
            ->get(['id', 'user_id', 'email', 'token_expires_at']);

        if ($targets->isEmpty()) {
            $this->info('片付ける人はいません');
            $this->notifyDeveloper(0, $dryRun);   // @ANCHOR-20261207-DELETE-UNVERIFIED-PUSH
            return self::SUCCESS;
        }

        foreach ($targets as $t) {
            $this->line("id={$t->id} 会員ID={$t->user_id} メール={$t->email} 認証期限={$t->token_expires_at}");
        }

        if ($dryRun) {
            $this->info("表示だけ：{$targets->count()} 人（消していません）");
            return self::SUCCESS;
        }

        $deleted = 0;
        foreach ($targets as $t) {
            // 1人ずつ、条件をもう一度つけて消す（この間に認証した人は消さない）
            $n = $this->targetQuery($border)->where('id', $t->id)->delete();
            if ($n === 1) {
                $deleted++;
                Log::info('[deleteUnverifiedAccounts] 消しました', [
                    'id' => $t->id, 'user_id' => $t->user_id, 'email' => $t->email, 'token_expires_at' => $t->token_expires_at,
                ]);
            }
        }

        $this->info("消した人：{$deleted} 人");
        $this->notifyDeveloper($deleted, $dryRun);   // @ANCHOR-20261207-DELETE-UNVERIFIED-PUSH
        return self::SUCCESS;
    }

    /**
     * @ANCHOR-20261207-DELETE-UNVERIFIED-PUSH  開発者向けのお知らせ（管理メニューの developer news minutes に出す。豊田さん 12/7）
     *   本文の「DeleteUnverifiedAccounts::」が画面の種類名になる。--dry-run のときは送らない
     */
    private function notifyDeveloper(int $deleted, bool $dryRun): void
    {
        if ($dryRun) { return; }
        try {
            (new WebPushService())->sendPushNotifierDeveloperNews('develop', "DeleteUnverifiedAccounts::handle\n消した人：{$deleted} 人");
        } catch (\Throwable $e) {
            Log::warning('[deleteUnverifiedAccounts] お知らせを送れませんでした', ['message' => $e->getMessage()]);
        }
    }

    /** 片付ける人の条件 */
    private function targetQuery($border)
    {
        return DB::table('t_horse_odds_finder_login_users')
            ->where(function ($q) { $q->whereNull('is_verified')->orWhere('is_verified', '<>', 1); })
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<', $border)
            ->where(function ($q) { $q->whereNull('is_admin')->orWhere('is_admin', '<>', 1); });
    }
}
