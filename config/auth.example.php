<?php
// Path: config/auth.example.php
// 機能: Web非公開に配置する認証設定の例。秘密は環境から取得し、既存entry設定を複製しない。
declare(strict_types=1);

return [
    'club_intake_enabled' => getenv('JMRC_CLUB_INTAKE') === '1', // 設定だけでは開放しない。年度日程と開始承認も必要。
    // UTC保存形式。未設定の年度更新は停止。新規・再加入は年度マスターのclub_open_atを使用する。
    'club_renewal_open_at' => [2027 => '2026-12-14 15:00:00.000000'],
    'temporary_payment_enabled' => false, // N74。支払方法の決定と動作確認までは、個人受付やTemporary申請とは別に保留。
    'temporary_intake_enabled' => getenv('JMRC_TEMPORARY_INTAKE') === '1', // L04: General開始とは別。未指定は停止。
    'profile_corrections_enabled' => getenv('JMRC_PROFILE_CORRECTIONS') === '1', // 事務局だけに許可。
    'bank_master_enabled' => getenv('JMRC_BANK_MASTER') === '1', // 事務局の専用権限でのみ変更。
    'staff_invitations_enabled' => getenv('JMRC_STAFF_INVITATIONS') === '1', // 招待メールと本人登録。役職申請も有効なときだけ利用可。
    'staff_role_requests_enabled' => getenv('JMRC_STAFF_ROLE_REQUESTS') === '1', // 未指定は停止。運営者の開始判断とDB権限確認後だけ有効化。
    'yucho_import_enabled' => getenv('JMRC_YUCHO_IMPORT') === '1', // 実口座と用途別口座の対応確認後に有効化。
    'insurance_intents_enabled' => getenv('JMRC_INSURANCE_INTENTS') === '1', // 加入確定ではなく意思受付のみ。
    'insurance_template' => getenv('JMRC_INSURANCE_TEMPLATE') ?: null, // Web非公開の指定Excel原本。
    'license_self_service_enabled' => getenv('JMRC_LICENSE_SELF_SERVICE') === '1', // 既存情報の移行照合後に有効化。
    'license_export_enabled' => getenv('JMRC_LICENSE_EXPORT') === '1', // 書式・対象範囲の確認前は停止。
    'data_key' => getenv('JMRC_PORTAL_DATA_KEY') ?: null, // Base64形式の32バイト鍵。口座情報のAES-GCM保管用。
    'card_public_url' => getenv('JMRC_CARD_PUBLIC_URL') ?: null, // https://gymkinki.com/manage/card-check.php
    'db' => [
        'dsn' => getenv('JMRC_AUTH_DSN'),
        'user' => getenv('JMRC_AUTH_DB_USER'),
        'password' => getenv('JMRC_AUTH_DB_PASSWORD'),
    ],
    'session' => [
        'name' => 'PHPSESSID',
        'save_path' => getenv('JMRC_AUTH_SESSION_PATH'),
        'lifetime' => 2592000,
        'secure' => true,
        'legacy_session_until' => null, // 初回切替時だけUTCの期限を明示。例: 2026-10-29T12:00:00Z。常時許可しない。
    ],
];
