<?php
// Path: tests/auth/club_bank_http.php
// 機能: 隔離HTTPS上で架空クラブの初回登録、再登録、口座の任意入力と訂正、競合を確認する。
declare(strict_types=1);

(static function (PDO $db): void {
    $browser = new Browser();
    $page = $browser->request('/entry/clubregist.php');
    check('初回クラブ登録に口座欄なし', $page['status'] === 200 && !str_contains($page['body'], 'name="bank_'));
    $email = 'club-bank@example.invalid';
    $password = 'club-lab-password-3';
    $profile = ['role'=>'CLUB', 'name_full'=>'架空クラブ', 'name_short'=>'架空', 'code'=>'BANKTEST',
        'rep_last'=>'架空', 'rep_first'=>'代表', 'rep_contact'=>'担当', 'postcode'=>'0000000',
        'address'=>'架空住所', 'phone'=>'00000000000', 'contact_email'=>$email];
    $register = $profile + ['email'=>$email, 'password'=>$password, 'password_confirm'=>$password];
    $bank = ['bank_name'=>'銀行Ⅰ', 'bank_branch'=>'支店Ⅱ', 'bank_type'=>'当座',
        'bank_account'=>'0012345', 'bank_account_holder'=>'クラブⅢ'];
    $send = static fn(array $form) => $browser->request('/entry/register_handler.php',
        $form + ['_csrf'=>$browser->token('/entry/clubregist.php')]);
    $send($register);
    $id = (int)$db->query("SELECT id FROM users WHERE email='club-bank@example.invalid'")->fetchColumn();
    $read = static fn() => $db->query("SELECT bank_name,bank_branch,bank_type,bank_account,bank_account_holder
        FROM clubs WHERE user_id=$id")->fetch(PDO::FETCH_ASSOC);
    $empty = ['bank_name'=>'', 'bank_branch'=>'', 'bank_type'=>null, 'bank_account'=>'', 'bank_account_holder'=>''];
    check('口座なしでクラブを作成', $id > 0 && $read() === $empty);
    $send($register + $bank);
    check('古い登録画面からの口座情報は保存しない', $read() === $empty);
    // 旧画面で口座入力済みの仮登録を再現し、外部から再登録しても元の値が残ることを確認する。
    $db->prepare("UPDATE clubs SET bank_name=?,bank_branch=?,bank_type=?,bank_account=?,bank_account_holder=? WHERE user_id=$id")
        ->execute(array_values($bank));
    $send($register + ['bank_account'=>'9999999']);
    check('仮登録のやり直しでも既存口座を維持', $read() === $bank);
    $db->exec("UPDATE clubs SET bank_name='',bank_branch='',bank_type=NULL,bank_account='',bank_account_holder='' WHERE user_id=$id");
    $token = $db->query("SELECT token FROM email_verifications WHERE user_id=$id AND consumed=0 ORDER BY id DESC LIMIT 1")->fetchColumn();
    $browser->request('/entry/verify.php?token='.$token);
    $login = $browser->request('/entry/login.php', ['email'=>$email, 'password'=>$password, '_csrf'=>$browser->token()]);
    check('新規クラブの共通認証', $login['status'] === 303 && identity($browser)['uid'] === $id);
    $form = static function () use ($browser, $profile): array {
        $page = $browser->request('/entry/mypage.php');
        if ($page['status'] !== 200 || !preg_match('/name="club_bank_version" value="([a-f0-9]{64})"/', $page['body'], $m)
            || preg_match('/name="bank_[^>]+data-required/', $page['body'])) {
            throw new RuntimeException('口座欄の任意設定を確認できません HTTP '.$page['status']);
        }
        return $profile + ['_csrf'=>identity($browser)['csrf'], 'club_bank_version'=>$m[1]];
    };
    $save = static fn(array $data) => $browser->request('/entry/update_profile.php', $data)['status'];
    $blank = array_fill_keys(array_keys($bank), '');
    $original = $form();
    check('口座未登録のままプロフィールを保存', $save($original + $blank) === 302 && $read() === $empty);
    $wide = ['bank_name'=>'銀行Ⅰ　Ａ', 'bank_account'=>'００１２３４５'] + $bank;
    $expected = ['bank_name'=>'銀行Ⅰ A'] + $bank;
    check('口座の任意登録で先頭ゼロとローマ数字を維持', $save($original + $wide) === 302 && $read() === $expected);
    $current = $form();
    $changed = array_replace($expected, ['bank_account'=>'0004321']);
    check('口座番号の訂正', $save($current + $changed) === 302 && $read() === $changed);
    check('古い画面で上書きできない', $save($current + ['bank_account'=>'7777777'] + $bank) === 400 && $read() === $changed);
    $latest = $form();
    foreach (['省略'=>[], '全空欄'=>$blank, '種類だけ'=>['bank_type'=>'普通'] + $blank, '既存値'=>$changed] as $label=>$fields) {
        check('口座を保持 '.$label, $save(['phone'=>'01234567890'] + $latest + $fields) === 302 && $read() === $changed);
    }
    check('口座以外の変更は反映', $db->query("SELECT phone FROM clubs WHERE user_id=$id")->fetchColumn() === '01234567890');
    foreach (['一部だけ'=>['bank_branch'=>''], '種類不正'=>['bank_type'=>'その他'], '配列'=>['bank_name'=>['a']],
              '桁超過'=>['bank_account'=>str_repeat('0',33)], '記号'=>['bank_account'=>'1-2'],
              '長すぎる名義'=>['bank_account_holder'=>str_repeat('あ',129)]] as $label=>$fields) {
        check('口座の不正更新を拒否 '.$label, $save($latest + $fields + $changed) === 400 && $read() === $changed);
    }
    check('別役職からの保存を拒否', $save(['role'=>'ENTRANT'] + $latest + $bank) === 403 && $read() === $changed);
    check('CSRF不一致を拒否', $save(['_csrf'=>'invalid'] + $latest + $bank) >= 400 && $read() === $changed);
})($db);
