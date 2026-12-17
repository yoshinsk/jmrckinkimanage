-- Path: tests/phase2/fee_receipts.lab-only.sql
-- 機能: N33の照合用。隔離DBの実際の列から一時表を作り、この接続内だけで架空の入金を再現する。
CREATE TEMPORARY TABLE portal_payments AS SELECT id,account_id,source_type,amount_yen,status,received_at,confirmed_at FROM portal_payments WHERE FALSE;
CREATE TEMPORARY TABLE portal_allocations AS SELECT payment_id,invoice_line_id,amount_yen,reverses_id FROM portal_allocations WHERE FALSE;
CREATE TEMPORARY TABLE portal_yucho_rows AS SELECT status,payment_id,duplicate_payment_id,reviewed_date FROM portal_yucho_rows WHERE FALSE;
CREATE TEMPORARY TABLE portal_refunds AS SELECT payment_id,status FROM portal_refunds WHERE FALSE;
CREATE TEMPORARY TABLE portal_invoices AS SELECT id,account_id,status,payer_user_id,payer_club_year_id FROM portal_invoices WHERE FALSE;
CREATE TEMPORARY TABLE portal_invoice_lines AS SELECT id,invoice_id,purpose_code,membership_id,club_year_id,amount_yen FROM portal_invoice_lines WHERE FALSE;
CREATE TEMPORARY TABLE portal_membership_charges AS SELECT invoice_line_id,invoice_id,membership_id FROM portal_membership_charges WHERE FALSE;
CREATE TEMPORARY TABLE portal_club_charges AS SELECT invoice_line_id,invoice_id,club_year_id FROM portal_club_charges WHERE FALSE;
CREATE TEMPORARY TABLE portal_club_joining_charges AS SELECT invoice_line_id,invoice_id FROM portal_club_joining_charges WHERE FALSE;
CREATE TEMPORARY TABLE portal_club_intakes AS SELECT club_year_id,review_state,joining_yen,annual_yen FROM portal_club_intakes WHERE FALSE;

INSERT INTO portal_invoices VALUES (1,1,'issued',1,NULL),(2,1,'issued',NULL,2),(3,1,'issued',NULL,3),(4,1,'issued',NULL,2),(5,1,'cancelled',NULL,5);
INSERT INTO portal_invoice_lines VALUES (1,1,'membership_fee',1,NULL,2000),(2,2,'club_fee',NULL,2,20000),
    (3,3,'club_fee',NULL,3,30000),(4,4,'club_fee',NULL,2,10000),(5,5,'club_fee',NULL,5,20000);
INSERT INTO portal_membership_charges VALUES (1,1,1);
INSERT INTO portal_club_charges VALUES (2,2,2),(3,3,3),(5,5,5);
INSERT INTO portal_club_joining_charges VALUES (4,4);
INSERT INTO portal_club_intakes VALUES (2,'linked',0,20000),(3,'linked',10000,20000);

-- 同額・同日でも別の入金番号は残す。日本時間の年越し、旧手入力と重複明細、日付の不一致を含める。
SET @dec='2026-12-31 14:59:59', @jan='2026-12-31 15:00:00', @checked='2027-01-02 00:00:00';
INSERT INTO portal_payments VALUES
 (1,1,'manual',2000,'confirmed',@checked,@checked),(2,1,'bank_csv',1000,'confirmed',@jan,@checked),
 (3,1,'manual',1000,'confirmed',@jan,@checked),(4,1,'manual',10000,'confirmed',@jan,@checked),
 (5,1,'bank_csv',10000,'confirmed',@jan,@checked),(6,1,'manual',30000,'confirmed',@jan,@checked),
 (7,1,'manual',2000,'confirmed',@dec,@checked),(8,1,'manual',2000,'confirmed',@dec,@checked),
 (9,1,'manual',2000,'confirmed',@checked,@checked),(10,1,'manual',2000,'confirmed',@dec,@checked),
 (11,1,'manual',2000,'confirmed',@dec,@checked),(12,1,'manual',2000,'confirmed',@dec,@checked),
 (13,1,'manual',2000,'confirmed',@dec,@checked),(14,1,'bank_csv',2000,'pending',@dec,NULL),
 (15,1,'manual',2000,'void',@dec,@checked),(16,1,'bank_csv',2000,'confirmed',@dec,@checked);
INSERT INTO portal_yucho_rows VALUES ('duplicate',NULL,1,'2026-12-31'),('duplicate',NULL,1,'2026-12-31'),
    ('duplicate',NULL,10,'2026-12-31'),('duplicate',NULL,10,'2027-01-01');
INSERT INTO portal_allocations VALUES (1,1,2000,NULL),(2,2,1000,NULL),(3,2,1000,NULL),(4,3,10000,NULL),
    (5,4,10000,NULL),(6,2,20000,NULL),(6,4,10000,NULL),(7,1,2000,NULL),(7,1,-2000,7),
    (8,1,2000,NULL),(9,1,2000,NULL),(10,1,2000,NULL),(11,1,1000,NULL),(12,5,2000,NULL),
    (14,1,2000,NULL),(15,1,2000,NULL),(16,1,2000,NULL);
INSERT INTO portal_refunds VALUES (8,'paid');
