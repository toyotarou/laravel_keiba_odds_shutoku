馬眼力プレミア　第24稿関連　予約送信と受領履歴の修正版　2026年12月3日

使う差分
適用元に合う差分を1つ選びます。「公開と送信の再検証修正版」を適用済みなら、今回増えた変更だけを含む changes-from-dec03.patch を使用します。
・changes-from-dec03.patch　12月3日「公開と送信の再検証修正版」から。元ZIPのSHA-256は057f68429a624934d1631ca932c75bd6fb1de963f03e260220a5a11450bad0a8。
・changes-from-dec02.patch　12月2日「追加検査を反映した修正版」から。元ZIPのSHA-256は495d82b548fde84668a3eb9fd7ccd380aadb7c571fb4a0ab314770c98b3bc2b7。
・changes-from-16.patch　12月2日「既知16項目の修正版」から。元ZIPのSHA-256は68c2006c36a6ceb893577430e0664f06f58cc7e63b8b93985e7a34854e8c92ce。
・changes.patch　12月1日の差分適用後からの累積。元ZIPのSHA-256はc3f381c51e227e51ef552e0508f8db4a5cf469862bf6cbbbc0150910b9817563。

対象PHPのハッシュ一覧はそれぞれ changed-from-dec03.tsv、changed-from-dec02.tsv、changed-from-16.tsv、changed-files.tsv です。適用元の作業用コピーでbefore_sha256を照合し、次のように実行してください。適用後はafter_sha256で照合できます。
  git apply --check /path/to/kit/changes-from-dec03.patch
  git apply /path/to/kit/changes-from-dec03.patch

再実行
Linux、Python 3.10以上、PHP CLIと拡張mbstring・pdo_sqlite・pcntlを使用します。展開先で実行します。
  sha256sum -c SHA256SUMS
  python3 verify.py --php php
  python3 verify.py --php php --project /path/to/working-copy

project/ は今回の試験用のソースと設定の抜粋です。元の試験、訂正と巡回の7条件、今回の予約送信・受領照合・15レースの保存入力の復旧を検査します。成功時の終了コードは0、末尾は「PASS all regression groups」です。検証結果.txt に修正前後の観察と適用範囲、verification/ にPHP別の実行記録を収録しています。

版選択の実測
  python3 regressions/recheck/edition/run.py . --php php

本番と同じ第24稿の版登録はこの配布物に含まれていません。上記のコマンドでは、配布された設定で入力を凍結し、実際に選ばれた版と両役の保存内容を表示します。

verification/final-packaged-clock-php80.txt と同php84.txtは、期限試験の時計を固定した後に標準試験全体を再実行した記録です。fixed-clock-with-250ms-pause-php80.txt と同php84.txtは、同じ箇所に実待機を挿入した対照です。
