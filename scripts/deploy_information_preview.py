# Path: scripts/deploy_information_preview.py
# 機能: 各profileの固定ファイルだけを限定配置・復元する。回答反映と保険案内も別々に原本を保存する。
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import socket
import struct
import subprocess
from datetime import datetime, timezone

SITE = Path('/var/www/vhosts/gymkinki.com')
PHP = '/opt/plesk/php/8.4/bin/php'
SOCKET = '/var/www/vhosts/system/gymkinki.com/php-fpm.sock'
# 依存ファイル→共通bootstrap→新画面→導線の順。公開ディレクトリに内部ソースを置かない。
ORDER = ['src/Content/InformationPreview.php', 'src/Content/information-catalog.php',
         'src/Content/information-template.php', 'public/manage/assets/information.css',
         'src/bootstrap.php', 'public/manage/information-preview.php',
         'public/manage/review.php', 'public/manage/index.php']
EXISTING = ['src/bootstrap.php', 'public/manage/review.php', 'public/manage/index.php']
ANSWER_FILES = ['src/Content/information-catalog.php', 'src/Content/InformationPreview.php', 'src/Content/information-template.php']
REVIEW_FILES = ['public/manage/_review-catalog.php', 'public/manage/_review-workspace.php', 'public/manage/review.php']
PROFILES = {'initial': (ORDER, EXISTING), 'answers': (ANSWER_FILES, ANSWER_FILES), 'review': (REVIEW_FILES, REVIEW_FILES)}
CONFIRMED_NEW = ['src/Auth/StaffRolePolicy.php', 'src/Auth/StaffRoleService.php', 'src/Club/ClubFeePolicy.php',
                 'src/Membership/LicenseDeclaration.php', 'src/Series/SeriesRules.php', 'src/Events/OrganizerEligibilityPolicy.php']
CONFIRMED_EXISTING = ['src/bootstrap.php', 'src/Auth/SharedAuth.php', 'src/Membership/MembershipService.php',
                     'src/Bank/BankMasterService.php', 'src/Bank/BankService.php', 'src/Billing/BillingService.php',
                     'src/Club/ClubService.php', 'src/Insurance/InsuranceService.php', 'src/License/LicenseService.php',
                     'src/Profile/ProfileService.php', 'src/Content/information-catalog.php',
                     'public/manage/memberships.php', *REVIEW_FILES]
PROFILES['confirmed'] = (CONFIRMED_NEW + CONFIRMED_EXISTING, CONFIRMED_EXISTING)
INSURANCE_NOTICE_FILES = ['src/Insurance/InsuranceWorkbook.php', 'public/manage/insurance.php']
PROFILES['insurance-notices'] = (INSURANCE_NOTICE_FILES, INSURANCE_NOTICE_FILES)
CLUB_REGION_FILES = ['src/Club/ClubFeePolicy.php', 'src/Content/information-catalog.php', *REVIEW_FILES]
PROFILES['club-region'] = (CLUB_REGION_FILES, CLUB_REGION_FILES)
PREPARATION_EXISTING = ['src/Auth/StaffRoleService.php', 'src/bootstrap.php', 'public/manage/index.php']
PREPARATION_FILES = ['src/Operations/PreparationService.php', 'src/Auth/StaffRoleService.php', 'src/bootstrap.php',
                     'public/manage/preparation.php', 'public/manage/staff-roles.php', 'public/manage/index.php']
PROFILES['preparation'] = (PREPARATION_FILES, PREPARATION_EXISTING)
EDITOR_NEW = ['src/Operations/AnswerRules.php','src/Content/EditorService.php','public/manage/editor.php']
EDITOR_EXISTING = ['src/Club/ClubFeePolicy.php','src/Series/SeriesRules.php','src/Operations/PreparationService.php',
                  'src/Content/information-catalog.php','src/Content/information-template.php','src/Insurance/InsuranceWorkbook.php','src/bootstrap.php',
                  'public/manage/_review-catalog.php','public/manage/_review-workspace.php','public/manage/review.php',
                  'public/manage/insurance.php','public/manage/preparation.php','public/manage/index.php']
PROFILES['additional-answers'] = (EDITOR_NEW[:2] + EDITOR_EXISTING[:-1] + [EDITOR_NEW[-1],EDITOR_EXISTING[-1]], EDITOR_EXISTING)
FOLLOWUP_FILES = ['src/Card/CardService.php','src/Membership/MembershipService.php','src/Series/SeriesRules.php',
                  'src/Operations/AnswerRules.php','src/Content/information-catalog.php','src/Content/information-template.php',
                  *REVIEW_FILES]
PROFILES['dirt-followup'] = (FOLLOWUP_FILES, FOLLOWUP_FILES)
FINANCIAL_EXISTING = ['src/Bank/YuchoCsv.php','src/Operations/AnswerRules.php','src/bootstrap.php',
                      'public/manage/review.php','public/manage/index.php']
FINANCIAL_FILES = ['src/Bank/StrictCsv.php','src/Bank/PaymentCoreCsv.php','src/Operations/AccountingReview.php',
                  'src/Operations/MaterialsReview.php','src/Bank/YuchoCsv.php','src/Operations/AnswerRules.php',
                  'public/manage/assets/accounting-review.css','src/bootstrap.php','public/manage/accounting-review.php',
                  'public/manage/review.php','public/manage/index.php']
PROFILES['financial-review'] = (FINANCIAL_FILES, FINANCIAL_EXISTING)
ANSWER14_NEW = ['src/Club/ClubContact.php','src/Operations/AccountingPolicy.php','src/Operations/AccountingWorkbook.php']
ANSWER14_EXISTING = ['src/Operations/MaterialsReview.php','src/Bank/PaymentCoreCsv.php','src/Bank/BankMasterService.php',
                     'src/Billing/BillingService.php','src/bootstrap.php','public/manage/_review-catalog.php',
                     'public/manage/_review-workspace.php','public/manage/review.php','public/manage/accounting-review.php',
                     'public/manage/bank-settings.php','public/manage/clubs.php']
PROFILES['answers-20261114'] = (ANSWER14_NEW + ANSWER14_EXISTING, ANSWER14_EXISTING)
ANSWER16_NEW = ['src/Operations/AccountingWorkflow.php','public/manage/_accounting-workflow.php']
ANSWER16_EXISTING = ['src/Bank/PaymentCoreCsv.php','src/Operations/AccountingReview.php','src/Operations/AccountingPolicy.php',
                     'src/Operations/AccountingWorkbook.php','src/Operations/MaterialsReview.php',
                     'public/manage/assets/accounting-review.css',*REVIEW_FILES,'public/manage/accounting-review.php']
PROFILES['answers-20261116'] = (ANSWER16_NEW + ANSWER16_EXISTING, ANSWER16_EXISTING)
CLUB_INTAKE_NEW = ['src/Input/TextInput.php','src/Club/ClubIntakePolicy.php',
                   'src/Club/ClubRegistrationData.php','src/Club/ClubIntakeService.php',
                   'public/manage/assets/input-normalization.js','public/manage/assets/club-intake.js',
                   'public/manage/club-register.php']
CLUB_INTAKE_EXISTING = ['src/Club/ClubEligibility.php','src/Club/ClubService.php','src/Billing/BillingService.php',
                       'src/bootstrap.php','public/manage/_bootstrap.php','public/manage/_office-layout.php',
                       'public/manage/bank.php','public/manage/card-check.php','public/manage/card.php',
                       'public/manage/clubs.php','public/manage/insurance.php','public/manage/licenses.php',
                       'public/manage/temporary-approve.php','public/manage/index.php']
# 新画面は共通処理の読込更新後に配置し、マイページの導線を最後に置く。
PROFILES['club-intake-20261116'] = (CLUB_INTAKE_NEW[:-1]+CLUB_INTAKE_EXISTING[:-1]+CLUB_INTAKE_NEW[-1:]+CLUB_INTAKE_EXISTING[-1:],CLUB_INTAKE_EXISTING)
CLUB_OPERATIONS_NEW = ['src/Profile/EntryProfile.php','src/Club/ClubOperations.php','public/manage/club-finance.php']
CLUB_OPERATIONS_EXISTING = ['src/Billing/BillingService.php','src/bootstrap.php','public/manage/club-register.php',
                           'public/manage/memberships.php','public/manage/licenses.php','public/manage/billing.php','public/manage/index.php']
PROFILES['club-operations-20261116'] = (CLUB_OPERATIONS_NEW[:2]+CLUB_OPERATIONS_EXISTING[:2]+CLUB_OPERATIONS_NEW[2:]+CLUB_OPERATIONS_EXISTING[2:],CLUB_OPERATIONS_EXISTING)
CLUB_BOUNDARY_FILES = ['src/Operations/PreparationService.php','public/manage/preparation.php']
PROFILES['club-boundary-20261116'] = (CLUB_BOUNDARY_FILES,CLUB_BOUNDARY_FILES)
CLUB_FOLLOWUP_FILES = ['public/manage/preparation.php']
PROFILES['club-followup-20261117'] = (CLUB_FOLLOWUP_FILES,CLUB_FOLLOWUP_FILES)
MEMBER_CONFIRM_FILES=['src/Billing/Eligibility.php','src/Membership/MembershipService.php','public/manage/memberships.php','public/manage/licenses.php','public/manage/preparation.php']
PROFILES['member-confirmed-20261117']=(MEMBER_CONFIRM_FILES,MEMBER_CONFIRM_FILES)
CLUB_REVIEW_FILES=['src/Club/ClubReviewClosure.php','src/bootstrap.php','src/Club/ClubFeePolicy.php','src/Club/ClubRegistrationData.php','src/Club/ClubIntakeService.php','public/manage/_review-workspace.php','public/manage/club-register.php','public/manage/preparation.php']
PROFILES['club-review-20261118']=(CLUB_REVIEW_FILES,CLUB_REVIEW_FILES[1:])
LICENSE_M2_NEW=['src/License/LicenseTypes.php','src/License/LicenseExport.php','scripts/license_migrate.php','public/manage/license-export.php']
LICENSE_M2_EXISTING=['src/bootstrap.php','src/License/LicenseService.php','src/License/LicenseMigration.php','src/Membership/LicenseDeclaration.php','src/Membership/MembershipService.php','src/Card/CardService.php','public/manage/licenses.php','public/manage/memberships.php','public/manage/assets/licenses.css','public/manage/_review-catalog.php','public/manage/_review-workspace.php','public/manage/index.php']
PROFILES['license-m2-20261118']=(LICENSE_M2_NEW[:-1]+LICENSE_M2_EXISTING[:-1]+LICENSE_M2_NEW[-1:]+LICENSE_M2_EXISTING[-1:],LICENSE_M2_EXISTING)
ANSWER19_FILES=['src/License/LicenseTypes.php','src/License/LicenseService.php','src/License/LicenseExport.php','src/Operations/AccountingReview.php','public/manage/licenses.php','public/manage/license-export.php','public/manage/bank-settings.php','public/manage/_accounting-workflow.php']
PROFILES['answers-20261119']=(ANSWER19_FILES,ANSWER19_FILES)
ANSWER20_FILES=['src/Club/ClubFeePolicy.php','src/Club/ClubService.php','src/Operations/PreparationService.php','public/manage/_review-catalog.php','public/manage/club-register.php','public/manage/preparation.php']
PROFILES['answers-20261120']=(ANSWER20_FILES,ANSWER20_FILES)
REVIEW4_FILES=['src/Club/ClubContact.php','public/manage/_review-catalog.php','public/manage/_review-workspace.php','public/manage/review.php','public/manage/club-register.php','public/manage/accounting-review.php']
PROFILES['review4-20261120']=(REVIEW4_FILES,REVIEW4_FILES)
PROFILES['l05-followup-20261120']=(['public/manage/licenses.php'],['public/manage/licenses.php'])
DEC22_FILES=['src/Club/ClubFeePolicy.php', 'public/manage/club-register.php', 'public/manage/_review-catalog.php', 'public/manage/preparation.php']
PROFILES['dec22-20261122']=(DEC22_FILES,DEC22_FILES)
ISSUED23_FILES=['src/License/LicenseTypes.php', 'src/License/LicenseService.php', 'src/License/LicenseMigration.php', 'src/Membership/MembershipService.php', 'public/manage/licenses.php', 'public/manage/memberships.php']
PROFILES['issued-required-20261123']=(ISSUED23_FILES,ISSUED23_FILES)
CLUB_COPY24_FILES=['src/Operations/MaterialsReview.php','public/manage/club-register.php']
PROFILES['club-copy-20261124']=(CLUB_COPY24_FILES,CLUB_COPY24_FILES)
CANDIDATE26_FILES=['src/Club/ClubFeePolicy.php','src/Club/ClubIntakeService.php','public/manage/club-register.php','public/manage/assets/club-intake.js']
PROFILES['candidate-20261126']=(CANDIDATE26_FILES,CANDIDATE26_FILES)
CLUB_LIST26_FILES=['src/Club/ClubIntakeService.php','public/manage/club-register.php']
PROFILES['club-list-20261126']=(CLUB_LIST26_FILES,CLUB_LIST26_FILES)
ROSTER26_FILES=['src/Club/roster2026.php','src/Club/ClubRoster.php','src/Club/ClubRegistrationData.php','src/Club/ClubIntakeService.php','public/manage/club-register.php']
PROFILES['roster-20261126']=(ROSTER26_FILES,ROSTER26_FILES[2:])
READY26_FILES=['src/Operations/PreparationService.php','public/manage/preparation.php']
PROFILES['ready-20261126']=(READY26_FILES,READY26_FILES)
ANSWER27_FILES=['src/Club/ClubFeePolicy.php','src/Club/ClubRegistrationData.php','src/Club/ClubReviewClosure.php','public/manage/club-register.php','public/manage/preparation.php']
PROFILES['answers-20261127']=(ANSWER27_FILES,ANSWER27_FILES)
ANSWER28_FILES=['src/Series/SeriesRules.php','src/Content/information-catalog.php','src/Content/information-template.php','public/manage/_review-catalog.php']
PROFILES['answers-20261128']=(ANSWER28_FILES,ANSWER28_FILES)
ANSWER29_FILES=['src/Series/SeriesRules.php','src/Club/ClubIntakePolicy.php','src/Club/ClubRoster.php','src/Club/ClubIntakeService.php','src/Profile/EntryProfile.php','src/Content/information-catalog.php','src/Content/information-template.php','public/manage/club-register.php','public/manage/bank-settings.php']
PROFILES['answers-20261129']=(ANSWER29_FILES,ANSWER29_FILES)
ANSWER30_FILES=['src/Operations/MaterialsReview.php','src/Club/ClubRegistrationData.php','public/manage/club-register.php','public/manage/assets/club-intake.js','public/manage/preparation.php','public/manage/accounting-review.php']
PROFILES['answers-20261130']=(ANSWER30_FILES,ANSWER30_FILES)
ANSWER01_FILES=['src/Bank/BankMasterService.php','src/Bank/PaymentCoreCsv.php','src/Billing/BillingService.php','public/manage/bank-settings.php','public/manage/accounting-review.php','public/manage/club-finance.php']
PROFILES['answers-20261201']=(ANSWER01_FILES,ANSWER01_FILES)
ANSWER02_FILES=['src/Club/ClubRenewalPayment.php','src/Club/ClubEligibility.php','src/Billing/BillingService.php','src/Club/ClubOperations.php','public/manage/club-finance.php']
PROFILES['answers-20261202']=(ANSWER02_FILES,ANSWER02_FILES[1:])
PROFILES['joining-review-20261202']=(['src/Club/ClubRenewalPayment.php'],['src/Club/ClubRenewalPayment.php'])
ANSWER03_FILES=['src/Club/ClubRenewalPayment.php','src/Billing/BillingService.php','src/Club/ClubOperations.php','public/manage/club-finance.php']
PROFILES['answers-20261203']=(ANSWER03_FILES,ANSWER03_FILES)
PROFILES['club-identity-20261203']=(['src/Club/ClubIntakeService.php'],['src/Club/ClubIntakeService.php'])
CLUB_DUTIES_FILES=['src/Club/ClubDuties.php','src/Billing/BillingService.php','src/Club/ClubService.php','src/Club/ClubIntakeService.php','src/Club/ClubReviewClosure.php','src/Club/ClubOperations.php','public/manage/clubs.php','public/manage/club-register.php','public/manage/club-finance.php']
PROFILES['club-duties-20261203']=(CLUB_DUTIES_FILES,CLUB_DUTIES_FILES[1:])
PRIVACY05_FILES=['src/Profile/ClubMemberView.php','src/Insurance/InsuranceService.php','public/manage/_review-catalog.php','public/manage/_review-workspace.php','public/manage/review.php','public/manage/insurance.php']
PROFILES['member-privacy-20261205']=(PRIVACY05_FILES,PRIVACY05_FILES[1:])
ANSWER07_FILES=['src/Profile/ClubMemberView.php','src/Insurance/InsuranceService.php','public/manage/_review-workspace.php','public/manage/review.php','public/manage/insurance.php']
PROFILES['answers-20261207']=(ANSWER07_FILES,ANSWER07_FILES)
CLUB_READINESS_FILES=['src/Club/ClubDuties.php','src/Operations/PreparationService.php','public/manage/preparation.php']
PROFILES['club-readiness-20261207']=(CLUB_READINESS_FILES,CLUB_READINESS_FILES)
MEMBERS_EXCEL_FILES=['public/manage/_review-workspace.php','public/manage/review.php']
PROFILES['members-excel-20261208']=(MEMBERS_EXCEL_FILES,MEMBERS_EXCEL_FILES)
DOMAIN_BUILD_FILES=['src/Club/ClubIntakePolicy.php','src/Club/ClubIntakeService.php','src/Club/ClubService.php','src/Billing/BillingService.php','src/Operations/PreparationService.php','public/manage/club-register.php','public/manage/preparation.php','public/manage/index.php','public/entry/common/header.php']
PROFILES['domain-build-20261210']=(DOMAIN_BUILD_FILES,DOMAIN_BUILD_FILES)
DOMAIN_SERVICES_FILES=['src/Mail/PortalMailer.php','public/manage/assets/announce-transfer.js','public/announce.php','public/entry/forum_new/api.php','public/entry/forum_new/index.php']
PROFILES['domain-services-20261210']=(DOMAIN_SERVICES_FILES,DOMAIN_SERVICES_FILES[2:])
# 新規・再加入の受付中に案内だけを差し替える。設定と申請・請求処理は配置しない。
CLUB_NOTICE_FILES=['src/Club/ClubRegistrationData.php','public/manage/club-register.php','public/manage/index.php']
PROFILES['club-notice-20261213']=(CLUB_NOTICE_FILES,CLUB_NOTICE_FILES)
# 事務局の案内だけを差し替える。受付設定と業務処理は変更しない。
PROFILES['office-intake-notice-20261213']=(['public/manage/preparation.php'],['public/manage/preparation.php'])
PORTAL_ENTRANCE = ['src/Auth/SharedAuth.php','public/manage/index.php','public/manage/login.php',
                   'public/entry/login.php','public/entry/common/header.php','public/entry/index.php']
PROFILES['portal-entrance-20261214']=(PORTAL_ENTRANCE,PORTAL_ENTRANCE)
JAF_CONFIRM_FILES = ['public/manage/assets/club-intake.js','public/manage/club-register.php']
PROFILES['jaf-confirm-20261215']=(JAF_CONFIRM_FILES,JAF_CONFIRM_FILES)
# 招待用の依存コードを先に用意し、役職を変更する設定の切替はこの配置には含めない。
STAFF_MANAGEMENT_FILES = [
    'src/Mail/PortalMailer.php','src/Auth/StaffInvitations.php','src/Auth/StaffRoleService.php','src/Auth/SharedAuth.php',
    'public/manage/assets/staff-invite.js','public/manage/staff-invite.php','public/manage/staff-roles.php','public/manage/index.php',
]
PROFILES['staff-management-20261215']=(STAFF_MANAGEMENT_FILES,[
    'src/Mail/PortalMailer.php','src/Auth/StaffRoleService.php','src/Auth/SharedAuth.php',
    'public/manage/staff-roles.php','public/manage/index.php',
])
# 送信処理を先に配置し、招待の呼び出し元を後から切り替える。
INVITE_SENDER_FILES = ['src/Mail/PortalMailer.php','src/Auth/StaffInvitations.php']
PROFILES['invite-sender-20261215']=(INVITE_SENDER_FILES,INVITE_SENDER_FILES)
# 操作説明は共通のCSS・JSと関数を先に配置し、復元時は利用画面から戻す。
OPERATION_HELP_FILES = [
    'public/manage/assets/operation-help.css',
    'public/manage/assets/operation-help.js',
    'public/manage/_office-layout.php',
    'public/manage/information-preview.php',
    'public/manage/_accounting-workflow.php',
    'public/manage/accounting-review.php',
    'public/manage/review.php',
    'public/manage/bank.php',
    'public/manage/card-check.php',
    'public/manage/card.php',
    'public/manage/club-register.php',
    'public/manage/clubs.php',
    'public/manage/index.php',
    'public/manage/insurance.php',
    'public/manage/staff-invite.php',
    'public/manage/temporary-approve.php',
    'src/Content/information-template.php',
]
PROFILES['operation-help-20261215'] = (OPERATION_HELP_FILES, OPERATION_HELP_FILES[2:])
# 共通の説明スクリプトを先に更新する。送信先のPHP・登録処理・共通ヘッダーは対象外。
ENTRY_HELP_FILES = ['public/manage/assets/operation-help.js', 'public/entry/login.php',
                    'public/entry/clubregist.php', 'public/entry/regist.php']
PROFILES['entry-help-20261215'] = (ENTRY_HELP_FILES, ENTRY_HELP_FILES)
# 12月16日は認証後の案内だけを対象とし、既存エントリーと受付設定に触れない。
PORTAL_CONTACT_FILES = ['public/manage/assets/dashboard.css', 'public/manage/index.php',
                        'public/manage/club-register.php', 'public/manage/memberships.php']
PROFILES['portal-contact-20261216'] = (PORTAL_CONTACT_FILES, PORTAL_CONTACT_FILES)
# N51・N52の年度申請のみ。既存エントリーと受付・決済設定は保護する。
CLUB_JAF_FILES = ['src/Club/ClubIntakeService.php', 'src/Club/ClubRegistrationData.php', 'src/Profile/EntryProfile.php', 'public/manage/assets/club-intake.js', 'public/manage/assets/operation-help.js', 'public/manage/clubs.php', 'public/manage/club-register.php']
PROFILES['club-jaf-20261216'] = (CLUB_JAF_FILES, CLUB_JAF_FILES)
# 返金先の管理画面と専用サービスは新規。既存年度登録とマイページは復元対象。
CLUB_REFUND_FILES = ['src/Club/ClubRefundAccount.php', 'public/manage/club-refund.php', 'src/Club/ClubService.php', 'public/manage/clubs.php', 'public/manage/index.php']
PROFILES['club-refund-20261216'] = (CLUB_REFUND_FILES, CLUB_REFUND_FILES[2:])
# 返金の照合・完了、窓口と公式サイト、共通メニューの重複を修正する。
REFUND_REVIEW_FILES = ['src/Club/ClubRefundAccount.php', 'public/manage/club-refund.php', 'public/manage/index.php', 'public/entry/common/header.php']
PROFILES['club-refund-20261217'] = (REFUND_REVIEW_FILES, REFUND_REVIEW_FILES)

# 口座を任意にする既存の登録・編集画面と保存処理に限定する。
CLUB_BANK_FILES = ['public/entry/update_profile.php', 'public/entry/mypage.php', 'public/entry/clubregist.php', 'public/entry/register_handler.php']
PROFILES['club-bank-20261217'] = (CLUB_BANK_FILES, CLUB_BANK_FILES)

# N59～N61。ポータルだけを更新し、エントリーもDB権限も変更しない。
REFUND_AMOUNT_FILES = ['src/Club/ClubRefundAccount.php', 'src/Operations/AccountingWorkflow.php', 'src/Operations/MaterialsReview.php', 'public/manage/_accounting-workflow.php', 'public/manage/accounting-review.php', 'public/manage/club-refund.php', 'public/manage/index.php']
PROFILES['club-refund-20261218'] = (REFUND_AMOUNT_FILES, REFUND_AMOUNT_FILES)
# N62・N63、申請の差し戻し連絡と登録導線。共通の入口とクラブ登録以外のentryは保護する。
REFUND_FOLLOWUP = ['src/Mail/ClubReturnNotice.php', 'src/Club/ClubRefundAccount.php', 'src/Billing/BillingService.php', 'src/Club/ClubEligibility.php', 'src/Club/ClubOperations.php', 'public/manage/club-refund.php', 'public/manage/club-finance.php', 'public/manage/club-register.php', 'public/manage/preparation.php', 'public/entry/common/header.php', 'public/entry/clubregist.php']
PROFILES['club-followup-20261218']=(REFUND_FOLLOWUP,REFUND_FOLLOWUP[1:])
# メール通知。共通の通知処理を呼出元より先に配置する。
CLUB_ACTIVITY_MAIL = ['src/Mail/ClubActivityMail.php', 'src/Billing/BillingService.php', 'src/Club/ClubService.php', 'src/Club/ClubRefundAccount.php', 'src/Bank/BankService.php', 'public/manage/_bootstrap.php', 'public/manage/club-register.php', 'public/manage/club-finance.php']
PROFILES['club-activity-mail-20261218']=(CLUB_ACTIVITY_MAIL,CLUB_ACTIVITY_MAIL[1:])
# 再送機能の依存先を先に配置し、元の画面を戻してから新設ファイルを撤去する。
CLUB_RESEND = ['src/Mail/ClubActivityMail.php', 'src/Mail/ClubMailResend.php', 'public/manage/_club-mail-history.php', 'public/manage/club-mail-resend.php', 'public/manage/club-register.php', 'public/manage/club-finance.php']
PROFILES['club-resend-20261218']=(CLUB_RESEND,[CLUB_RESEND[0],*CLUB_RESEND[4:]])
# 更新の事務局照合と入金日時の表示だけを差し替える。台帳や受付設定は保護する。
CLUB_ROSTER_REVIEW = ['public/manage/club-register.php','public/manage/club-finance.php']
PROFILES['club-roster-20261219']=(CLUB_ROSTER_REVIEW,CLUB_ROSTER_REVIEW)
# N64～N67。027の列追加後に保存処理、表示の順に配置する。
OFFICE_RECORDS = [
    'src/Club/ClubOfficeRecords.php',
    'src/Club/ClubService.php',
    'src/Club/ClubEligibility.php',
    'src/Membership/MembershipService.php',
    'src/Club/ClubOperations.php',
    'src/Billing/BillingService.php',
    'src/Club/ClubRefundAccount.php',
    'src/Mail/ClubActivityMail.php',
    'public/manage/memberships.php',
    'public/manage/club-finance.php',
    'public/manage/club-register.php',
    'public/manage/club-refund.php',
]
PROFILES['office-records-20261220']=(OFFICE_RECORDS,OFFICE_RECORDS[1:])
# クラブ請求案内・資格復帰と個人申請画面。既存ファイルだけを対象にする。
GUIDE_FILES = ['src/Club/ClubOperations.php', 'src/Club/ClubOfficeRecords.php', 'src/Club/ClubRefundAccount.php', 'src/Billing/Eligibility.php', 'src/Card/CardService.php', 'public/manage/club-finance.php', 'public/manage/club-register.php', 'public/manage/club-refund.php', 'public/manage/memberships.php']
PROFILES['club-guide-20261220']=(GUIDE_FILES,GUIDE_FILES)
# 個人受付の準備。受付・年度資格の設定と既存エントリーには触れない。
MEMBER_PREP = ['src/Billing/BillingService.php', 'src/Operations/PreparationService.php', 'public/manage/assets/operation-help.js', 'public/manage/billing.php', 'public/manage/memberships.php', 'public/manage/preparation.php']
PROFILES['member-prep-20261220']=(MEMBER_PREP,MEMBER_PREP)
# 年度別の暗号保存を先に導入し、依存する申請画面を最後に置き換える。
MEMBER_PROFILE = ['src/Profile/MemberProfile.php', 'src/Membership/MembershipService.php', 'src/Operations/PreparationService.php', 'public/manage/assets/operation-help.js', 'public/manage/memberships.php']
PROFILES['member-profile-20261220']=(MEMBER_PROFILE,MEMBER_PROFILE[1:])
# N70～N73。既存ポータルの資格・会員証・ライセンスと本人向け画面だけを対象にする。
GENERAL_INDEPENDENT = ['src/License/LicenseService.php', 'src/Card/CardService.php', 'src/Profile/MemberProfile.php', 'src/Membership/MembershipService.php', 'src/Billing/Eligibility.php', 'public/manage/assets/operation-help.js', 'public/manage/licenses.php', 'public/manage/billing.php', 'public/manage/memberships.php']
# クラブの年会費案内。参照先を先に配置してから3画面を切り替える。
CLUB_FEE_NOTICE = ['src/Club/ClubFeePolicy.php', 'public/manage/_review-catalog.php', 'public/manage/preparation.php', 'public/manage/club-register.php']
PROFILES['club-fee-notice-20261221']=(CLUB_FEE_NOTICE,CLUB_FEE_NOTICE)
# 案内文の訂正は共通定数のあるファイルに限定する。
CLUB_FEE_WORDING = ['src/Club/ClubFeePolicy.php']
PROFILES['club-fee-wording-20261221']=(CLUB_FEE_WORDING,CLUB_FEE_WORDING)
# 登録団体の料金と同年度の重複申請防止。受付・認証設定や既存エントリーには触れない。
CLUB_INTAKE_GUARD = ['src/Club/ClubIntakeService.php','src/Club/ClubFeePolicy.php','public/manage/club-register.php']
PROFILES['club-intake-guard-20261221']=(CLUB_INTAKE_GUARD,CLUB_INTAKE_GUARD)
CLUB_DUPLICATE_CANCEL = ['src/Club/ClubIntakeService.php', 'src/Club/ClubReviewClosure.php', 'src/Mail/ClubActivityMail.php', 'src/Mail/ClubReturnNotice.php', 'src/Mail/ClubMailResend.php', 'public/manage/_club-mail-history.php', 'public/manage/club-register.php']
PROFILES['club-duplicate-cancel-20261221']=(CLUB_DUPLICATE_CANCEL,CLUB_DUPLICATE_CANCEL)
CORE_URLS = ['src/Bank/BankMasterService.php', 'src/Billing/BillingService.php', 'public/manage/bank-settings.php']
PROFILES['core-urls-20261222']=(CORE_URLS,CORE_URLS)
STAFF_NOTICE = ['src/Mail/PortalMailer.php', 'src/Auth/StaffRoleService.php', 'public/manage/_bootstrap.php', 'public/manage/staff-roles.php', 'public/manage/staff-invite.php', 'public/manage/index.php']
TEMPORARY_HOLD = ['src/Billing/BillingService.php', 'public/manage/billing.php', 'public/manage/bank-settings.php']
INTAKE_DATE = ['src/Club/ClubIntakeService.php', 'public/manage/club-register.php']
# N75。既存の入口は最後に更新し、復元時は入口から先に戻す。
# N61。先に内訳画面を配置し、既存のクラブ会費画面からのリンクを最後に反映する。
FEE_PARTS = ['src/Club/ClubFeeParts.php','public/manage/club-fee-parts.php','public/manage/club-finance.php']
PROFILES['club-fee-parts-20261226']=(FEE_PARTS,[FEE_PARTS[-1]])
CLUB_MEMBERS = ['src/Profile/ClubMemberRoster.php','public/manage/club-members.php','public/manage/index.php','public/manage/_review-workspace.php','public/manage/review.php']
PROFILES['club-members-20261225']=(CLUB_MEMBERS,CLUB_MEMBERS[2:])
ACCOUNTING_FEES = ['src/Operations/AccountingReview.php','src/Operations/MaterialsReview.php','public/manage/accounting-review.php']
PROFILES['accounting-fees-20261224']=(ACCOUNTING_FEES,ACCOUNTING_FEES)
CLUB_APPROVAL_MAIL = ['public/entry/login.php','src/Mail/ClubActivityMail.php','src/Billing/BillingService.php','public/manage/club-finance.php']
PROFILES['club-approval-mail-20261223']=(CLUB_APPROVAL_MAIL,CLUB_APPROVAL_MAIL)
MAIL_LOGIN = ['src/Auth/SharedAuth.php','public/entry/login.php']
PROFILES['mail-login-20261223']=(MAIL_LOGIN,MAIL_LOGIN)
PROFILES['intake-date-20261223']=(INTAKE_DATE,INTAKE_DATE)
PROFILES['temporary-hold-20261223']=(TEMPORARY_HOLD,TEMPORARY_HOLD)
PROFILES['staff-notice-20261222']=(STAFF_NOTICE,STAFF_NOTICE)
PROFILES['general-independent-20261221']=(GENERAL_INDEPENDENT,GENERAL_INDEPENDENT)
CLUB_ACCOUNT_LINK = ['public/entry/clubregist.php','public/entry/login.php']
PROFILES['club-account-link-20261214']=(CLUB_ACCOUNT_LINK,CLUB_ACCOUNT_LINK)




def require(condition, message):
    """Pythonの最適化オプションでも事前条件の検査を省略しない。"""
    if not condition:
        raise RuntimeError(message)


def sha(path):
    """設定内容や個人情報を出力せず、同一性の確認だけにハッシュを使う。"""
    return hashlib.sha256(path.read_bytes()).hexdigest() if path.is_file() else None


class Release:
    """currentのリンク先を固定し、許可したファイル以外への書込を拒否する。"""
    def __init__(self, site=SITE, profile='initial'):
        require(profile in PROFILES, 'Unknown deployment profile')
        self.profile = profile
        self.order, self.existing = PROFILES[profile]
        self.site = site.resolve()
        self.private = self.site/'private/jmrc-portal'
        self.source = (self.private/'current').resolve(strict=True)
        require(self.source.is_relative_to(self.private/'releases'), 'Unexpected release root')
        self.web = self.site/'httpdocs'
        self.backups = self.site/'private/jmrc-portal-backups'

    def target(self, name):
        """currentだけを既知のリンクとして許可し、その先の各親と対象のリンクを拒否する。"""
        require(name in self.order, 'Path is not in release allowlist')
        require((self.private/'current').resolve(strict=True) == self.source, 'Current release changed')
        root = self.web if name.startswith('public/') else self.source
        path = root/(name[len('public/'):] if name.startswith('public/') else name)
        for part in [path, *path.parents]:
            if part == self.site:
                break
            require(not part.is_symlink(), 'Symlink in target path: '+str(part))
        require(path.resolve().is_relative_to(root), 'Target outside release root')
        require(not path.exists() or path.is_file(), 'Target is not a regular file')
        return path

    def directory_allowed(self, relative):
        """配置と復元で同じ親ディレクトリの許可を使い、CLI用scriptsも当該profileだけに限定する。"""
        return relative in ['src/Content','src/Events','src/Series','src/Operations','src/Input'] or (self.profile=='license-m2-20261118' and relative=='scripts') or (self.profile=='member-privacy-20261205' and relative=='src/Profile') or (self.profile=='domain-services-20261210' and relative=='src/Mail')

    def snapshot(self):
        """既存ソース・設定と業務表を読み取りだけで比較。認証操作の監査表だけを除く。"""
        excluded = {self.target(n) for n in self.order}
        paths = set()
        for root in [self.web/'manage', self.source/'src', self.web/'entry']:
            # セッション・添付・実行時キャッシュを走査対象に含めない。
            for folder, dirs, files in os.walk(root):
                dirs[:] = [d for d in dirs if d not in ['storage', 'uploads', 'logs', 'sessions', '.git']
                           and not (Path(folder)/d).is_symlink()]
                paths.update(Path(folder)/n for n in files if Path(n).suffix in ['.php', '.css', '.js']
                             or n in ['.htaccess', '.user.ini'])
        paths.add(self.private/'auth.config.php')
        paths -= excluded
        require(all(p.is_file() and not p.is_symlink() for p in paths), 'Protected source missing or linked')
        # mariadbへはSELECT/SHOW/CHECKSUMだけを渡す。DB資格情報は子プロセス環境内に限る。
        env = os.environ.copy()
        env['MYSQL_PWD'] = Path('/etc/psa/.psa.shadow').read_text().strip()
        def query(sql):
            result = subprocess.run(['mariadb', '-uadmin', '-N', '-B', '--database=jmrckinki'],
                                    input=sql.encode(), env=env, capture_output=True, check=True)
            return result.stdout.decode().strip()
        tables = query("SELECT table_name FROM information_schema.tables WHERE table_schema='jmrckinki' "
                       "AND table_type='BASE TABLE' AND table_name NOT IN ('audit_logs','portal_audit_events') "
                       'ORDER BY table_name').splitlines()
        require(tables and all(t.replace('_', '').isalnum() for t in tables), 'Unexpected table name')
        checks = query('CHECKSUM TABLE '+','.join('`'+t+'`' for t in tables)+';')
        require('NULL' not in checks and len(checks.splitlines()) == len(tables), 'Incomplete table checksums')
        counts = {t: int(query('SELECT COUNT(*) FROM `'+t+'`;')) for t in
                  ['users', 'jmrc_entries', 'jmrc_entry_fees', 'portal_profiles', 'portal_applications',
                   'portal_memberships', 'portal_invoices', 'portal_payments']}
        flags_code = "<?php $c=require '"+str(self.private/'auth.config.php')+"';$o=[];foreach(" \
            "['temporary_intake_enabled','profile_corrections_enabled','bank_master_enabled','license_self_service_enabled'," \
            "'insurance_intents_enabled','yucho_import_enabled','staff_role_requests_enabled','staff_invitations_enabled','club_intake_enabled','license_export_enabled'] as $k)$o[$k]=$c[$k]??false;echo json_encode($o);"
        flags = json.loads(subprocess.run([PHP], input=flags_code.encode(), capture_output=True, check=True).stdout)
        return {'release_root': str(self.source), 'protected_files': {str(p): sha(p) for p in sorted(paths)},
                'business_checksums': checks, 'counts': counts, 'flags': flags,
                'years': query('SELECT year,source_mode FROM portal_years ORDER BY year;'),
                'permission_roles': query("SELECT r.code FROM portal_roles r JOIN portal_role_permissions p "
                                          "ON p.role_id=r.id WHERE p.permission_code='profiles.correct' ORDER BY r.code;")}

    def preflight(self):
        """保留設定と選択profileの対象ファイルを、変更せずに取得する。"""
        state = self.snapshot()
        require(all(state['flags'][k] is False for k in ['license_self_service_enabled',
                'insurance_intents_enabled', 'yucho_import_enabled']), 'Held feature enabled')
        require(state['years'] == '2027\tshadow', 'Year source mode changed')
        if self.profile in ['invite-sender-20261215', 'operation-help-20261215', 'entry-help-20261215', 'portal-contact-20261216', 'club-jaf-20261216', 'club-refund-20261216', 'club-refund-20261217', 'club-bank-20261217', 'club-refund-20261218', 'club-followup-20261218', 'club-activity-mail-20261218', 'club-resend-20261218','club-roster-20261219','office-records-20261220','club-guide-20261220','member-prep-20261220','member-profile-20261220','general-independent-20261221','club-fee-notice-20261221','club-fee-wording-20261221','club-intake-guard-20261221','club-duplicate-cancel-20261221','core-urls-20261222','staff-notice-20261222','temporary-hold-20261223','intake-date-20261223','mail-login-20261223','club-approval-mail-20261223','accounting-fees-20261224','club-members-20261225','club-fee-parts-20261226']:
            require(all(state['flags'][k] is True for k in ['club_intake_enabled','staff_role_requests_enabled',
                    'staff_invitations_enabled']), 'Club or staff settings changed')
            require(not state['flags']['temporary_intake_enabled'] and not state['flags']['license_export_enabled'],
                    'Held operation changed')
            return {'before':state,'files':{n:{'old_sha256':sha(self.target(n))} for n in self.order}}
        if self.profile in ['club-notice-20261213','office-intake-notice-20261213','portal-entrance-20261214','club-account-link-20261214','jaf-confirm-20261215','staff-management-20261215']:
            require(state['flags']['club_intake_enabled'] is True, 'Club intake state changed')
            require(all(state['flags'][k] is False for k in ['temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']), 'Held operation changed')
            require(state['permission_roles'] in ['OFFICE','APPROVER\nCOMMITTEE\nFINANCE\nOFFICE'], 'Unexpected staff permissions')
            return {'before':state,'files':{n:{'old_sha256':sha(self.target(n))} for n in self.order}}
        if self.profile in ['domain-build-20261210','domain-services-20261210']:
            require(all(state['flags'].get(k,False) is False for k in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']),'Intake or roles enabled')
            require(state['permission_roles'] in ['OFFICE','APPROVER\nCOMMITTEE\nFINANCE\nOFFICE'],'Unexpected staff permissions')
            return {'before':state,'files':{n:{'old_sha256':sha(self.target(n))} for n in self.order}}
        if self.profile in ['club-review-20261118','license-m2-20261118','answers-20261119','answers-20261120','review4-20261120','l05-followup-20261120','dec22-20261122','issued-required-20261123','club-copy-20261124','candidate-20261126','club-list-20261126','roster-20261126','ready-20261126','answers-20261127','answers-20261128','answers-20261129','answers-20261130','answers-20261201','answers-20261202','joining-review-20261202','answers-20261203','club-identity-20261203','club-duties-20261203','member-privacy-20261205','answers-20261207','club-readiness-20261207','members-excel-20261208']:
            require(all(state['flags'].get(k,False) is False for k in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled']),'Intake or roles enabled')
        if self.profile in ['license-m2-20261118','answers-20261119','answers-20261120','review4-20261120','l05-followup-20261120','dec22-20261122','issued-required-20261123','club-copy-20261124','candidate-20261126','club-list-20261126','roster-20261126','ready-20261126','answers-20261127','answers-20261128','answers-20261129','answers-20261130','answers-20261201','answers-20261202','joining-review-20261202','answers-20261203','club-identity-20261203','club-duties-20261203','member-privacy-20261205','answers-20261207','club-readiness-20261207','members-excel-20261208']:
            require(state['flags'].get('license_export_enabled',False) is False,'License export enabled')
        if self.profile in ['club-intake-20261116','club-operations-20261116','club-boundary-20261116','club-followup-20261117','member-confirmed-20261117']:
            require(state['flags'].get('club_intake_enabled',False) is False,'Club intake enabled')
        if self.profile=='member-confirmed-20261117':
            require(state['flags'].get('temporary_intake_enabled',False) is False,'Temporary intake enabled')
            require(state['counts'].get('portal_memberships',0)==0,'Existing portal qualifications require separate review')
        if self.profile in ['preparation','additional-answers','dirt-followup','financial-review','answers-20261114','answers-20261116','club-intake-20261116','club-operations-20261116','club-boundary-20261116','club-followup-20261117','member-confirmed-20261117']:
            require(state['flags'].get('staff_role_requests_enabled', False) is False, 'Staff intake enabled')
        if self.profile in ['confirmed', 'insurance-notices', 'club-region', 'preparation','additional-answers','dirt-followup','financial-review','answers-20261114','answers-20261116','club-intake-20261116','club-operations-20261116','club-boundary-20261116','club-followup-20261117','member-confirmed-20261117']:
            require(state['permission_roles'] in ['OFFICE', 'APPROVER\nCOMMITTEE\nFINANCE\nOFFICE'], 'Unexpected staff permissions')
        elif self.profile in ['club-review-20261118','license-m2-20261118','answers-20261119','answers-20261120','review4-20261120','l05-followup-20261120','dec22-20261122','issued-required-20261123','club-copy-20261124','candidate-20261126','club-list-20261126','roster-20261126','ready-20261126','answers-20261127','answers-20261128','answers-20261129','answers-20261130','answers-20261201','answers-20261202','joining-review-20261202','answers-20261203','club-identity-20261203','club-duties-20261203','member-privacy-20261205','answers-20261207','club-readiness-20261207','members-excel-20261208']:
            require(state['permission_roles'] in ['OFFICE','APPROVER\nCOMMITTEE\nFINANCE\nOFFICE'],'Unexpected staff permissions')
        else:
            require(state['permission_roles'] == 'OFFICE', 'Preview permission is not office-only')
        return {'before': state, 'files': {n: {'old_sha256': sha(self.target(n))} for n in self.order}}

    def cache(self):
        """公開URLや全体再起動を使わず、変更したPHPだけを既存FPMソケットで失効させる。"""
        probe = self.private/('information_cache_'+str(os.getpid())+'.php')
        require(not probe.exists() and not probe.is_symlink(), 'Cache probe path occupied')
        targets = [str(self.target(n)) for n in self.order if n.endswith('.php')]
        if self.profile in ('club-followup-20261218','club-activity-mail-20261218'):
            targets.append(str(self.private/'auth.config.php'))
        code = "<?php $ok=true;foreach(json_decode('"+json.dumps(targets)+"') as $p){$ok=" \
            "(!function_exists('opcache_invalidate') || !opcache_is_script_cached($p) || " \
            "opcache_invalidate($p,true)) && $ok;}if($ok)echo 'INFORMATION_CACHE_OK';"
        st = (self.source/'src/bootstrap.php').stat()
        # 原子作成・非公開0600。例外時にもプローブを残さない。
        try:
            with probe.open('x') as handle:
                os.chmod(probe, 0o600)
                os.chown(probe, st.st_uid, st.st_gid)
                handle.write(code)
            def record(kind, body):
                padding = (-len(body)) % 8
                return struct.pack('!BBHHBB', 1, kind, 1, len(body), padding, 0)+body+b'\0'*padding
            def length(n):
                return bytes([n]) if n < 128 else struct.pack('!I', n | 0x80000000)
            params = {'SCRIPT_FILENAME': str(probe), 'SCRIPT_NAME': '/information_cache.php',
                      'REQUEST_METHOD': 'GET', 'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'gymkinki.com',
                      'REMOTE_ADDR': '127.0.0.1', 'HTTPS': 'on'}
            data = b''.join(length(len(k.encode()))+length(len(v.encode()))+k.encode()+v.encode()
                            for k, v in params.items())
            with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as channel:
                channel.settimeout(20)
                channel.connect(SOCKET)
                channel.sendall(record(1, struct.pack('!HB5x', 1, 0))+record(4, data)+record(4, b'')+record(5, b''))
                response = b''
                while chunk := channel.recv(65536):
                    response += chunk
            require(b'INFORMATION_CACHE_OK' in response, 'Scoped OPcache invalidation failed')
        finally:
            probe.unlink(missing_ok=True)

    def replace(self, source, name, metadata=None):
        """同一ディレクトリでlint・原子renameし、既存所有者とモードを引き継ぐ。"""
        target = self.target(name)
        reference = self.web/'manage/index.php' if name.startswith('public/') else self.source/'src/bootstrap.php'
        st = (target if target.exists() else reference).stat()
        mode, uid, gid = metadata or (st.st_mode & 0o777, st.st_uid, st.st_gid)
        candidate = target.with_name('.information-release-'+str(os.getpid())+target.suffix)
        require(not candidate.exists() and not candidate.is_symlink(), 'Candidate path occupied')
        try:
            with candidate.open('xb') as handle:
                os.chmod(candidate, mode)
                os.chown(candidate, uid, gid)
                handle.write(source.read_bytes())
            if name.endswith('.php'):
                subprocess.run([PHP, '-l', str(candidate)], capture_output=True, check=True)
            os.replace(candidate, target)
        finally:
            candidate.unlink(missing_ok=True)

    def restore(self, backup, manifest, strict=True):
        """後続変更を検査し、profileに従い原本を復元。初回配置の場合だけ新規ファイルを撤去する。"""
        require(manifest.get('profile', 'initial') == self.profile, 'Manifest profile mismatch')
        require(set(manifest['files']) == set(self.order), 'Manifest file allowlist mismatch')
        require(manifest['before']['release_root'] == str(self.source), 'Release root changed')
        for name in self.order:
            spec = manifest['files'][name]
            allowed = [spec['new_sha256']] if strict else [spec['old_sha256'], spec['new_sha256']]
            require(sha(self.target(name)) in allowed, 'Later source change: '+name)
            require((spec['old_sha256'] is not None) == (name in self.existing), 'Unexpected prior file state')
        for name in self.existing:
            require(sha(backup/'original'/name) == manifest['files'][name]['old_sha256'], 'Backup integrity failure')
        # 配置と逆順に復元する。answersは元の試作を維持し、公開入口を撤去しない。
        for name in reversed(self.order):
            if name in self.existing:
                self.replace(backup/'original'/name, name, manifest['files'][name]['metadata'])
            else:
                self.target(name).unlink(missing_ok=True)
            # 旧画面をキャッシュに反映してから共通関数を戻す。
            if (self.profile=='member-profile-20261220' and name=='src/Membership/MembershipService.php') or (self.profile=='mail-login-20261223' and name=='public/entry/login.php') or (self.profile=='club-approval-mail-20261223' and name=='src/Billing/BillingService.php') or (self.profile=='accounting-fees-20261224' and name=='src/Operations/MaterialsReview.php') or (self.profile=='staff-notice-20261222' and name=='public/manage/staff-roles.php') or (self.profile=='core-urls-20261222' and name=='public/manage/bank-settings.php') or (self.profile in ('club-duplicate-cancel-20261221','intake-date-20261223') and name=='public/manage/club-register.php') or (self.profile=='club-fee-notice-20261221' and name=='public/manage/_review-catalog.php') or (self.profile=='general-independent-20261221' and name=='public/manage/assets/operation-help.js') or (self.profile in ('member-prep-20261220','temporary-hold-20261223') and name=='public/manage/billing.php') or (self.profile=='office-records-20261220' and name=='src/Club/ClubService.php') or (self.profile=='club-resend-20261218' and name=='public/manage/club-register.php') or (self.profile=='club-activity-mail-20261218' and name in ('public/manage/club-register.php','src/Billing/BillingService.php')) or name == 'src/bootstrap.php' or (self.profile == 'operation-help-20261215' and name == 'public/manage/information-preview.php'):
                self.cache()
        content = self.source/'src/Content'
        for relative in reversed(manifest.get('created_directories', [])):
            require(self.directory_allowed(relative), 'Unexpected created directory')
            directory = self.source/relative
            require(not directory.is_symlink(), 'Created directory became symlink')
            if directory.is_dir() and not any(directory.iterdir()):
                directory.rmdir()
        if manifest.get('created_content_directory') and content.exists():
            # 後から別のファイルが追加されていた場合は空ディレクトリ以外を削除しない。
            require(not content.is_symlink(), 'Content directory became a symlink')
            if not any(content.iterdir()):
                content.rmdir()
        self.cache()

    def apply(self, stage):
        """全事前条件を満たした時だけバックアップを作り、失敗時は限定したコードを戻す。"""
        expected = json.loads((stage/'payload.json').read_text())
        require(expected.get('profile', 'initial') == self.profile, 'Payload profile mismatch')
        require(set(expected['files']) == set(self.order), 'Payload file allowlist mismatch')
        for name in self.order:
            spec = expected['files'][name]
            require((spec['old_sha256'] is not None) == (name in self.existing), 'Unexpected prior file state')
            require(sha(self.target(name)) == spec['old_sha256'], 'Live source drift: '+name)
            source = stage/name
            require(source.is_file() and not source.is_symlink(), 'Missing staged file: '+name)
            require(sha(source) == spec['new_sha256'], 'Payload hash mismatch: '+name)
            if name.endswith('.php'):
                subprocess.run([PHP, '-l', str(source)], capture_output=True, check=True)
        require(self.preflight()['before'] == expected['before'], 'Protected state changed before apply')
        require(self.backups.is_dir() and not self.backups.is_symlink(), 'Backup directory invalid')
        prefix = {'initial':'information-preview-', 'answers':'information-answers-', 'review':'review-guidance-', 'confirmed':'confirmed-answers-'}.get(self.profile,self.profile+'-')
        backup = self.backups/(prefix+datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ'))
        backup.mkdir(mode=0o700)
        manifest = {**expected, 'profile': self.profile, 'backup': str(backup), 'phase': 'backed_up',
                    'created_content_directory': not (self.source/'src/Content').exists()}
        missing = sorted({str(self.target(name).parent.relative_to(self.source)) for name in self.order
                          if not name.startswith('public/') and not self.target(name).parent.exists()})
        require(all(self.directory_allowed(p) for p in missing), 'Unexpected missing parent')
        manifest['created_directories'] = missing
        for name in self.existing:
            source = self.target(name)
            st = source.stat()
            manifest['files'][name]['metadata'] = [st.st_mode & 0o777, st.st_uid, st.st_gid]
            target = backup/'original'/name
            target.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
            shutil.copyfile(source, target)
            os.chmod(target, 0o600)
            require(sha(target) == manifest['files'][name]['old_sha256'], 'Backup copy mismatch')
        shutil.copyfile(Path(__file__), backup/'deploy_information_preview.py')
        os.chmod(backup/'deploy_information_preview.py', 0o600)
        def save_manifest():
            (backup/'manifest.json').write_text(json.dumps(manifest, indent=2))
            os.chmod(backup/'manifest.json', 0o600)
        save_manifest()
        try:
            for relative in manifest['created_directories']:
                parent = (self.source/'src').stat()
                directory = self.source/relative
                directory.mkdir(mode=parent.st_mode & 0o777)
                os.chown(directory, parent.st_uid, parent.st_gid)
            for name in self.order:
                self.replace(stage/name, name)
                # 新しいマイページが参照する共通認証のメソッドを先に反映する。
                if (self.profile=='member-profile-20261220' and name=='src/Membership/MembershipService.php') or (self.profile=='club-fee-notice-20261221' and name=='src/Club/ClubFeePolicy.php') or (self.profile=='general-independent-20261221' and name=='src/Billing/Eligibility.php') or (self.profile=='member-prep-20261220' and name=='src/Operations/PreparationService.php') or (self.profile=='office-records-20261220' and name=='src/Mail/ClubActivityMail.php') or (self.profile=='staff-notice-20261222' and name=='public/manage/_bootstrap.php') or (self.profile in ('core-urls-20261222','temporary-hold-20261223') and name=='src/Billing/BillingService.php') or (self.profile=='intake-date-20261223' and name=='src/Club/ClubIntakeService.php') or (self.profile=='club-duplicate-cancel-20261221' and name=='public/manage/_club-mail-history.php') or (self.profile=='club-resend-20261218' and name=='src/Mail/ClubActivityMail.php') or (self.profile=='club-activity-mail-20261218' and name=='public/manage/_bootstrap.php') or (self.profile=='club-approval-mail-20261223' and name=='src/Mail/ClubActivityMail.php') or (self.profile=='accounting-fees-20261224' and name=='src/Operations/MaterialsReview.php') or name == 'src/bootstrap.php' or (self.profile in ('portal-entrance-20261214','mail-login-20261223') and name=='src/Auth/SharedAuth.php'):
                    self.cache()
                # 呼び出し元を切り替える前に、共通関数をFPMから読み直せるようにする。
                if self.profile == 'operation-help-20261215' and name == 'public/manage/_office-layout.php':
                    self.cache()
            self.cache()
            require(all(sha(self.target(n)) == expected['files'][n]['new_sha256'] for n in self.order), 'Deployed source mismatch')
            require(self.snapshot() == expected['before'], 'Protected state changed after apply')
        except Exception:
            try:
                self.restore(backup, manifest, strict=False)
            except Exception as error:
                manifest['phase'] = 'rollback_failed'
                save_manifest()
                raise RuntimeError('Rollback incomplete; preserve private dependencies and inspect '+str(backup)) from error
            manifest['phase'] = 'rolled_back'
            save_manifest()
            raise
        manifest['phase'] = 'applied'
        save_manifest()
        return {'status': 'PASS', 'backup': str(backup), 'protected_state_unchanged': True,
                'files': manifest['files'], 'script_sha256': sha(backup/'deploy_information_preview.py')}


def main():
    """rootでの明示モード指定のみ許可。復元対象は私有バックアップ配下の固定manifestに限る。"""
    parser = argparse.ArgumentParser()
    parser.add_argument('--profile', choices=PROFILES, default='initial')
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--preflight', action='store_true')
    group.add_argument('--apply', type=Path, metavar='STAGE')
    group.add_argument('--rollback', type=Path, metavar='BACKUP')
    args = parser.parse_args()
    require(os.geteuid() == 0, 'Root required')
    release = Release(profile=args.profile)
    if args.preflight:
        result = release.preflight()
    elif args.apply:
        result = release.apply(args.apply.resolve(strict=True))
    else:
        backup = args.rollback.resolve(strict=True)
        require(backup.parent == release.backups and not args.rollback.is_symlink(), 'Unexpected backup path')
        manifest = json.loads((backup/'manifest.json').read_text())
        # 復元時は保存済みの固定profileを採用する。初回版のmanifestはinitialとして互換を保つ。
        release = Release(profile=manifest.get('profile', 'initial'))
        require(manifest['phase'] in ['applied', 'backed_up', 'rollback_failed'], 'Backup already restored or invalid')
        before = release.snapshot()
        release.restore(backup, manifest, strict=manifest['phase'] == 'applied')
        require(release.snapshot() == before, 'Protected state changed during rollback')
        manifest['phase'] = 'rolled_back'
        (backup/'manifest.json').write_text(json.dumps(manifest, indent=2))
        result = {'status': 'PASS', 'rollback': True, 'protected_state_unchanged': True}
    print(json.dumps(result))


if __name__ == '__main__':
    main()
