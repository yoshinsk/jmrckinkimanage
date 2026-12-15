<?php
// Path: tests/auth/legacy.config.php → 隔離コピーentry/common/config.php
// 機能: 既存画面を架空DBだけへ接続する。実設定の読み込み/コピーはしない。
// エントラント登録の選択欄だけに使う架空の年度。既存画面は設定を複数回読み込む。
if (!function_exists('get_year_range')) {
    define('SMSC_YEAR_START', 2026);
    define('SMSC_YEAR_END', 2028);
    define('GRADUATION_YEAR_START', 2027);
    define('GRADUATION_YEAR_END', 2030);
    function get_year_range(int $start, int $end): array
    {
        $years = range($start, $end);
        return array_combine($years, $years);
    }
}
return [
    'db'=>['host'=>'db','port'=>3306,'name'=>'jmrckinki_auth_lab','charset'=>'utf8mb4',
        'collation'=>'utf8mb4_general_ci','user'=>'auth_runtime','pass'=>'lab_runtime_only'],
    'features'=>['audit_log'=>true],
    'verification_ttl_minutes'=>60,
    'base_url'=>'/entry/','system_name'=>'JMRC隔離検証',
    'storage_path'=>'/srv/unused-storage','club_portal'=>['allow_event_create'=>false],
    'password_policy'=>[],
];
