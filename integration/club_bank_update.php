<?php
        // Path: integration/club_bank_update.php → entry/update_profile.php の CLUB 分岐
        // 機能: 未入力・変更なしの場合は口座を更新対象から外し、訂正時だけ全項目を検証する。
        $bankSet = '';
        $bankValues = [];
        $bankInput = [];
        foreach (['bank_name', 'bank_branch', 'bank_type', 'bank_account', 'bank_account_holder'] as $key) {
            $raw = $_POST[$key] ?? '';
            if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8') || preg_match('/[[:cntrl:]]/u', $raw)) {
                throw new RuntimeException('口座の入力内容を確認してください。');
            }
            $bankInput[$key] = $raw;
        }

        // 種類だけが選択されたままでも、文字欄がすべて空なら登録済みの口座は残す。
        $version = $_POST['club_bank_version'] ?? '';
        $normalized = array_map(static fn($v) => trim(mb_convert_kana($v, 'rns', 'UTF-8')), $bankInput);
        $hasText = array_filter(array_diff_key($normalized, ['bank_type' => true]), static fn($v) => $v !== '');
        if ($hasText && $version !== hash('sha256', serialize(array_values($bankInput)))) {
            $stmt = $pdo->prepare("SELECT bank_name, bank_branch, COALESCE(bank_type, ''), bank_account, bank_account_holder
                                   FROM clubs WHERE user_id=? FOR UPDATE");
            $stmt->execute([$uid]);
            $saved = $stmt->fetch(PDO::FETCH_NUM);
            if (!$saved || $version !== hash('sha256', serialize($saved))) {
                throw new RuntimeException('マイページを開き直し、最新の口座情報を確認してから保存してください。');
            }
            if (in_array('', $normalized, true) || !in_array($normalized['bank_type'], ['普通', '当座'], true)) {
                throw new RuntimeException('口座を登録・訂正するときは、銀行名、支店名、口座の種類、口座番号、口座名義人をすべて入力してください。');
            }
            if (!preg_match('/^[A-Za-z0-9]{1,32}$/D', $normalized['bank_account'])) {
                throw new RuntimeException('口座番号は英数字32文字以内で入力してください。先頭の0も必要です。');
            }
            foreach (['bank_name', 'bank_branch', 'bank_account_holder'] as $key) {
                if (mb_strlen($normalized[$key], 'UTF-8') > 128) {
                    throw new RuntimeException('銀行名、支店名、口座名義人はそれぞれ128文字以内で入力してください。');
                }
            }
            $bankSet = ', bank_name=?, bank_branch=?, bank_type=?, bank_account=?, bank_account_holder=?';
            $bankValues = array_values($normalized);
        }
