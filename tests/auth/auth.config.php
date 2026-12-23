<?php
// Path: tests/auth/auth.config.php
// 機能: network=internalの隔離コンテナ専用設定。実在アカウントの資格情報ではない。
return [
    'temporary_payment_enabled'=>true, // 架空の500円請求・主催承認を試す隔離環境専用。
    'temporary_intake_enabled'=>true, // 架空データの既存Temporary処理だけを検証。本番未設定は停止。
    'club_return_mail_enabled'=>true,
    'club_activity_mail_enabled'=>true,
    'club_refund_amounts_enabled'=>true, // 返金額の入力と相互確認は隔離DBだけで有効にする。
    'club_intake_enabled'=>true, // 架空申請だけ。本番は未設定=停止を維持。
    'club_renewal_open_at'=>[2026=>'2000-01-01 00:00:00.000000',2027=>'2000-01-01 00:00:00.000000'], // 架空年度の動的境界試験専用。実日程は別試験で固定する。
    'staff_invitations_enabled'=>true,
    'staff_role_requests_enabled'=>true, // 架空アカウントのHTTP申請・相互承認だけで使用。本番では未設定=停止。
    'profile_corrections_enabled'=>true,
    'bank_master_enabled'=>true,
    'yucho_import_enabled'=>true,
    'insurance_intents_enabled'=>true,
    'insurance_template'=>'/srv/auth/templates/insurance/sports.security.insurance_form_club.xlsx',
    'license_self_service_enabled'=>true,
    'license_export_enabled'=>true, // 架空データのCSV・権限検証専用。本番は未指定=停止。
    'data_key'=>base64_encode(str_repeat('L',32)), // 隔離環境だけの架空鍵。本番へ転用しない。
    'card_public_url'=>'https://web/manage/card-check.php',
    'db'=>['dsn'=>'mysql:host=db;dbname=jmrckinki_auth_lab;charset=utf8mb4',
        'user'=>'auth_runtime','password'=>'lab_runtime_only'],
    'session'=>['save_path'=>'/srv/sessions','name'=>'PHPSESSID','lifetime'=>2592000,'secure'=>true,'legacy_session_until'=>'2099-01-01T00:00:00Z'],
];
