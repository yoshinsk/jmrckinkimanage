# Path: tests/auth/validate_auth.py
# 機能: 既存jmrckinkiの必要なソースだけを隔離コピーし、HTTPS/FPM/MariaDBで認証を検証する。
# 本番接続や既存リポジトリの変更は行わない。実設定/実データをコピーしない。
import hashlib
import argparse
import os
import sys
import json
import shutil
import subprocess
import time
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
LEGACY = ROOT.parent / 'jmrckinki' / 'httpdocs' / 'entry'
NETWORK = 'jmrc-auth-internal-20261027'
LABEL = 'jmrc.auth.lab=true'
NAMES = ['jmrc-auth-web-20261027', 'jmrc-auth-app-20261027', 'jmrc-auth-db-20261027']
BROWSER = 'jmrc-license-browser-20261028'
DB_IMAGE = 'mariadb:10.5.29@sha256:a530aeeefd82f4fa5150f391b6c75462140904780338766f6b03acecb1cca3ce'
SOURCE_FILES = ['index.php','clubregist.php','common/mailer.php','common/entry_readiness.php','common/dirt_trial_fees.php','common/header.php','common/footer.php','common/functions.php','common/db.php','assets/app.css','assets/validation.js',
                'regist.php','assets/regist.js','assets/suggest.js',
                'register_handler.php','mypage.php','update_profile.php','verify.php','reset_handler.php','admin/events.php','club/events.php','entrant/events.php','entrant/entries.php','admin/entry_payment_check.php']


def command(args, data=None, timeout=60, check=True):
    # WSL内から実行するときはネイティブCLIを使い、Windows→WSLへの再接続を繰り返さない。
    if os.name!='nt' and args[:4]==['wsl.exe','-d','Ubuntu','--']:
        args=args[4:]
    result = subprocess.run(args, input=data, capture_output=True, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError(result.stderr.decode(errors='replace')[-5000:])
    return result


def docker(*args, data=None, timeout=60, check=True):
    return command(['wsl.exe','-d','Ubuntu','--','docker',*args],data,timeout,check)


def linux_path(path):
    """WSL内では既にLinuxパスなので再変換しない。Windows実行時だけwslpathで変換する。"""
    return command(['wsl.exe','-d','Ubuntu','--','wslpath','-a',path.as_posix()]).stdout.decode().strip() if os.name=='nt' else path.as_posix()


def db_sql(sql):
    return docker('exec','-i',NAMES[2],'mariadb','-uroot','-plab_root_only',
                  '--default-character-set=utf8mb4','jmrckinki_auth_lab',data=sql.encode())


def validate_fee_receipts():
    """N33の照合を新規の隔離DBと一時表で検証する。開発用の明細さえ永続化しない。"""
    sql = (ROOT/'design/phase2/checks/fee_receipts.sql').read_text(encoding='utf-8')
    fixture = (ROOT/'tests/phase2/fee_receipts.lab-only.sql').read_text(encoding='utf-8')
    # 実際の表にも適用できることを確認。架空の入力を2回読んでも同じ結果となることを検査。
    db_sql('START TRANSACTION READ ONLY;\n'+sql+'\nROLLBACK;')
    rows = db_sql(fixture+'\nSTART TRANSACTION READ ONLY;\n'+sql+'\n'+sql+'\nROLLBACK;').stdout.decode().splitlines()
    assert len(rows)==30 and rows[:15]==rows[15:]
    data = [line.split('\t') for line in rows[1:15]]
    assert [int(row[0]) for row in data]==[*range(1,14),16]
    assert [row[-1] for row in data]==[
        'member_fee','club_fee','club_fee','review_combined','review_joining','review_allocation',
        'review_correction','review_refund','review_date','review_date','review_allocation',
        'review_invoice','review_allocation','member_fee']
    assert data[0][3:5]==['2026-12-31','2027-01-02 09:00:00.000000']
    assert data[1][3]=='2027-01-01' and data[-1][3]=='2026-12-31'
    assert data[8][3]==data[9][3]=='NULL'
    assert sum(int(row[2]) for row in data if row[-1] in ('member_fee','club_fee'))==6000
    print('N33 fee receipt reconciliation PASS',flush=True)


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--database-release-only',action='store_true')
    args=parser.parse_args()
    if not args.database_release_only:
        (ROOT/'tmp/auth_validation.json').unlink(missing_ok=True)
    # 長い検証の途中でソースが変わった場合、未検証の末尾ハッシュを成功証跡として記録しない。
    review_paths=['public/manage/index.php','public/manage/review.php','public/manage/_review-catalog.php',
                  'public/manage/_review-workspace.php','public/manage/assets/review.css',
                  'tests/auth/review_http.php','tests/license/review_browser.cjs',
                  'public/manage/information-preview.php','public/manage/assets/information.css',
                  'src/Content/InformationPreview.php','src/Content/information-catalog.php','src/Content/information-template.php',
                  'tests/auth/information_http.php','tests/license/information_browser.cjs',
                  'src/Operations/PreparationService.php','src/Auth/StaffRoleService.php',
                  'public/manage/preparation.php','public/manage/staff-roles.php','tests/auth/preparation_http.php',
                  'tests/license/preparation_browser.cjs','src/Bank/StrictCsv.php','src/Bank/YuchoCsv.php',
                  'src/Bank/PaymentCoreCsv.php','src/Operations/AccountingReview.php','src/Operations/MaterialsReview.php',
                  'public/manage/accounting-review.php','public/manage/assets/accounting-review.css',
                  'tests/auth/materials_http.php','tests/license/accounting_browser.cjs',
                  'src/Club/ClubContact.php','src/Operations/AccountingPolicy.php','src/Operations/AccountingWorkbook.php',
                  'src/Bank/BankMasterService.php','src/Billing/BillingService.php','src/bootstrap.php',
                  'public/manage/bank-settings.php','public/manage/clubs.php',
                  'src/Operations/AccountingWorkflow.php','public/manage/_accounting-workflow.php','public/manage/bank.php','public/manage/card-check.php','public/manage/card.php','public/manage/clubs.php','public/manage/index.php','public/manage/insurance.php','public/manage/licenses.php','public/manage/temporary-approve.php','public/manage/_office-layout.php','src/Input/TextInput.php','src/Club/ClubIntakePolicy.php','src/Club/ClubRegistrationData.php','src/Club/ClubIntakeService.php','public/manage/club-register.php','public/manage/assets/input-normalization.js','public/manage/assets/club-intake.js','design/phase2/013_club_intake.sql','design/phase2/013_club_fee_profiles_2027.sql','public/manage/_bootstrap.php']
    review_paths+=['src/Profile/EntryProfile.php','src/Club/ClubOperations.php','public/manage/club-finance.php','public/manage/memberships.php','public/manage/billing.php','tests/club/club_operations_http.php','tests/license/club_operations_browser.cjs']
    review_paths+=['tests/club/club_boundary_policy.php','tests/club/club_boundary_http.php']
    review_paths+=['tests/club/club_split_http.php']
    review_paths+=['tests/migration/domain_http.php','tests/migration/domain_checks.py']
    review_paths+=['tests/license/domain_migration_browser.cjs','tests/license/Dockerfile.browser']
    review_paths+=['integration/prepare_entry_navigation.py','integration/prepare_entry_club_bank.py','integration/club_bank_update.php']
    review_paths+=['src/Billing/Eligibility.php','tests/membership/membership_http.php','tests/membership/concurrent_submit.php','tests/billing/billing_http.php','tests/card/card_http.php','tests/license/license_http.php','tests/license/mobile_browser.cjs','tests/auth/auth.config.php','config/auth.example.php']
    review_paths+=['tests/license/member_browser.cjs','tests/auth/dirt_integration.php']
    review_paths+=['src/Club/ClubFeePolicy.php','src/Club/ClubReviewClosure.php','src/Club/ClubRegistrationData.php','tests/club/club_closure_http.php','tests/license/club_intake_browser.cjs','design/phase2/014_club_review_closure.sql','src/Club/ClubRoster.php','src/Club/roster2026.php','design/phase2/019_club_review_events.sql']
    review_paths+=['tests/club/concurrent_closure.php']
    review_paths+=['src/License/LicenseTypes.php','src/License/LicenseService.php','src/License/LicenseMigration.php','src/License/LicenseExport.php','src/Card/CardService.php','public/manage/license-export.php','public/manage/assets/licenses.css','design/phase2/015_license_details.sql','tests/license/m2_http.php']
    review_paths+=['design/phase2/016_license_registered_name.sql','scripts/LicenseNamesDatabase.php']
    review_paths+=['design/phase2/017_regular_organization_fees_2027.sql','scripts/OrganizationFeesDatabase.php','scripts/SupportingFeesDatabase.php','design/phase2/018_supporting_organization_fees_2027.sql','src/Club/ClubService.php']
    review_paths+=['src/Club/ClubRenewalPayment.php','design/phase2/020_club_joining_charges.sql','tests/club/club_joining_http.php','scripts/ClubJoiningDatabase.php']
    review_paths+=['tests/club/concurrent_split.php']
    review_paths+=['tests/club/concurrent_identity.php']
    review_paths+=['src/Profile/ClubMemberView.php']
    review_paths+=['src/Club/ClubDuties.php','tests/club/club_duties_http.php','tests/auth/seed.php','tests/auth/run_http.php']
    review_paths+=['tests/club/club_readiness_http.php','tests/club/club_refund_http.php','design/phase2/024_club_refund_accounts.sql','src/Club/ClubRefundAccount.php','public/manage/club-refund.php']
    review_paths+=['design/phase2/031_club_organization_annual_2027.sql']
    review_paths+=['design/phase2/033_club_fee_parts.sql','src/Club/ClubFeeParts.php','public/manage/club-fee-parts.php']
    review_paths+=['design/phase2/032_registered_organization_fees_2027.sql']
    review_paths+=['design/phase2/030_general_independent.sql','tests/license/registered_name_http.php']
    review_paths+=['src/Profile/MemberProfile.php','design/phase2/029_member_profiles.sql','tests/auth/preparation_http.php']
    review_paths+=['design/phase2/028_general_fee_2027.sql','tests/billing/member_opening.lab.php']
    review_paths+=['design/phase2/027_club_office_records.sql','src/Club/ClubOfficeRecords.php']
    review_paths+=['design/phase2/025_club_refund_reviews.sql','design/phase2/026_club_refund_followup.sql','src/Mail/ClubReturnNotice.php','src/Mail/ClubActivityMail.php','src/Mail/ClubMailResend.php', 'public/manage/_club-mail-history.php', 'public/manage/club-mail-resend.php']
    review_paths+=['tests/auth/review_members_xlsx.php']
    review_paths+=['design/phase2/021_club_identity.sql','scripts/ClubIdentityDatabase.php','scripts/club_identity_database.php','tests/club/identity_database.php','tests/club/club_identity_http.php']
    review_paths+=['src/Auth/StaffInvitations.php','tests/auth/staff_browser.cjs','public/manage/staff-invite.php','public/manage/assets/staff-invite.js',
                   'design/phase2/staff_runtime_permissions.json','design/phase2/022_staff_role_changes.sql','design/phase2/023_staff_invitations.sql','tests/auth/staff_changes.php']
    review_paths+=['tests/auth/entry_help.cjs','public/manage/assets/operation-help.js','public/manage/assets/operation-help.css']
    review_paths+=['design/phase2/checks/fee_receipts.sql','tests/phase2/fee_receipts.lab-only.sql']
    review_inputs={name:hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in review_paths}
    context = ROOT/'tmp'/('auth_lab_'+str(time.time_ns()))
    context.mkdir(parents=True)
    for folder in ['site/entry/common','site/manage','src','tests']:
        (context/folder).mkdir(parents=True,exist_ok=True)
    sources = {}
    for relative in SOURCE_FILES:
        source = LEGACY/relative
        sources[relative] = hashlib.sha256(source.read_bytes()).hexdigest()
        destination = context/'site/entry'/relative
        destination.parent.mkdir(parents=True,exist_ok=True)
        shutil.copyfile(source,destination)
    # adapter差替え元もハッシュだけ記録。パスワード入りの既存configは一切読み込まない。
    for relative in ['login.php','logout.php','common/auth.php','common/csrf.php']:
        sources[relative] = hashlib.sha256((LEGACY/relative).read_bytes()).hexdigest()
    for source in (ROOT/'integration/jmrckinki').rglob('*.php'):
        shutil.copyfile(source,context/'site/entry'/source.relative_to(ROOT/'integration/jmrckinki'))
    import runpy
    runpy.run_path(str(ROOT/'integration/prepare_entry_billing.py'))['prepare'](context/'site/entry')
    runpy.run_path(str(ROOT/'integration/prepare_entry_registration.py'))['prepare'](context/'site/entry')
    runpy.run_path(str(ROOT/'integration/prepare_entry_navigation.py'))['prepare'](context/'site/entry')
    runpy.run_path(str(ROOT/'integration/prepare_entry_club_bank.py'))['prepare'](context/'site/entry')
    for source in (ROOT/'public/manage').glob('*.php'):
        shutil.copyfile(source,context/'site/manage'/source.name)
    shutil.copytree(ROOT/'public/manage/assets',context/'site/manage/assets')
    for source in (ROOT/'src').rglob('*.php'):
        target=context/'src'/source.relative_to(ROOT/'src')
        target.parent.mkdir(parents=True,exist_ok=True)
        shutil.copyfile(source,target)
    for name in ['run_http.php','seed.php','registration_http.php','club_bank_http.php','dashboard_http.php','member_layout_http.php','review_http.php','review_members_xlsx.php','information_http.php','answer_rules.php','confirmed_answers.php','staff_changes.php','database_answers.php','preparation_http.php','editor_http.php','dirt_integration.php','followup_answers.php','materials_http.php','accounting_answers.php']:
        shutil.copyfile(ROOT/'tests/auth'/name,context/'tests'/name)
    shutil.copyfile(ROOT/'design/phase2/staff_permissions.sql',context/'tests/staff_permissions.sql')
    shutil.copyfile(ROOT/'design/phase2/011_license_declarations.sql',context/'tests/011_license_declarations.sql')
    shutil.copyfile(ROOT/'scripts/ConfirmedAnswersDatabase.php',context/'tests/ConfirmedAnswersDatabase.php')
    shutil.copyfile(ROOT/'scripts/EditorDraftDatabase.php',context/'tests/EditorDraftDatabase.php')
    shutil.copyfile(ROOT/'tests/auth/editor_database.php',context/'tests/editor_database.php')
    shutil.copyfile(ROOT/'design/phase2/012_editor_drafts.sql',context/'tests/012_editor_drafts.sql')
    shutil.copyfile(ROOT/'design/phase2/013_club_fee_profiles_2027.sql',context/'tests/013_club_fee_profiles_2027.sql')
    shutil.copyfile(ROOT/'scripts/confirmed_answers_database.php',context/'tests/confirmed_answers_database.php')
    for source in (ROOT/'tests/membership').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/billing').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/club').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    shutil.copyfile(ROOT/'tests/migration/domain_http.php',context/'tests/domain_http.php')
    for source in (ROOT/'tests/card').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/license').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/insurance').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/bank').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/bank_master').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    for source in (ROOT/'tests/profile').glob('*.php'):
        shutil.copyfile(source,context/'tests'/source.name)
    shutil.copyfile(ROOT/'design/phase2/2027_registration_calendar.proposal.sql',context/'tests/registration_calendar.sql')
    shutil.copytree(ROOT/'templates',context/'templates')
    (context/'scripts').mkdir()
    shutil.copyfile(ROOT/'scripts/ClubJoiningDatabase.php',context/'tests/ClubJoiningDatabase.php')
    for name in ['ClubIdentityDatabase.php','club_identity_database.php']:
        shutil.copyfile(ROOT/'scripts'/name,context/'tests'/name)
    shutil.copyfile(ROOT/'design/phase2/021_club_identity.sql',context/'tests/021_club_identity.sql')
    shutil.copyfile(ROOT/'design/phase2/020_club_joining_charges.sql',context/'tests/020_club_joining_charges.sql')
    shutil.copyfile(ROOT/'scripts/license_migrate.php',context/'scripts/license_migrate.php')
    shutil.copyfile(ROOT/'tests/auth/identity.php',context/'site/entry/identity.php')
    shutil.copyfile(ROOT/'tests/auth/identity.php',context/'site/manage/identity.php')
    shutil.copyfile(ROOT/'tests/auth/permission.php',context/'site/manage/permission.php')
    (context/'site/entry/common/mailer.php').write_text("""<?php
// 隔離コンテナ専用の受信箱。外部へ送信せず、招待とクラブの通知について架空の宛先と差出人を確認する。
function send_mail(...$args): bool {
    // 再送は本人だけに1通。テストの受信箱を通常の通知と分ける。
    if(str_starts_with($args[1]??'','【再送】')){
        if(isset($args[3]['bcc'])||isset($args[3]['cc'])||$args[0]==='support@jmrc-kinki.com'){return false;}
        return file_put_contents('/tmp/lab-resends',json_encode(array_slice($args,0,3)).PHP_EOL,FILE_APPEND|LOCK_EX)!==false;
    }
    if(str_contains($args[1]??'','クラブ登録の訂正のお願い')){
        if(str_contains($args[2],'JAF番号')||!str_contains($args[2],'https://jmrc-kinki.com/manage/club-register.php?id=')
            ||$args[3]['reply_to_email']!=='support@jmrc-kinki.com'||$args[3]['from_email']!=='portal@jmrc-kinki.com'){return false;}
        return str_starts_with($args[1],'【控え】') ? $args[0]==='support@jmrc-kinki.com' : $args[0]!=='support@jmrc-kinki.com';
    }
    if(str_contains($args[1]??'','JMRC近畿 クラブ登録の')){
        if($args[3]['reply_to_email']!=='support@jmrc-kinki.com'||$args[3]['from_email']!=='portal@jmrc-kinki.com'
            ||str_starts_with($args[1],'【控え】')!==($args[0]==='support@jmrc-kinki.com')
            ||!str_contains($args[2],'https://jmrc-kinki.com/manage/')||str_contains($args[2],'架空')){return false;}
        return file_put_contents('/tmp/lab-club-notices',json_encode(array_slice($args,0,3)).PHP_EOL,FILE_APPEND|LOCK_EX)!==false;
    }
    // 役職通知は外部へ出さず、招待の本文やパスワードを記録しない専用の受信箱で検査する。
    if(str_starts_with($args[1]??'','【承認依頼】')||str_starts_with($args[1]??'','【承認完了】')){
        if(!str_ends_with($args[0],'@example.invalid')||$args[3]['from_email']!=='system@jmrc-kinki.com'
            ||$args[3]['reply_to_email']!=='system@jmrc-kinki.com'||isset($args[3]['cc'])||isset($args[3]['bcc'])){return false;}
        return file_put_contents('/tmp/lab-role-notices',json_encode(array_slice($args,0,3)).PHP_EOL,FILE_APPEND|LOCK_EX)!==false;
    }
    if (($args[1]??'')!=='JMRC近畿ポータルの担当者登録') { return true; }
    if ($args[0]!=='new-staff@example.invalid' || $args[3]['from_email']!=='system@jmrc-kinki.com'
        || $args[3]['reply_to_email']!=='system@jmrc-kinki.com') { return false; }
    return file_put_contents('/tmp/lab-staff-message',$args[2],LOCK_EX)!==false;
}
""",encoding='utf-8')
    shutil.copyfile(ROOT/'tests/auth/legacy.config.php',context/'site/entry/common/config.php')
    for name in ['auth.config.php','nginx.conf','Dockerfile.php','Dockerfile.nginx']:
        shutil.copyfile(ROOT/'tests/auth'/name,context/name)
    linux=linux_path(context)
    # 検証専用証明書。実ドメインの秘密鍵・証明書は使わない。
    command(['wsl.exe','-d','Ubuntu','--','openssl','req','-x509','-newkey','rsa:2048','-nodes',
             '-keyout',linux+'/tls.key','-out',linux+'/tls.crt','-days','1',
             '-subj','/CN=web','-addext','subjectAltName=DNS:web,DNS:jmrc-kinki.com,DNS:gymkinki.com'])
    print('Building isolated PHP-FPM and nginx images',flush=True)
    docker('build','-f',linux+'/Dockerfile.php','-t','jmrc-auth-php:20261027',linux,timeout=300)
    docker('build','-f',linux+'/Dockerfile.nginx','-t','jmrc-auth-nginx:20261027',linux,timeout=180)
    browser_context=linux_path((ROOT/'tests/license'))
    docker('build','-f',browser_context+'/Dockerfile.browser','-t','jmrc-license-browser:20261028',browser_context,timeout=600)
    created=[]
    network_created=False
    try:
        docker('network','create','--internal','--label',LABEL,NETWORK)
        network_created=True
        docker('run','--detach','--name',NAMES[2],'--label',LABEL,'--network',NETWORK,'--network-alias','db',
               '--memory','768m','--cpus','1','--tmpfs','/var/lib/mysql:rw,size=512m',
               '-e','MARIADB_ROOT_PASSWORD=lab_root_only','-e','MARIADB_DATABASE=jmrckinki_auth_lab',DB_IMAGE)
        created.append(NAMES[2])
        for _ in range(60):
            logs=docker('logs',NAMES[2],check=False)
            ready=b'MariaDB init process done. Ready for start up.' in logs.stdout
            ping=docker('exec',NAMES[2],'mariadb-admin','-uroot','-plab_root_only','ping',check=False)
            if ready and ping.returncode==0:
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('MariaDB startup timed out')
        db_sql((ROOT/'tests/phase2/legacy_schema.sql').read_text(encoding='utf-8'))
        # 最新entryが参照する表示名だけを架空DBへ追加。本番DB・受付設定には接続しない。
        db_sql('ALTER TABLE jmrc_events ADD COLUMN event_name VARCHAR(255) NULL DEFAULT NULL;')
        db_sql((ROOT/'design/phase2/001_portal_schema.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/002_confirmed_membership_rules.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/003_membership_billing.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/004_club_registration.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/005_general_cards.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/006_license_management.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/007_insurance_intents.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/008_yucho_import.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/009_bank_master_management.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/010_profile_corrections.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/011_license_declarations.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/012_editor_drafts.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/013_club_intake.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/014_club_review_closure.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/019_club_review_events.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/024_club_refund_accounts.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/025_club_refund_reviews.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/020_club_joining_charges.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/026_club_refund_followup.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/027_club_office_records.sql').read_text(encoding='utf-8'))
        # M5。入口を開かず料金だけ準備し、二回適用、年度境界、既存設定の保全と復元を確認する。
        rule=(ROOT/'design/phase2/028_general_fee_2027.sql').read_text(encoding='utf-8')
        trial=db_sql("""START TRANSACTION;
          INSERT INTO portal_years(year,valid_from,valid_until,club_open_at,club_close_at,staff_open_at,member_self_open_at,source_mode,policy_version)
          VALUES(2027,'2026-12-31 15:00:00','2027-12-31 15:00:00','2026-12-01','2027-03-31','2026-12-01','2026-12-31 15:00:00','shadow','trial');
          """+rule+rule+"""
          SELECT COUNT(*),MIN(amount_yen),MIN(charge_unit),MIN(enabled),MIN(valid_from<='2026-12-31 14:59:59.999999'),
            MIN(valid_from='2026-12-31 15:00:00'),MIN(valid_until='2027-12-31 15:00:00') FROM portal_fee_rules WHERE year=2027;
          UPDATE portal_fee_rules SET enabled=0 WHERE year=2027;
          """+rule+"""SELECT COUNT(*),SUM(enabled) FROM portal_fee_rules WHERE year=2027;
          ROLLBACK;
          SELECT COUNT(*) FROM portal_fee_rules WHERE year=2027;""")
        assert trial.stdout.decode().splitlines()[1::2]==['1\t2000\tyear\t1\t0\t1\t1','1\t0','0'],trial.stdout
        print('M5 2027 fee and rollback PASS',flush=True)
        db_sql((ROOT/'design/phase2/029_member_profiles.sql').read_text(encoding='utf-8'))
        validate_fee_receipts()
        db_sql((ROOT/'design/phase2/015_license_details.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/016_license_registered_name.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/030_general_independent.sql').read_text(encoding='utf-8'))
        db_sql("CREATE TABLE email_verifications(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,purpose VARCHAR(32),token CHAR(64),email VARCHAR(255),expires_at DATETIME,consumed TINYINT NOT NULL DEFAULT 0);")
        db_sql("CREATE USER 'lab_fixture'@'%' IDENTIFIED BY 'lab_fixture_only';"
               "GRANT ALL ON jmrckinki_auth_lab.* TO 'lab_fixture'@'%';"
               "CREATE USER 'auth_runtime'@'%' IDENTIFIED BY 'lab_runtime_only';"
               "GRANT SELECT ON jmrckinki_auth_lab.* TO 'auth_runtime'@'%';"
               "GRANT INSERT ON jmrckinki_auth_lab.portal_audit_events TO 'auth_runtime'@'%';"
               "GRANT INSERT ON jmrckinki_auth_lab.audit_logs TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_member_profiles TO 'auth_runtime'@'%';")
        # 申請/承認サービスに必要なDMLだけを追加。DDL・他人の識別番号更新は許可しない。
        # General申請で必要な3列に限定し、申告済みの種別を上書きさせない。
        db_sql("GRANT INSERT(membership_id,competition_type,official_type) ON jmrckinki_auth_lab.portal_membership_declarations TO 'auth_runtime'@'%';")
        for table in ['portal_applications','portal_memberships','portal_affiliations','portal_invoices','portal_invoice_lines','portal_membership_charges','portal_payments','portal_allocations','portal_club_years','portal_club_charges']:
            db_sql(f"GRANT INSERT,UPDATE ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT,UPDATE ON jmrckinki_auth_lab.portal_editor_drafts TO 'auth_runtime'@'%';GRANT INSERT ON jmrckinki_auth_lab.portal_editor_revisions TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT,UPDATE (account_cipher,confirmed_at,requested_by,requested_at) ON jmrckinki_auth_lab.portal_club_refund_accounts TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_club_refund_reviews TO 'auth_runtime'@'%';")
        for table in ('portal_refund_revisions','portal_refund_shortfalls'):
            db_sql(f"GRANT INSERT ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT(payment_id,amount_yen,requested_by,reason),UPDATE(status,paid_at,row_version,confirmed_by) ON jmrckinki_auth_lab.portal_refunds TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_club_joining_charges TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_outbox TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_clubs TO 'auth_runtime'@'%';GRANT INSERT,UPDATE ON jmrckinki_auth_lab.portal_club_intakes TO 'auth_runtime'@'%';GRANT INSERT ON jmrckinki_auth_lab.portal_club_intake_revisions TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_club_intake_closures TO 'auth_runtime'@'%';")
        for table in ['portal_member_numbers','portal_card_tokens']:
            db_sql(f"GRANT INSERT,UPDATE ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        for table in ['portal_identifiers','portal_license_claims','portal_license_details']:
            db_sql(f"GRANT INSERT,UPDATE ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        for table in ['portal_identifier_revisions','portal_license_migrations']:
            db_sql(f"GRANT INSERT ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT,UPDATE ON jmrckinki_auth_lab.portal_insurance_requests TO 'auth_runtime'@'%';")
        for table in ['portal_insurance_exports','portal_insurance_export_items']:
            db_sql(f"GRANT INSERT ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        for table in ['portal_bank_imports','portal_yucho_rows']:
            db_sql(f"GRANT INSERT,UPDATE ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        db_sql("GRANT UPDATE(dedup_key_check) ON jmrckinki_auth_lab.portal_bank_sources TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_yucho_import_rows TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT,UPDATE ON jmrckinki_auth_lab.portal_bank_accounts TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_bank_sources TO 'auth_runtime'@'%';")
        db_sql("GRANT UPDATE(display_name,enabled,row_version,updated_by,updated_at) ON jmrckinki_auth_lab.portal_bank_sources TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT,UPDATE,DELETE ON jmrckinki_auth_lab.portal_bank_source_accounts TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_bank_master_changes TO 'auth_runtime'@'%';")
        db_sql("GRANT UPDATE(last_name,first_name,birthday,row_version) ON jmrckinki_auth_lab.portal_profiles TO 'auth_runtime'@'%';")
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_profile_changes TO 'auth_runtime'@'%';")
        # 役職と招待は本番と同じ追加列に限定する。旧エントリー専用の書込権限は別に与える。
        for script in ['022_staff_role_changes.sql','023_staff_invitations.sql']:
            db_sql((ROOT/'design/phase2'/script).read_text(encoding='utf-8'))
        staff_rights=json.loads((ROOT/'design/phase2/staff_runtime_permissions.json').read_text(encoding='utf-8'))
        for table,rights in staff_rights.items():
            for privilege,columns in rights.items():
                db_sql(f"GRANT {privilege} ({columns}) ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        for table in ['users','entrants','clubs','jmrc_annual_memberships','email_verifications','portal_account_controls']:
            db_sql(f"GRANT INSERT,UPDATE,DELETE ON jmrckinki_auth_lab.{table} TO 'auth_runtime'@'%';")
        for name,alias,image in [(NAMES[1],'app','jmrc-auth-php:20261027'),(NAMES[0],'web','jmrc-auth-nginx:20261027')]:
            domain_aliases=['--network-alias','jmrc-kinki.com','--network-alias','gymkinki.com'] if alias=='web' else []
            docker('run','--detach','--name',name,'--label',LABEL,'--network',NETWORK,'--network-alias',alias,
                   *domain_aliases,'--memory','256m','--cpus','1',image)
            created.append(name)
        db_sql('CREATE DATABASE jmrckinki_answers_lab CHARACTER SET utf8mb4; USE jmrckinki_answers_lab;'+(ROOT/'tests/phase2/legacy_schema.sql').read_text(encoding='utf-8')+(ROOT/'design/phase2/001_portal_schema.sql').read_text(encoding='utf-8'))
        db_sql("GRANT ALL ON jmrckinki_answers_lab.* TO 'lab_fixture'@'%';")
        database_release=json.loads(docker('exec',NAMES[1],'php','/srv/tests/database_answers.php').stdout)
        db_sql("CREATE DATABASE jmrckinki_editor_lab CHARACTER SET utf8mb4;CREATE TABLE jmrckinki_editor_lab.users(id BIGINT UNSIGNED PRIMARY KEY);CREATE USER 'editor_runtime'@'%' IDENTIFIED BY 'lab_editor_only';GRANT SELECT ON jmrckinki_editor_lab.* TO 'editor_runtime'@'%';")
        editor_release=json.loads(docker('exec',NAMES[1],'php','/srv/tests/editor_database.php').stdout)
        joining_release=json.loads(docker('exec',NAMES[1],'php','/srv/tests/joining_database.php').stdout)
        identity_release=json.loads(docker('exec',NAMES[1],'php','/srv/tests/identity_database.php').stdout)
        if args.database_release_only:
            paths=['scripts/ConfirmedAnswersDatabase.php','scripts/confirmed_answers_database.php',
                   'design/phase2/011_license_declarations.sql','design/phase2/staff_permissions.sql',
                   'tests/auth/database_answers.php']
            result={**database_release,'sha256':{p:hashlib.sha256((ROOT/p).read_bytes()).hexdigest() for p in paths}}
            (ROOT/'tmp/database_answers_validation.json').write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding='utf-8')
            print(json.dumps({'status':'PASS','database_release_cases':len(result['cases'])}),flush=True)
            return
        print('Linting PHP and preparing synthetic identities',flush=True)
        lint=docker('exec',NAMES[1],'sh','-c',r"find /srv/auth /srv/web /srv/tests -name '*.php' -exec php -l {} \;")
        if b'Errors parsing' in lint.stdout or b'Fatal error' in lint.stderr:
            raise RuntimeError(lint.stdout.decode()+lint.stderr.decode())
        docker('exec',NAMES[1],'php','/srv/tests/seed.php')
        docker('exec',NAMES[1],'php','/srv/tests/membership_seed.php')
        docker('exec',NAMES[1],'php','/srv/tests/club_seed.php')
        db_sql((ROOT/'design/phase2/013_club_fee_profiles_2027.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/017_regular_organization_fees_2027.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/018_supporting_organization_fees_2027.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/031_club_organization_annual_2027.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/033_club_fee_parts.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/032_registered_organization_fees_2027.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/billing_permissions.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/club_permissions.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/license_permissions.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/insurance_permissions.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/profile_permissions.sql').read_text(encoding='utf-8'))
        db_sql((ROOT/'design/phase2/bank_master_permissions.sql').read_text(encoding='utf-8'))
        db_sql("GRANT INSERT ON jmrckinki_auth_lab.portal_club_review_events TO 'auth_runtime'@'%';")
        nginx=docker('exec',NAMES[0],'nginx','-t')
        assert b'successful' in nginx.stderr
        print('Testing login, logout and permission boundaries over HTTPS',flush=True)
        result=docker('exec','--user','www-data',NAMES[1],'php','/srv/tests/run_http.php',timeout=180)
        boundary=docker('exec','-i','--user','www-data',NAMES[1],'php',data=(ROOT/'tests/billing/member_opening.lab.php').read_bytes())
        assert boundary.stdout.count(b'PASS')==6,boundary.stdout
        print('Member opening boundaries PASS 6',flush=True)
        report=json.loads(result.stdout)
        split=json.loads(docker('exec',NAMES[1],'php','/srv/tests/club_split_http.php',timeout=60).stdout)
        report['club_split_validation']=split
        report['cases'].extend(split['cases'])
        staff=json.loads(docker('run','--rm','-i','--init','--network',NETWORK,'--label',LABEL,'--memory','1024m',
            '--shm-size','512m','jmrc-license-browser:20261028','node','-',data=(ROOT/'tests/auth/staff_browser.cjs').read_bytes(),timeout=90).stdout)
        report['staff_browser_validation']=staff
        print('Staff mobile PASS',len(staff['cases']),flush=True)
        entry_help=json.loads(docker('run','--rm','-i','--init','--network',NETWORK,'--label',LABEL,'--memory','1024m',
            '--shm-size','512m','jmrc-license-browser:20261028','node','-',data=(ROOT/'tests/auth/entry_help.cjs').read_bytes(),timeout=120).stdout)
        report['entry_help_validation']=entry_help
        print('Entry help PASS',entry_help,flush=True)
        migration=runpy.run_path(str(ROOT/'tests/migration/domain_checks.py'))['validate'](docker,NAMES,db_sql)
        report['domain_migration_validation']=migration
        report['editor_database_validation']=editor_release
        report['joining_database_validation']=joining_release
        report['club_identity_database_validation']=identity_release
        # Pleskのclear_env相当で環境変数なしの既定パスも検証する。隔離コンテナ内だけのsymlink。
        fallback='/var/www/vhosts/gymkinki.com/private/jmrc-portal'
        docker('exec',NAMES[1],'mkdir','-p',fallback)
        docker('exec',NAMES[1],'ln','-s','/srv/auth',fallback+'/current')
        docker('exec',NAMES[1],'ln','-s','/srv/private/auth.config.php',fallback+'/auth.config.php')
        fallback_cases=[]
        for path in ['/srv/web/manage/_bootstrap.php','/srv/web/entry/common/auth.php','/srv/web/manage/card-verify.php']:
            code="$_SERVER['REQUEST_METHOD']='POST';$_POST['token']=str_repeat('0',64);require "+json.dumps(path)+";"
            if not path.endswith('card-verify.php'):
                code+="echo 'BOOTSTRAP_OK';"
            out=docker('exec','-i','--user','www-data',NAMES[1],'env','-u','JMRC_AUTH_BOOTSTRAP','-u','JMRC_AUTH_CONFIG','php',data=('<?php '+code).encode())
            expected=b'{"active":false}' if path.endswith('card-verify.php') else b'BOOTSTRAP_OK'
            assert out.stdout==expected and not out.stderr,path
            fallback_cases.append({'case':'環境変数なしの既定パス '+path.rsplit('/',1)[-1],'result':'PASS'})
        report['production_bootstrap_validation']={'status':'PASS','cases':fallback_cases}

        insurance_artifacts=ROOT/'tmp/insurance_validation'
        insurance_artifacts.mkdir(exist_ok=True)
        insurance_linux=linux_path(insurance_artifacts)
        for name in ['insurance-preview.xlsx','insurance-preview-24.xlsx','insurance-formula.xlsx']:
            docker('cp',NAMES[1]+':/tmp/'+name,insurance_linux+'/'+name)
        insurance_check=command([sys.executable,str(ROOT/'tests/insurance/verify_workbook.py')],timeout=60)
        report['insurance_workbook_validation']=json.loads(insurance_check.stdout)
        qr_fixtures=report.pop('card_qr_fixtures')
        # Linux側にNodeを追加せず、検証済みブラウザー用イメージで純粋なQR検査を行う。
        qr_args=['node',str(ROOT/'tests/card/verify_qr.cjs')] if os.name=='nt' else ['docker','run','--rm','-i','--network','none','-v',ROOT.as_posix()+':/srv/auth:ro','jmrc-license-browser:20261028','node','/srv/auth/tests/card/verify_qr.cjs']
        qr=command(qr_args,data=json.dumps(qr_fixtures).encode(),timeout=60)
        report['qr_client_validation']=json.loads(qr.stdout)
        print('Testing club intake, shared normalization and renewal candidates',flush=True)
        calendar=json.loads(db_sql("SELECT JSON_OBJECT('source_mode',source_mode,'club_open_at',club_open_at,'club_close_at',club_close_at) FROM portal_years WHERE year=2027").stdout.splitlines()[-1])
        db_sql("UPDATE portal_years SET source_mode='shadow',club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 40 DAY WHERE year=2027")
        name='jmrc-club-intake-browser-20261116'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m','jmrc-license-browser:20261028','node','club_intake_browser.cjs')
        created.append(name)
        for _ in range(360):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                artifacts=ROOT/'tmp/club_intake_20261116/browser';artifacts.mkdir(parents=True,exist_ok=True)
                dest=linux_path(artifacts)
                docker('cp',name+':/artifacts/.',dest)
                if state['State']['ExitCode']!=0:raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2000:])
                break
            time.sleep(.5)
        else:raise RuntimeError('Club intake browser timed out')
        report['club_intake_browser_validation']=json.loads(docker('logs',name).stdout)
        print('Testing club payments, approvals and legacy profile reuse',flush=True)
        name='jmrc-club-operations-active-20261116'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m','jmrc-license-browser:20261028','node','club_operations_browser.cjs')
        created.append(name)
        for _ in range(480):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                artifacts=ROOT/'tmp/club_operations_20261116/browser';artifacts.mkdir(parents=True,exist_ok=True)
                dest=linux_path(artifacts)
                docker('cp',name+':/artifacts/.',dest)
                if state['State']['ExitCode']!=0:raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2000:])
                break
            time.sleep(.5)
        else:raise RuntimeError('Club operations browser timed out')
        report['club_operations_browser_validation']=json.loads(docker('logs',name).stdout)
        # 本番ではなく、上で変更した使い捨てDBの年度設定だけを元へ戻す。
        db_sql("UPDATE portal_years SET "+','.join(k+'='+"'"+v+"'" for k,v in calendar.items())+" WHERE year=2027")
        docker('exec',NAMES[1],'php','/srv/tests/mobile_seed.php')
        docker('run','--detach','--init','--name',BROWSER,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m','jmrc-license-browser:20261028')
        created.append(BROWSER)
        for _ in range(240):
            state=json.loads(docker('inspect',BROWSER).stdout)[0]
            if not state['State']['Running']:
                if state['State']['ExitCode']!=0:
                    failure_artifacts=ROOT/'tmp/mobile_failure'
                    failure_artifacts.mkdir(exist_ok=True)
                    failure_linux=linux_path(failure_artifacts)
                    docker('cp',BROWSER+':/artifacts/.',failure_linux,check=False)
                    raise RuntimeError(docker('logs',BROWSER,check=False).stderr.decode(errors='replace')[-2000:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Mobile browser timed out')
        report['mobile_browser_validation']=json.loads(docker('logs',BROWSER).stdout)
        artifacts=ROOT/'tmp/mobile_validation'
        artifacts.mkdir(exist_ok=True)
        artifact_linux=linux_path(artifacts)
        docker('cp',BROWSER+':/artifacts/.',artifact_linux)
        # 通常設定と本番相当の保留設定を同じ隔離環境で描画する。後者は全業務試験の終了後だけに適用。
        dashboard_reports=[]
        member_reports=[]
        for hold in [False,True]:
            if hold:
                db_sql("UPDATE portal_years SET source_mode='shadow'")
                config_code="""<?php
rename('/srv/private/auth.config.php','/srv/private/dashboard-active.config.php');
file_put_contents('/srv/private/auth.config.php', "<?php return array_replace(require '/srv/private/dashboard-active.config.php', ['temporary_intake_enabled'=>false,'club_intake_enabled'=>false,'license_self_service_enabled'=>false,'license_export_enabled'=>false,'insurance_intents_enabled'=>false,'yucho_import_enabled'=>false,'staff_role_requests_enabled'=>false,'deployment_notice'=>'初回導入の確認中です。会員登録・保険・入金の受付は開始していません。']);");
"""
                docker('exec','-i',NAMES[1],'php',data=config_code.encode())
            name='jmrc-dashboard-'+('hold' if hold else 'active')+'-20261030'
            docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
                   '-e','DASHBOARD_HOLD='+('1' if hold else '0'),'jmrc-license-browser:20261028','node','dashboard_browser.cjs')
            created.append(name)
            for _ in range(240):
                state=json.loads(docker('inspect',name).stdout)[0]
                if not state['State']['Running']:
                    docker('cp',name+':/artifacts/.',artifact_linux)
                    if state['State']['ExitCode']!=0:
                        raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2000:])
                    break
                time.sleep(0.5)
            else:
                raise RuntimeError('Dashboard browser timed out')
            dashboard_reports.append(json.loads(docker('logs',name).stdout))
            print('Testing membership/billing layout: '+('hold' if hold else 'active'),flush=True)
            name='jmrc-member-'+('hold' if hold else 'active')+'-20261030'
            docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
                   '-e','MEMBER_HOLD='+('1' if hold else '0'),'jmrc-license-browser:20261028','node','member_browser.cjs')
            created.append(name)
            for _ in range(360):
                state=json.loads(docker('inspect',name).stdout)[0]
                if not state['State']['Running']:
                    docker('cp',name+':/artifacts/.',artifact_linux)
                    if state['State']['ExitCode']!=0:
                        raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2000:])
                    break
                time.sleep(0.5)
            else:
                raise RuntimeError('Member browser timed out')
            member_reports.append(json.loads(docker('logs',name).stdout))
        name='jmrc-club-operations-held-20261116'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m','-e','CLUB_OPERATIONS_HOLD=1','jmrc-license-browser:20261028','node','club_operations_browser.cjs')
        created.append(name)
        for _ in range(360):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                if state['State']['ExitCode']!=0:raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2000:])
                break
            time.sleep(.5)
        else:raise RuntimeError('Held club operations browser timed out')
        report['club_operations_held_browser_validation']=json.loads(docker('logs',name).stdout)
        report['dashboard_browser_validation']={'status':'PASS','cases':[case for result in dashboard_reports for case in result['cases']],
                                                'browsers':dashboard_reports[0]['browsers'],'hold_javascript_disabled':True}
        report['member_browser_validation']={'status':'PASS','cases':[case for result in member_reports for case in result['cases']],
                                             'browsers':member_reports[0]['browsers'],'javascript_disabled':True}
        # 隔離DBの架空会員60を未更新に戻し、候補あり/再申請中の除外を実画面で確認する。
        # 全業務試験後の使い捨てDBだけが対象。本番設定・本番データは読み込まない。
        db_sql(f"UPDATE portal_applications a JOIN portal_memberships m ON m.application_id=a.id SET a.status='rejected' WHERE m.user_id=60 AND m.year>{datetime.now(timezone.utc).year-2}")
        name='jmrc-office-layout-20261030'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
               'jmrc-license-browser:20261028','node','office_browser.cjs')
        created.append(name)
        for _ in range(360):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                docker('cp',name+':/artifacts/.',artifact_linux)
                if state['State']['ExitCode']!=0:
                    raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2000:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Office browser timed out')
        report['office_browser_validation']=json.loads(docker('logs',name).stdout)
        print('Testing office review workspace: 24 screens and independent fictional workflows',flush=True)
        name='jmrc-review-workspace-20261030'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
               'jmrc-license-browser:20261028','node','review_browser.cjs')
        created.append(name)
        for _ in range(480):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                docker('cp',name+':/artifacts/.',artifact_linux)
                if state['State']['ExitCode']!=0:
                    raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2500:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Review browser timed out')
        report['review_browser_validation']=json.loads(docker('logs',name).stdout)
        print('Testing legacy information preview: office-only, held publication, mobile browsers',flush=True)
        name='jmrc-information-preview-20261031'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
               'jmrc-license-browser:20261028','node','information_browser.cjs')
        created.append(name)
        for _ in range(480):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                docker('cp',name+':/artifacts/.',artifact_linux)
                if state['State']['ExitCode']!=0:
                    raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2500:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Information browser timed out')
        report['information_browser_validation']=json.loads(docker('logs',name).stdout)
        print('Testing preparation and held staff-role screens',flush=True)
        name='jmrc-preparation-20261103'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
               'jmrc-license-browser:20261028','node','preparation_browser.cjs')
        created.append(name)
        for _ in range(240):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                docker('cp',name+':/artifacts/.',artifact_linux)
                if state['State']['ExitCode']!=0:
                    raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2500:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Preparation browser timed out')
        report['preparation_browser_validation']=json.loads(docker('logs',name).stdout)
        print('Testing encrypted private drafts and mobile uploads',flush=True)
        name='jmrc-editor-20261109'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
               'jmrc-license-browser:20261028','node','editor_browser.cjs')
        created.append(name)
        for _ in range(240):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                docker('cp',name+':/artifacts/.',artifact_linux)
                if state['State']['ExitCode']!=0:
                    raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2500:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Editor browser timed out')
        report['editor_browser_validation']=json.loads(docker('logs',name).stdout)
        print('Testing budget, accounting and supplied CSV layouts',flush=True)
        name='jmrc-accounting-20261113'
        docker('run','--detach','--init','--name',name,'--label',LABEL,'--network',NETWORK,'--memory','1536m','--shm-size','512m',
               'jmrc-license-browser:20261028','node','accounting_browser.cjs')
        created.append(name)
        for _ in range(240):
            state=json.loads(docker('inspect',name).stdout)[0]
            if not state['State']['Running']:
                docker('cp',name+':/artifacts/.',artifact_linux)
                if state['State']['ExitCode']!=0:
                    raise RuntimeError(docker('logs',name,check=False).stderr.decode(errors='replace')[-2500:])
                break
            time.sleep(0.5)
        else:
            raise RuntimeError('Accounting browser timed out')
        report['accounting_browser_validation']=json.loads(docker('logs',name).stdout)
        docker('cp',NAMES[1]+':/tmp/review-insurance.xlsx',artifact_linux+'/review-insurance.xlsx')
        docker('cp',NAMES[1]+':/tmp/review-members.xlsx',artifact_linux+'/review-members.xlsx')
        assert review_inputs=={name:hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in review_paths}, 'Review sources changed during validation'
        report['review_workspace_sha256']=review_inputs
        report['checked_at_utc']=datetime.now(timezone.utc).isoformat()
        report['legacy_source_sha256']=sources
        report['legacy_commit']=command(['git','-C',str(LEGACY.parents[1]),'rev-parse','HEAD']).stdout.decode().strip()
        report['adapter_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest()
                                  for folder in ['src','integration/jmrckinki','public/manage']
                                  for p in (ROOT/folder).rglob('*.php')}
        report['membership_rule_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/002_confirmed_membership_rules.sql').read_bytes()).hexdigest()
        report['billing_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/003_membership_billing.sql').read_bytes()).hexdigest()
        report['club_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/004_club_registration.sql').read_bytes()).hexdigest()
        report['card_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/005_general_cards.sql').read_bytes()).hexdigest()
        report['license_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/006_license_management.sql').read_bytes()).hexdigest()
        report['license_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/license_permissions.sql').read_bytes()).hexdigest()
        report['license_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'tests/license').iterdir() if p.is_file()}
        report['license_cli_sha256']=hashlib.sha256((ROOT/'scripts/license_migrate.php').read_bytes()).hexdigest()
        report['insurance_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest()
            for folder in ['tests/insurance','templates/insurance'] for p in (ROOT/folder).iterdir() if p.is_file()}
        report['insurance_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/007_insurance_intents.sql').read_bytes()).hexdigest()
        report['insurance_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/insurance_permissions.sql').read_bytes()).hexdigest()
        report['bank_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/008_yucho_import.sql').read_bytes()).hexdigest()
        report['bank_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'tests/bank').iterdir() if p.is_file()}
        report['bank_master_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'tests/bank_master').iterdir() if p.is_file()}
        report['profile_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for folder in ['tests/profile'] for p in (ROOT/folder).iterdir() if p.is_file()}
        report['profile_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/010_profile_corrections.sql').read_bytes()).hexdigest()
        report['database_answers_release']=database_release
        report['database_answers_script_sha256']=hashlib.sha256((ROOT/'scripts/ConfirmedAnswersDatabase.php').read_bytes()).hexdigest()
        report['editor_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/012_editor_drafts.sql').read_bytes()).hexdigest()
        report['declaration_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/011_license_declarations.sql').read_bytes()).hexdigest()
        report['staff_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/staff_permissions.sql').read_bytes()).hexdigest()
        report['profile_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/profile_permissions.sql').read_bytes()).hexdigest()
        report['registration_calendar_sha256']=hashlib.sha256((ROOT/'design/phase2/2027_registration_calendar.proposal.sql').read_bytes()).hexdigest()
        report['bank_master_migration_sha256']=hashlib.sha256((ROOT/'design/phase2/009_bank_master_management.sql').read_bytes()).hexdigest()
        report['bank_master_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/bank_master_permissions.sql').read_bytes()).hexdigest()
        report['card_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'tests/card').iterdir() if p.is_file()}
        report['card_asset_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'public/manage/assets').iterdir() if p.is_file()}
        report['club_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/club_permissions.sql').read_bytes()).hexdigest()
        report['club_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'tests/club').glob('*.php')}
        report['billing_permissions_sha256']=hashlib.sha256((ROOT/'design/phase2/billing_permissions.sql').read_bytes()).hexdigest()
        report['entry_billing_prepare_sha256']=hashlib.sha256((ROOT/'integration/prepare_entry_billing.py').read_bytes()).hexdigest()
        report['billing_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'tests/billing').glob('*.php')}
        report['membership_test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest()
                                                 for p in (ROOT/'tests/membership').glob('*.php')}
        report['test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest()
                                     for p in (ROOT/'tests/auth').iterdir() if p.is_file() and p.suffix!='.json'}
        report['php_lint_files']=lint.stdout.decode().count('No syntax errors detected')
        network=json.loads(docker('network','inspect',NETWORK).stdout)[0]
        assert network['Internal'] is True
        report['network_internal']=True
        for name in created:
            state=json.loads(docker('inspect',name).stdout)[0]
            assert not state['HostConfig']['PortBindings']
        report['published_ports']=[]
        report['fixture_only']=True
        target=ROOT/'tmp/auth_validation.json'
        target.write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
        for relative,expected in sources.items():
            assert hashlib.sha256((LEGACY/relative).read_bytes()).hexdigest()==expected
        print(json.dumps({'status':report['status'],'cases':len(report['cases']),
                          'lint_files':report['php_lint_files'],'legacy_sources_unchanged':True},ensure_ascii=False),flush=True)
    except Exception:
        for name in created:
            logs=docker('logs','--tail','25',name,check=False)
            print(name+': '+logs.stderr.decode(errors='replace')[-3500:],flush=True)
        raise
    finally:
        for name in reversed(created):
            state=json.loads(docker('inspect',name).stdout)[0]
            assert state['Config']['Labels'].get('jmrc.auth.lab')=='true'
            docker('stop','--time','5',name)
            docker('rm',name)
        if network_created:
            docker('network','rm',NETWORK)


if __name__=='__main__':
    main()
