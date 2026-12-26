# Path: tests/information/test_release.py
# 機能: 一時ディレクトリで限定配置・復元・改変検知を検証。本番接続とDB操作は行わない。
import copy
import json
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2]/'scripts'))
import deploy_information_preview as deploy


class LabRelease(deploy.Release):
    """ファイル操作は実行し、DB集計とFPM呼出しだけを架空状態へ置換する。"""
    def snapshot(self):
        staff_enabled = self.profile in ['club-fee-parts-20261226','club-members-20261225','invite-sender-20261215','operation-help-20261215','entry-help-20261215','portal-contact-20261216','club-jaf-20261216','club-refund-20261216','club-refund-20261217', 'club-bank-20261217', 'club-refund-20261218']
        return {'release_root': str(self.source), 'protected_files': {'config': deploy.sha(self.private/'auth.config.php')},
                'business_checksums': 'fixture', 'counts': {'users': 1},
                'flags': {'license_self_service_enabled': False, 'insurance_intents_enabled': False,
                          'yucho_import_enabled': False, 'staff_role_requests_enabled':staff_enabled,
                          'staff_invitations_enabled':staff_enabled,
                          'temporary_intake_enabled':False, 'license_export_enabled':False,
                          'club_intake_enabled':staff_enabled or self.profile=='staff-management-20261215'}, 'years': '2027\tshadow', 'permission_roles': 'OFFICE'}

    def cache(self):
        if getattr(self, 'fail_cache_once', False):
            self.fail_cache_once = False
            raise RuntimeError('Synthetic cache failure')


class ReleaseTest(unittest.TestCase):
    """LINUXの実ファイル権限・symlink・renameを使い、破壊範囲が8ファイル以内か調べる。"""
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='jmrc-information-rollback-')
        self.root = Path(self.temp.name)
        private = self.root/'private/jmrc-portal'
        source = private/'releases/fixture'
        (source/'src').mkdir(parents=True)
        (private/'current').symlink_to(source, target_is_directory=True)
        (private/'auth.config.php').write_text('protected configuration')
        (self.root/'httpdocs/manage/assets').mkdir(parents=True)
        (self.root/'private/jmrc-portal-backups').mkdir()
        self.release = LabRelease(self.root)
        for name in deploy.EXISTING:
            target = self.release.target(name)
            target.write_text('<?php // original '+name+'\n')
            target.chmod(0o640)
        self.stage = self.root/'stage'
        for name in deploy.ORDER:
            target = self.stage/name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text('<?php // replacement '+name+'\n' if name.endswith('.php') else 'body{}')
        self.payload = self.release.preflight()
        for name in deploy.ORDER:
            self.payload['files'][name]['new_sha256'] = deploy.sha(self.stage/name)
        self.write_payload()
        # PHP構文は隔離PHP8.4・本番配置前lintで別途検査。ここは復元境界の試験に限定する。
        self.saved_php = deploy.PHP
        deploy.PHP = '/usr/bin/true'

    def test_answers28_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('answers-20261128');before=update.preflight()
        self.assertEqual(set(update.order),{'src/Series/SeriesRules.php','src/Content/information-catalog.php','src/Content/information-template.php','public/manage/_review-catalog.php'})
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_privacy_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('member-privacy-20261205');before=update.preflight()
        self.assertEqual(len(update.order),6)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_members_excel_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('members-excel-20261208');before=update.preflight()
        self.assertEqual(len(update.order),2)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_members_excel_failure_restores(self):
        update,_=self.confirmed_stage('members-excel-20261208');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_members_excel_keeps_intake_closed(self):
        update,_=self.confirmed_stage('members-excel-20261208');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_club_readiness_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('club-readiness-20261207');before=update.preflight()
        self.assertEqual(len(update.order),3)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_club_readiness_failure_restores(self):
        update,_=self.confirmed_stage('club-readiness-20261207');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_readiness_keeps_intake_closed(self):
        update,_=self.confirmed_stage('club-readiness-20261207');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_answers07_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('answers-20261207');before=update.preflight()
        self.assertEqual(len(update.order),5)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_answers07_failure_restores(self):
        update,_=self.confirmed_stage('answers-20261207');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answers07_keeps_intake_closed(self):
        update,_=self.confirmed_stage('answers-20261207');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_privacy_partial_failure_restores(self):
        update,_=self.confirmed_stage('member-privacy-20261205');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_privacy_held_flags(self):
        update,_=self.confirmed_stage('member-privacy-20261205');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_club_identity_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('club-identity-20261203');before=update.preflight()
        self.assertEqual(update.order,['src/Club/ClubIntakeService.php'])
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_club_identity_partial_failure_restores(self):
        update,_=self.confirmed_stage('club-identity-20261203');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_identity_held_flags(self):
        update,_=self.confirmed_stage('club-identity-20261203');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_answers28_partial_failure_restores(self):
        update,_=self.confirmed_stage('answers-20261128');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answers28_held_flags(self):
        update,_=self.confirmed_stage('answers-20261128');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True
            update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_answers29_roundtrip_and_scope(self):
        update,_=self.confirmed_stage('answers-20261129');before=update.preflight()
        self.assertEqual(len(update.order),9)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/entrant/entries.php')

    def test_answers29_partial_failure_restores(self):
        update,_=self.confirmed_stage('answers-20261129');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answers29_held_flags(self):
        update,_=self.confirmed_stage('answers-20261129');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def tearDown(self):
        deploy.PHP = self.saved_php
        self.temp.cleanup()

    def write_payload(self):
        (self.stage/'payload.json').write_text(json.dumps(self.payload))

    def deployed(self):
        result = self.release.apply(self.stage)
        backup = Path(result['backup'])
        return backup, json.loads((backup/'manifest.json').read_text())

    def hashes(self):
        return {n: deploy.sha(self.release.target(n)) for n in deploy.ORDER}

    def assert_original(self):
        self.assertEqual(self.hashes(), {n: s['old_sha256'] for n, s in self.payload['files'].items()})
        self.assertEqual(self.release.snapshot(), self.payload['before'])

    def test_apply_and_restore(self):
        backup, manifest = self.deployed()
        self.assertEqual(backup.stat().st_mode & 0o777, 0o700)
        self.assertEqual((backup/'manifest.json').stat().st_mode & 0o777, 0o600)
        self.assertEqual(self.hashes(), {n: s['new_sha256'] for n, s in self.payload['files'].items()})
        self.release.restore(backup, manifest)
        self.assert_original()
        self.assertFalse((self.release.source/'src/Content').exists())
        for name in deploy.EXISTING:
            self.assertEqual(self.release.target(name).stat().st_mode & 0o777, 0o640)

    def test_club_review_profile_roundtrip(self):
        update,payload=self.confirmed_stage('club-review-20261118')
        before=update.preflight()
        result=update.apply(self.stage);backup=Path(result['backup']);manifest=json.loads((backup/'manifest.json').read_text())
        update.restore(backup,manifest)
        self.assertEqual(update.preflight(),before)

    def test_answer19_profile_roundtrip(self):
        update,_=self.confirmed_stage('answers-20261119');before=update.preflight()
        self.assertEqual(len(update.order),8)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_answer19_partial_restore(self):
        update,_=self.confirmed_stage('answers-20261119');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):
            update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answer20_roundtrip_and_held(self):
        update,_=self.confirmed_stage('answers-20261120');before=update.preflight()
        self.assertEqual(len(update.order),6)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        state=update.snapshot();state['flags']['club_intake_enabled']=True;update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Intake or roles enabled'):update.preflight()

    def test_answer20_partial_restore(self):
        update,_=self.confirmed_stage('answers-20261120');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_review4_roundtrip_and_held(self):
        update,_=self.confirmed_stage('review4-20261120');before=update.preflight()
        self.assertEqual(len(update.order),6)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        state=update.snapshot();state['flags']['club_intake_enabled']=True;update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Intake or roles enabled'):update.preflight()

    def test_review4_partial_restore(self):
        update,_=self.confirmed_stage('review4-20261120');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_l05_followup_roundtrip_and_held(self):
        update,_=self.confirmed_stage('l05-followup-20261120');before=update.preflight()
        self.assertEqual(update.order,['public/manage/licenses.php'])
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        state=update.snapshot();state['flags']['license_export_enabled']=True;update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'License export enabled'):update.preflight()

    def test_l05_followup_partial_restore(self):
        update,_=self.confirmed_stage('l05-followup-20261120');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_dec22_roundtrip_and_held(self):
        update,_=self.confirmed_stage('dec22-20261122');before=update.preflight()
        self.assertEqual(len(update.order),4)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        state=update.snapshot();state['flags']['club_intake_enabled']=True;update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Intake or roles enabled'):update.preflight()

    def test_dec22_partial_restore(self):
        update,_=self.confirmed_stage('dec22-20261122');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_ready26_roundtrip(self):
        update,_=self.confirmed_stage('ready-20261126');before=update.preflight()
        result=update.apply(self.stage);self.assertEqual(len(result['files']),2)
        backup=Path(result['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_ready26_cache_failure(self):
        update,_=self.confirmed_stage('ready-20261126');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answers27_roundtrip(self):
        update,_=self.confirmed_stage('answers-20261127');before=update.preflight()
        self.assertEqual(set(update.order),{'src/Club/ClubFeePolicy.php','src/Club/ClubRegistrationData.php','src/Club/ClubReviewClosure.php','public/manage/club-register.php','public/manage/preparation.php'})
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_answers27_partial_restore(self):
        update,_=self.confirmed_stage('answers-20261127');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answers27_refuses_open_intake(self):
        update,_=self.confirmed_stage('answers-20261127');state=update.snapshot();state['flags']['club_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Intake or roles enabled'):update.preflight()

    def test_roster26_roundtrip(self):
        update,_=self.confirmed_stage('roster-20261126');before=update.preflight()
        self.assertEqual(len(update.order),5)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_roster26_cache_failure(self):
        update,_=self.confirmed_stage('roster-20261126');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_list26_roundtrip(self):
        update,_=self.confirmed_stage('club-list-20261126');before=update.preflight()
        result=update.apply(self.stage);self.assertEqual(len(result['files']),2)
        self.assertEqual(update.snapshot(),before['before'])
        backup=Path(result['backup']);manifest=json.loads((backup/'manifest.json').read_text())
        update.restore(backup,manifest,strict=True)
        self.assertEqual(update.preflight()['files'],before['files'])

    def test_club_list26_cache_failure(self):
        update,_=self.confirmed_stage('club-list-20261126');before=update.preflight();update.fail_cache_once=True
        with self.assertRaises(RuntimeError):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_candidate26_roundtrip(self):
        update,_=self.confirmed_stage('candidate-20261126');before=update.preflight()
        self.assertEqual(len(update.order),4)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_candidate26_partial_restore(self):
        update,_=self.confirmed_stage('candidate-20261126');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_copy24_roundtrip(self):
        update,_=self.confirmed_stage('club-copy-20261124');before=update.preflight()
        self.assertEqual(len(update.order),2)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_club_copy24_partial_restore(self):
        update,_=self.confirmed_stage('club-copy-20261124');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_issued23_roundtrip_and_held(self):
        update,_=self.confirmed_stage('issued-required-20261123');before=update.preflight()
        self.assertEqual(len(update.order),6)
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)
        state=update.snapshot();state['flags']['license_self_service_enabled']=True;update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Held feature enabled'):update.preflight()

    def test_issued23_partial_restore(self):
        update,_=self.confirmed_stage('issued-required-20261123');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'cache'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_license_m2_roundtrip(self):
        update,_=self.confirmed_stage('license-m2-20261118');before=update.preflight()
        self.assertIn('scripts/license_migrate.php',update.order);self.assertEqual(len(update.order),16)
        self.assertLess(update.order.index('src/bootstrap.php'),update.order.index('src/License/LicenseService.php'))
        result=update.apply(self.stage);backup=Path(result['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_license_m2_partial_restore(self):
        update,_=self.confirmed_stage('license-m2-20261118');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_license_m2_refuses_export_open(self):
        update,_=self.confirmed_stage('license-m2-20261118');original=update.snapshot
        update.snapshot=lambda:{**original(),'flags':{**original()['flags'],'license_export_enabled':True}}
        with self.assertRaisesRegex(RuntimeError,'License export enabled'):update.preflight()

    def test_club_review_profile_rejects_intake(self):
        update,_=self.confirmed_stage('club-review-20261118')
        original=update.snapshot
        update.snapshot=lambda:{**original(),'flags':{**original()['flags'],'club_intake_enabled':True}}
        with self.assertRaisesRegex(RuntimeError,'Intake or roles enabled'):update.preflight()

    def test_club_review_profile_partial_restore(self):
        update,payload=self.confirmed_stage('club-review-20261118');update.fail_cache_once=True
        before=update.preflight()
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_bad_payload_refused_before_backup(self):
        (self.stage/deploy.ORDER[0]).write_text('changed')
        with self.assertRaisesRegex(RuntimeError, 'Payload hash mismatch'):
            self.release.apply(self.stage)
        self.assert_original()
        self.assertEqual(list(self.release.backups.iterdir()), [])

    def test_live_drift_refused(self):
        self.release.target('public/manage/index.php').write_text('later change')
        before = self.hashes()
        with self.assertRaisesRegex(RuntimeError, 'Live source drift'):
            self.release.apply(self.stage)
        self.assertEqual(self.hashes(), before)

    def test_protected_drift_refused(self):
        (self.release.private/'auth.config.php').write_text('later configuration')
        with self.assertRaisesRegex(RuntimeError, 'Protected state changed'):
            self.release.apply(self.stage)
        self.assertEqual(list(self.release.backups.iterdir()), [])

    def test_rollback_later_edit_refused_before_changes(self):
        backup, manifest = self.deployed()
        self.release.target('src/Content/information-template.php').write_text('later change')
        before = self.hashes()
        with self.assertRaisesRegex(RuntimeError, 'Later source change'):
            self.release.restore(backup, manifest)
        self.assertEqual(self.hashes(), before)

    def test_corrupt_backup_refused_before_changes(self):
        backup, manifest = self.deployed()
        (backup/'original/src/bootstrap.php').write_text('bad backup')
        before = self.hashes()
        with self.assertRaisesRegex(RuntimeError, 'Backup integrity failure'):
            self.release.restore(backup, manifest)
        self.assertEqual(self.hashes(), before)

    def test_symlink_parent_refused(self):
        outside = self.root/'outside'
        outside.mkdir()
        (self.release.source/'src/Content').symlink_to(outside, target_is_directory=True)
        with self.assertRaisesRegex(RuntimeError, 'Symlink in target'):
            self.release.apply(self.stage)
        self.assertEqual(list(outside.iterdir()), [])

    def test_changed_current_refused(self):
        alternate = self.release.private/'releases/other'
        alternate.mkdir()
        (self.release.private/'current').unlink()
        (self.release.private/'current').symlink_to(alternate)
        with self.assertRaisesRegex(RuntimeError, 'Current release changed'):
            self.release.target('src/bootstrap.php')

    def test_partial_apply_restores_automatically(self):
        self.release.fail_cache_once = True
        with self.assertRaisesRegex(RuntimeError, 'Synthetic cache failure'):
            self.release.apply(self.stage)
        self.assert_original()
        backup = next(self.release.backups.iterdir())
        self.assertEqual(json.loads((backup/'manifest.json').read_text())['phase'], 'rolled_back')

    def test_extra_file_payload_refused(self):
        self.payload['files']['public/manage/../../entry/login.php'] = {}
        self.write_payload()
        with self.assertRaisesRegex(RuntimeError, 'allowlist mismatch'):
            self.release.apply(self.stage)
        self.assertEqual(list(self.release.backups.iterdir()), [])

    def test_unrelated_added_file_retained(self):
        backup, manifest = self.deployed()
        extra = self.release.source/'src/Content/later.txt'
        extra.write_text('unrelated')
        self.release.restore(backup, manifest)
        self.assert_original()
        self.assertEqual(extra.read_text(), 'unrelated')

    def test_non_office_permission_refused(self):
        state = self.release.snapshot()
        state['permission_roles'] = 'FINANCE\nOFFICE'
        self.release.snapshot = lambda: copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError, 'not office-only'):
            self.release.preflight()

    def test_answers_update_and_restore_keeps_original_preview(self):
        # 初回配置の後に3ファイルだけを更新し、回答版の復元では初回試作の5新規ファイルも残す。
        self.deployed()
        baseline = self.hashes()
        update = LabRelease(self.root, profile='answers')
        payload = update.preflight()
        payload['profile'] = 'answers'
        for name in update.order:
            (self.stage/name).write_text('<?php // answers update '+name+'\n')
            payload['files'][name]['new_sha256'] = deploy.sha(self.stage/name)
        (self.stage/'payload.json').write_text(json.dumps(payload))
        backup = Path(update.apply(self.stage)['backup'])
        manifest = json.loads((backup/'manifest.json').read_text())
        self.assertEqual(manifest['profile'], 'answers')
        self.assertEqual(len(manifest['files']), 3)
        update.restore(backup, manifest)
        self.assertEqual(self.hashes(), baseline)
        self.assertTrue(self.release.target('public/manage/information-preview.php').is_file())

    def test_answers_profile_refuses_bootstrap(self):
        with self.assertRaisesRegex(RuntimeError, 'allowlist'):
            LabRelease(self.root, profile='answers').target('src/bootstrap.php')

    def test_review_profile_restores_three_existing_files(self):
        self.deployed()
        baseline = self.hashes()
        update = LabRelease(self.root, profile='review')
        for name in update.order:
            if not update.target(name).exists():
                update.target(name).write_text('<?php // original review helper\n')
            destination = self.stage/name
            destination.parent.mkdir(parents=True, exist_ok=True)
            destination.write_text('<?php // updated review guidance\n')
        payload = update.preflight()
        payload['profile'] = 'review'
        for name in update.order:
            payload['files'][name]['new_sha256'] = deploy.sha(self.stage/name)
        (self.stage/'payload.json').write_text(json.dumps(payload))
        result = update.apply(self.stage)
        backup = Path(result['backup'])
        self.assertTrue(backup.name.startswith('review-guidance-'))
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(self.hashes(), baseline)
        for name in update.order:
            self.assertEqual(deploy.sha(update.target(name)), payload['files'][name]['old_sha256'])
        with self.assertRaisesRegex(RuntimeError, 'allowlist'):
            update.target('public/manage/index.php')

    def test_profile_mismatch_refused(self):
        self.payload['profile'] = 'answers'
        self.write_payload()
        with self.assertRaisesRegex(RuntimeError, 'profile mismatch'):
            self.release.apply(self.stage)
        self.assert_original()

    def confirmed_stage(self, profile='confirmed'):
        """21ファイルの本番相当配置を準備し、新しいSeries/Eventsディレクトリは未作成にする。"""
        self.deployed()
        update = LabRelease(self.root, profile=profile)
        for name in update.existing:
            path = update.target(name)
            path.parent.mkdir(parents=True, exist_ok=True)
            if not path.exists():
                path.write_text('<?php // original confirmed dependency\n')
                path.chmod(0o640)
        payload = update.preflight()
        payload['profile'] = profile
        for name in update.order:
            path = self.stage/name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text('<?php // confirmed update '+name+'\n')
            payload['files'][name]['new_sha256'] = deploy.sha(path)
        (self.stage/'payload.json').write_text(json.dumps(payload))
        return update, payload

    def test_club_fee_parts_restore(self):
        # N61。追加した内訳確認と既存画面の復元を確認し、他の入口を対象にできないことも検証する。
        (self.release.source/'src/Club').mkdir(parents=True,exist_ok=True)
        update,_=self.confirmed_stage('club-fee-parts-20261226')
        self.assertEqual(set(update.order)-set(update.existing),{'public/manage/club-fee-parts.php','src/Club/ClubFeeParts.php'})
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/login.php')
        before=update.preflight()
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_club_fee_parts_failure_restores(self):
        # キャッシュ更新に失敗した場合も、内訳確認の入口と依存先を一緒に戻す。
        (self.release.source/'src/Club').mkdir(parents=True,exist_ok=True)
        update,_=self.confirmed_stage('club-fee-parts-20261226')
        before=update.preflight()
        update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):
            update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_members_restore(self):
        # N75。追加した名簿と既存画面の復元を確認し、他の入口を対象にできないことも検証する。
        (self.release.source/'src/Profile').mkdir(parents=True,exist_ok=True)
        update,_=self.confirmed_stage('club-members-20261225')
        self.assertEqual(set(update.order)-set(update.existing),{'public/manage/club-members.php','src/Profile/ClubMemberRoster.php'})
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/login.php')
        before=update.preflight()
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(update.preflight(),before)

    def test_club_members_failure_restores(self):
        # キャッシュ更新に失敗した場合も、名簿の入口と依存先を一緒に戻す。
        (self.release.source/'src/Profile').mkdir(parents=True,exist_ok=True)
        update,_=self.confirmed_stage('club-members-20261225')
        before=update.preflight()
        update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):
            update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_refund_roundtrip(self):
        # 旧入口を復旧し、今回新設した画面・サービスだけを取り除く。
        # 本番には年度申請サービスがあり、親ディレクトリは既存。
        (self.release.source/'src/Club').mkdir(parents=True,exist_ok=True)
        update,payload=self.confirmed_stage('club-refund-20261216')
        self.assertEqual(update.order,['src/Club/ClubRefundAccount.php', 'public/manage/club-refund.php', 'src/Club/ClubService.php', 'public/manage/clubs.php', 'public/manage/index.php'])
        self.assertEqual(update.order[2:],update.existing)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/clubregist.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_refund_review_roundtrip(self):
        # 既存の共通ヘッダーを含む四つだけを配置し、全て元のハッシュに戻す。
        update,payload=self.confirmed_stage('club-refund-20261217')
        self.assertEqual(update.order,['src/Club/ClubRefundAccount.php', 'public/manage/club-refund.php', 'public/manage/index.php', 'public/entry/common/header.php'])
        self.assertEqual(update.order,update.existing)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/clubregist.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_club_bank_roundtrip(self):
        # クラブの登録と編集に使う四つだけを配置し、全て元のハッシュに戻す。
        update,payload=self.confirmed_stage('club-bank-20261217')
        self.assertEqual(update.order,['public/entry/update_profile.php', 'public/entry/mypage.php', 'public/entry/clubregist.php', 'public/entry/register_handler.php'])
        self.assertEqual(update.order,update.existing)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/common/header.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_refund_amount_roundtrip(self):
        # 返金と会計確認に使う七つだけを配置し、全て元のハッシュに戻す。
        update,payload=self.confirmed_stage('club-refund-20261218')
        self.assertEqual(update.order,['src/Club/ClubRefundAccount.php', 'src/Operations/AccountingWorkflow.php', 'src/Operations/MaterialsReview.php', 'public/manage/_accounting-workflow.php', 'public/manage/accounting-review.php', 'public/manage/club-refund.php', 'public/manage/index.php'])
        self.assertEqual(update.order,update.existing)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/common/header.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_club_jaf_roundtrip(self):
        # 新しい七つの配置対象と復元結果を検証する。
        update,payload=self.confirmed_stage('club-jaf-20261216')
        self.assertEqual(update.order,['src/Club/ClubIntakeService.php', 'src/Club/ClubRegistrationData.php', 'src/Profile/EntryProfile.php', 'public/manage/assets/club-intake.js', 'public/manage/assets/operation-help.js', 'public/manage/clubs.php', 'public/manage/club-register.php'])
        self.assertEqual(update.order,update.existing)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/clubregist.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_portal_contact_roundtrip(self):
        # 既存エントリーと権限・受付設定は配置対象にしない。
        update,payload=self.confirmed_stage('portal-contact-20261216')
        self.assertEqual(update.order,['public/manage/assets/dashboard.css','public/manage/index.php',
                                       'public/manage/club-register.php','public/manage/memberships.php'])
        self.assertEqual(update.order,update.existing)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/login.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_entry_help_roundtrip(self):
        # エントリー送信処理には触れず、既存の共通JSと入口の3画面を元に戻せる。
        update,payload=self.confirmed_stage('entry-help-20261215')
        self.assertEqual(update.order,['public/manage/assets/operation-help.js','public/entry/login.php',
                                       'public/entry/clubregist.php','public/entry/regist.php'])
        self.assertEqual(update.existing,update.order)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):
            update.target('public/entry/register_handler.php')
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_operation_help_roundtrip(self):
        # 実際の画面を配置し、15ファイルの復元と新しいCSS・JSだけの撤去を確認する。
        update,payload=self.confirmed_stage('operation-help-20261215')
        prior={n:deploy.sha(update.target(n)) for n in update.order}
        self.assertEqual(len(prior),17)
        self.assertEqual([n for n,v in prior.items() if v is None],
                         ['public/manage/assets/operation-help.css','public/manage/assets/operation-help.js'])
        self.assertTrue(all(n.startswith('public/manage/') or n=='src/Content/information-template.php' for n in prior))
        for name in update.order:
            target=self.stage/name
            target.write_bytes((Path(__file__).resolve().parents[2]/name).read_bytes())
            payload['files'][name]['new_sha256']=deploy.sha(target)
        (self.stage/'payload.json').write_text(json.dumps(payload))
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(prior,{n:deploy.sha(update.target(n)) for n in prior})
        self.assertEqual(update.snapshot(),payload['before'])

    def test_operation_help_cache_failure_restores_sources(self):
        # 共通関数の配置直後に失敗しても、後続画面を含め配置前の状態に戻す。
        update,payload=self.confirmed_stage('operation-help-20261215')
        update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):
            update.apply(self.stage)
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        self.assertEqual(update.snapshot(),payload['before'])

    def test_invite_sender_roundtrip(self):
        # 既存の送信機能や設定を巻き戻さず、招待関連の2ファイルだけを復元する。
        update,payload=self.confirmed_stage('invite-sender-20261215')
        self.assertEqual(update.order,['src/Mail/PortalMailer.php','src/Auth/StaffInvitations.php'])
        prior={n:deploy.sha(update.target(n)) for n in update.order}
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(prior,{n:deploy.sha(update.target(n)) for n in prior})
        self.assertEqual(update.snapshot(),payload['before'])

    def test_staff_management_roundtrip(self):
        # 実ファイルを対象に、追加した3ファイルと置換した5ファイルを原状復帰する。
        update,payload=self.confirmed_stage('staff-management-20261215')
        prior={n:deploy.sha(update.target(n)) for n in update.order}
        self.assertEqual(len(prior),8)
        self.assertEqual(sum(v is None for v in prior.values()),3)
        self.assertFalse(any(n.startswith('public/entry/') for n in prior))
        for name in update.order:
            target=self.stage/name
            target.write_bytes((Path(__file__).resolve().parents[2]/name).read_bytes())
            payload['files'][name]['new_sha256']=deploy.sha(target)
        (self.stage/'payload.json').write_text(json.dumps(payload))
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(prior,{n:deploy.sha(update.target(n)) for n in prior})
        self.assertEqual(update.snapshot(),payload['before'])

    def test_domain_build_roundtrip_keeps_settings_and_other_code(self):
        update,_=self.confirmed_stage('domain-build-20261210');original={n:deploy.sha(update.target(n)) for n in update.order}
        config_before=deploy.sha(update.private/'auth.config.php');unrelated=update.web/'entry/common/parallel.php';unrelated.write_text('<?php // preserve parallel edit\n')
        backup=Path(update.apply(self.stage)['backup']);manifest=json.loads((backup/'manifest.json').read_text())
        update.restore(backup,manifest,strict=True)
        self.assertEqual(original,{n:deploy.sha(update.target(n)) for n in update.order})
        self.assertEqual(config_before,deploy.sha(update.private/'auth.config.php'));self.assertIn('preserve parallel edit',unrelated.read_text())

    def test_domain_build_refuses_open_intake_and_grant_requests(self):
        update,_=self.confirmed_stage('domain-build-20261210');state=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            with self.subTest(flag=flag):
                changed=copy.deepcopy(state);changed['flags'][flag]=True;update.snapshot=lambda:changed
                with self.assertRaises(RuntimeError):update.preflight()

    def test_domain_services_roundtrip_keeps_other_files_and_auth(self):
        update,_=self.confirmed_stage('domain-services-20261210');before=update.snapshot()
        old={n:deploy.sha(update.target(n)) for n in update.order};backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()),strict=True)
        self.assertEqual(before,update.snapshot());self.assertEqual(old,{n:deploy.sha(update.target(n)) for n in update.order})

    def test_insurance_notices_restore_only_two_existing_files(self):
        update, payload = self.confirmed_stage('insurance-notices')
        self.assertEqual(set(update.order), {'src/Insurance/InsuranceWorkbook.php', 'public/manage/insurance.php'})
        result = update.apply(self.stage)
        backup = Path(result['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        with self.assertRaisesRegex(RuntimeError, 'allowlist'):
            update.target('src/bootstrap.php')

    def test_confirmed_profile_roundtrip(self):
        update, payload = self.confirmed_stage()
        result = update.apply(self.stage)
        backup = Path(result['backup'])
        manifest = json.loads((backup/'manifest.json').read_text())
        self.assertEqual(len(manifest['files']), 21)
        self.assertEqual(manifest['created_directories'], ['src/Events', 'src/Series'])
        update.restore(backup, manifest)
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        self.assertFalse((update.source/'src/Events').exists())
        self.assertFalse((update.source/'src/Series').exists())

    def test_club_region_updates_only_five_existing_files(self):
        update, payload = self.confirmed_stage('club-region')
        self.assertEqual(set(update.order), {'src/Club/ClubFeePolicy.php','src/Content/information-catalog.php',*deploy.REVIEW_FILES})
        backup = Path(update.apply(self.stage)['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        with self.assertRaisesRegex(RuntimeError, 'allowlist'):
            update.target('src/bootstrap.php')

    def test_confirmed_cache_failure_restores_helpers_and_bootstrap(self):
        update, payload = self.confirmed_stage()
        update.fail_cache_once = True
        with self.assertRaisesRegex(RuntimeError, 'Synthetic cache failure'):
            update.apply(self.stage)
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])

    def test_confirmed_accepts_only_confirmed_staff_permissions(self):
        update, _ = self.confirmed_stage()
        state = update.snapshot()
        state['permission_roles'] = 'APPROVER\nCOMMITTEE\nFINANCE\nOFFICE'
        update.snapshot = lambda: copy.deepcopy(state)
        update.preflight()
        state['permission_roles'] += '\nCLUB_REP'
        with self.assertRaisesRegex(RuntimeError, 'Unexpected staff permissions'):
            update.preflight()

    def test_confirmed_never_targets_entry_or_config(self):
        update = LabRelease(self.root, profile='confirmed')
        for name in ['public/entry/login.php', 'auth.config.php', '../users.sql']:
            with self.assertRaisesRegex(RuntimeError, 'allowlist'):
                update.target(name)

    def test_preparation_roundtrip_and_no_settings_changes(self):
        update, payload = self.confirmed_stage('preparation')
        backup = Path(update.apply(self.stage)['backup'])
        self.assertEqual(json.loads((backup/'manifest.json').read_text())['created_directories'], ['src/Operations'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        self.assertFalse((update.source/'src/Operations').exists())
        for name in ['auth.config.php', 'public/entry/login.php', 'design/phase2/001_portal_schema.sql']:
            with self.assertRaisesRegex(RuntimeError, 'allowlist'):
                update.target(name)

    def test_preparation_refuses_open_staff_intake(self):
        update, _ = self.confirmed_stage('preparation')
        state = update.snapshot()
        state['flags']['staff_role_requests_enabled'] = True
        update.snapshot = lambda: copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError, 'Staff intake enabled'):
            update.preflight()

    def test_preparation_partial_apply_restores_new_dependencies(self):
        update, payload = self.confirmed_stage('preparation')
        update.fail_cache_once = True
        with self.assertRaisesRegex(RuntimeError, 'Synthetic cache failure'):
            update.apply(self.stage)
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        self.assertFalse((update.source/'src/Operations').exists())


    def test_financial_review_roundtrip_and_protected_scope(self):
        update, payload = self.confirmed_stage('financial-review')
        self.assertEqual(len(update.order), 11)
        self.assertEqual(len(update.existing), 5)
        backup = Path(update.apply(self.stage)['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name in update.order:
            self.assertEqual(deploy.sha(update.target(name)), payload['files'][name]['old_sha256'])
        for name in ['public/entry/login.php','auth.config.php','src/Billing/BillingService.php','design/phase2/001_portal_schema.sql']:
            with self.assertRaisesRegex(RuntimeError, 'allowlist'):
                update.target(name)

    def test_financial_review_failure_restores_new_and_existing_files(self):
        update, payload = self.confirmed_stage('financial-review')
        update.fail_cache_once = True
        with self.assertRaisesRegex(RuntimeError, 'Synthetic cache failure'):
            update.apply(self.stage)
        for name in update.order:
            self.assertEqual(deploy.sha(update.target(name)), payload['files'][name]['old_sha256'])

    def test_dirt_followup_roundtrip(self):
        update, payload = self.confirmed_stage('dirt-followup')
        self.assertEqual(len(update.order), 9)
        self.assertTrue(all(not n.startswith('integration/') for n in update.order))
        backup = Path(update.apply(self.stage)['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name in update.order:
            self.assertEqual(deploy.sha(update.target(name)), payload['files'][name]['old_sha256'])

    def test_nov14_roundtrip(self):
        update, payload = self.confirmed_stage('answers-20261114')
        (update.source/'src/Club').mkdir(exist_ok=True)
        backup = Path(update.apply(self.stage)['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        for name in ['public/entry/login.php', 'auth.config.php']:
            with self.assertRaisesRegex(RuntimeError, 'allowlist'):
                update.target(name)

    def test_nov16_roundtrip(self):
        update, payload = self.confirmed_stage('answers-20261116')
        self.assertEqual(len(update.order), 12)
        backup = Path(update.apply(self.stage)['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        for name in ['public/entry/login.php', 'auth.config.php', 'design/phase2/001_portal_schema.sql']:
            with self.assertRaisesRegex(RuntimeError, 'allowlist'):
                update.target(name)

    def test_nov16_failed_apply_restores(self):
        update, payload = self.confirmed_stage('answers-20261116')
        update.fail_cache_once = True
        with self.assertRaisesRegex(RuntimeError, 'Synthetic cache failure'):
            update.apply(self.stage)
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])

    def test_additional_answers_roundtrip(self):
        update, payload = self.confirmed_stage('additional-answers')
        backup = Path(update.apply(self.stage)['backup'])
        update.restore(backup, json.loads((backup/'manifest.json').read_text()))
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])
        for name in ['public/entry/login.php','auth.config.php','design/phase2/012_editor_drafts.sql']:
            with self.assertRaisesRegex(RuntimeError, 'allowlist'):
                update.target(name)

    def test_additional_answers_partial_apply_restores(self):
        update, payload = self.confirmed_stage('additional-answers')
        update.fail_cache_once = True
        with self.assertRaisesRegex(RuntimeError, 'Synthetic cache failure'):
            update.apply(self.stage)
        for name, spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)), spec['old_sha256'])


    def test_club_intake_roundtrip_preserves_entry_and_settings(self):
        update,payload=self.confirmed_stage('club-intake-20261116')
        self.assertEqual(len(update.order),21)
        backup=Path(update.apply(self.stage)['backup'])
        update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        for name in ['auth.config.php','public/entry/login.php','design/phase2/013_club_intake.sql']:
            with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target(name)

    def test_club_intake_refuses_open_reception(self):
        update,_=self.confirmed_stage('club-intake-20261116')
        state=update.snapshot();state['flags']['club_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Club intake enabled'):update.preflight()

    def test_club_intake_partial_failure_restores(self):
        update,payload=self.confirmed_stage('club-intake-20261116');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():
            self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def operations_stage(self):
        update,payload=self.confirmed_stage('club-operations-20261116')
        for name in ['Club','Profile']:(update.source/'src'/name).mkdir(exist_ok=True)
        return update,payload

    def test_club_operations_roundtrip_and_scope(self):
        update,payload=self.operations_stage();self.assertEqual(len(update.order),10)
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        for name in ['auth.config.php','public/entry/mypage.php','design/phase2/013_club_intake.sql']:
            with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target(name)

    def test_club_operations_partial_failure_restores(self):
        update,payload=self.operations_stage();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_club_operations_requires_held_intake(self):
        update,_=self.operations_stage();state=update.snapshot();state['flags']['club_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Club intake enabled'):update.preflight()

    def test_club_boundary_roundtrip_and_scope(self):
        update,payload=self.confirmed_stage('club-boundary-20261116')
        self.assertEqual(set(update.order),{'src/Operations/PreparationService.php','public/manage/preparation.php'})
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        for name in ['auth.config.php','public/entry/entrant/entries.php','src/Club/ClubIntakeService.php']:
            with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target(name)

    def test_club_boundary_partial_failure_restores(self):
        update,payload=self.confirmed_stage('club-boundary-20261116');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_club_boundary_requires_held_intake(self):
        update,_=self.confirmed_stage('club-boundary-20261116');state=update.snapshot();state['flags']['club_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Club intake enabled'):update.preflight()

    def test_club_followup_roundtrip_and_scope(self):
        update,payload=self.confirmed_stage('club-followup-20261117')
        self.assertEqual(update.order,['public/manage/preparation.php'])
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        self.assertEqual(deploy.sha(update.target(update.order[0])),payload['files'][update.order[0]]['old_sha256'])
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('src/Club/ClubIntakeService.php')

    def test_club_followup_partial_failure_restores(self):
        update,payload=self.confirmed_stage('club-followup-20261117');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_club_followup_requires_held_intake(self):
        update,_=self.confirmed_stage('club-followup-20261117');state=update.snapshot();state['flags']['club_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Club intake enabled'):update.preflight()

    def test_member_confirmed_roundtrip_and_scope(self):
        update,payload=self.confirmed_stage('member-confirmed-20261117')
        self.assertEqual(set(update.order),{'src/Billing/Eligibility.php','src/Membership/MembershipService.php','public/manage/memberships.php','public/manage/licenses.php','public/manage/preparation.php'})
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('public/entry/common/portal_billing.php')

    def test_member_confirmed_partial_failure_restores(self):
        update,payload=self.confirmed_stage('member-confirmed-20261117');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_member_confirmed_requires_held_temporary(self):
        update,_=self.confirmed_stage('member-confirmed-20261117');state=update.snapshot();state['flags']['temporary_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Temporary intake enabled'):update.preflight()

    def test_member_confirmed_requires_empty_memberships(self):
        update,_=self.confirmed_stage('member-confirmed-20261117');state=update.snapshot();state['counts']={'portal_memberships':1}
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Existing portal qualifications'):update.preflight()

    def test_answer30_roundtrip_and_scope(self):
        update,payload=self.confirmed_stage('answers-20261130')
        self.assertEqual(len(update.order),6)
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('integration/jmrckinki/login.php')
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_answer30_cache_failure_restores(self):
        update,payload=self.confirmed_stage('answers-20261130');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_answer30_reception_must_remain_held(self):
        update,_=self.confirmed_stage('answers-20261130');state=update.snapshot();state['flags']['club_intake_enabled']=True
        update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaisesRegex(RuntimeError,'Intake or roles enabled'):update.preflight()

    def test_answer01_roundtrip_and_scope(self):
        update,payload=self.confirmed_stage('answers-20261201')
        self.assertEqual(set(update.order),{'src/Bank/BankMasterService.php','src/Bank/PaymentCoreCsv.php','src/Billing/BillingService.php','public/manage/bank-settings.php','public/manage/accounting-review.php','public/manage/club-finance.php'})
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('integration/jmrckinki/login.php')
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_answer01_cache_failure_restores(self):
        update,payload=self.confirmed_stage('answers-20261201');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_answer01_reception_and_roles_must_remain_held(self):
        update,_=self.confirmed_stage('answers-20261201');original=update.snapshot()
        for flag in ['club_intake_enabled','temporary_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(original);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_answer02_roundtrip_and_scope(self):
        update,payload=self.confirmed_stage('answers-20261202')
        self.assertEqual(set(update.order),{'src/Club/ClubRenewalPayment.php','src/Club/ClubEligibility.php','src/Billing/BillingService.php','src/Club/ClubOperations.php','public/manage/club-finance.php'})
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('integration/jmrckinki/login.php')
        backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()))
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_answer02_failure_restores(self):
        update,payload=self.confirmed_stage('answers-20261202');update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        for name,spec in payload['files'].items():self.assertEqual(deploy.sha(update.target(name)),spec['old_sha256'])

    def test_answer02_held_flags(self):
        update,_=self.confirmed_stage('answers-20261202');before=update.snapshot()
        for flag in ['club_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(before);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_joining_review_roundtrip(self):
        update,payload=self.confirmed_stage('joining-review-20261202')
        self.assertEqual(update.order,['src/Club/ClubRenewalPayment.php'])
        before=update.preflight();backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()));self.assertEqual(update.preflight(),before)

    def test_joining_review_failure_restores(self):
        update,payload=self.confirmed_stage('joining-review-20261202');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_joining_review_held(self):
        update,_=self.confirmed_stage('joining-review-20261202');state=update.snapshot();state['flags']['club_intake_enabled']=True;update.snapshot=lambda:copy.deepcopy(state)
        with self.assertRaises(RuntimeError):update.preflight()

    def test_answer03_scope_and_roundtrip(self):
        update,payload=self.confirmed_stage('answers-20261203')
        self.assertEqual(set(update.order),{'src/Club/ClubRenewalPayment.php','src/Billing/BillingService.php','src/Club/ClubOperations.php','public/manage/club-finance.php'})
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('integration/jmrckinki/common/portal_billing.php')
        before=update.preflight();backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()));self.assertEqual(update.preflight(),before)

    def test_answer03_failure_restores(self):
        update,payload=self.confirmed_stage('answers-20261203');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_answer03_holds(self):
        update,_=self.confirmed_stage('answers-20261203');before=update.snapshot()
        for flag in ['club_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(before);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

    def test_club_duties_scope_and_roundtrip(self):
        update,payload=self.confirmed_stage('club-duties-20261203')
        self.assertEqual(len(update.order),9)
        self.assertEqual(update.order[0],'src/Club/ClubDuties.php')
        with self.assertRaisesRegex(RuntimeError,'allowlist'):update.target('integration/jmrckinki/common/portal_billing.php')
        before=update.preflight();backup=Path(update.apply(self.stage)['backup']);update.restore(backup,json.loads((backup/'manifest.json').read_text()));self.assertEqual(update.preflight(),before)

    def test_club_duties_failure_restores(self):
        update,payload=self.confirmed_stage('club-duties-20261203');before=update.preflight();update.fail_cache_once=True
        with self.assertRaisesRegex(RuntimeError,'Synthetic cache failure'):update.apply(self.stage)
        self.assertEqual(update.preflight(),before)

    def test_club_duties_holds(self):
        update,_=self.confirmed_stage('club-duties-20261203');before=update.snapshot()
        for flag in ['club_intake_enabled','staff_role_requests_enabled','license_export_enabled']:
            state=copy.deepcopy(before);state['flags'][flag]=True;update.snapshot=lambda:copy.deepcopy(state)
            with self.assertRaises(RuntimeError):update.preflight()

if __name__ == '__main__':
    unittest.main()
