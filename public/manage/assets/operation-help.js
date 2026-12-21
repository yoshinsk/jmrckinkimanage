// Path: public/manage/assets/operation-help.js
// 機能: ポータルの入力例と操作結果を、マウス・タッチ・キーボードで読めるようにする。
'use strict';
(() => {
  const page = location.pathname.split('/').pop().replace(/\.php$/, '') || 'index';
  // 共通サインインとアカウント登録だけで使用する。年度登録の同名項目とは説明を分ける。
  const entry = location.pathname.startsWith('/entry/') && ['login','clubregist','regist'].includes(page);
  function entryDescriptions() {
    if (page === 'login') return {
      email: 'オンラインエントリーで使っているメールアドレスを入力してください。',
      password: '登録済みのパスワードを入力してください。忘れた場合は、下のリンクから再設定できます。',
      submit: 'マイページを開きます。競技会の申し込み中にサインインした場合は、申し込み画面に戻ります。',
      '/entry/forgot.php': '登録したメールアドレスで、パスワードを再設定する手続きを始めます。',
      '/entry/regist.php': '競技会に申し込む方のアカウントを作ります。すでに登録した方は、そのままサインインできます。',
      '/entry/clubregist.php': 'クラブ用のアカウントを作ります。年度登録や更新は、サインイン後に「クラブ登録の申請」から行います。',
      '/entry/index.php': 'サインインせずに競技会の日程や受付期間を確認できます。'
    };
    return {
      name_full: 'クラブの正式名称を省略せずに入力してください。',
      name_short: 'クラブで使っている正式な略称を入力してください。',
      code: 'クラブに割り当てられたコードを半角の英字と数字で入力してください。先頭の0も残してください。',
      rep_last: '代表者が山田太郎さんなら「山田」と入力してください。',
      rep_first: '代表者が山田太郎さんなら「太郎」と入力してください。',
      rep_contact: '代表者に連絡が取れる電話番号などを入力してください。',
      bank_name: 'クラブが送金を受ける口座の金融機関名を入力してください。',
      bank_branch: '通帳や銀行アプリに記載されている支店名を入力してください。',
      bank_type: '通帳や銀行アプリで口座の種類を確認し、「普通」か「当座」を選んでください。',
      bank_account: '口座番号を半角で入力してください。先頭の0も残してください。',
      bank_account_holder: '銀行に届け出た口座名義を、通帳や銀行アプリの表記に合わせて入力してください。',
      email: page === 'clubregist'
        ? 'クラブの認証メールを受け取れるアドレスを入力してください。初回のサインインにも使います。'
        : '本人が認証メールを受け取れるアドレスを入力してください。サインインにも使います。',
      password: 'サインインに使うパスワードを決めてください。文字数などの条件は確認用の欄の下にあります。',
      password_confirm: '入力間違いを防ぐため、上の欄と同じパスワードをもう一度入力してください。',
      togglePassword: 'チェックすると、両方の欄に入力したパスワードが見えます。確認後はチェックを外してください。',
      postcode: '郵便番号を7桁の数字で入力してください。ハイフンは不要です。',
      address: '住所が自動で入った場合も、番地や建物名、部屋番号まで確認して補ってください。',
      phone: page === 'clubregist' ? 'クラブに連絡が取れる電話番号を入力してください。' : '市外局番から、または携帯番号の先頭から入力してください。',
      last_name: '運転免許証に記載された名字を入力してください。',
      first_name: '運転免許証に記載された下の名前を入力してください。',
      last_kana: '名字の読み方をカタカナで入力してください。',
      first_kana: '下の名前の読み方をカタカナで入力してください。',
      entry_name: 'エントリー名を登録している方だけ入力してください。車両名はここには入力しません。',
      contact_mobile: '大会当日にも本人と連絡が取れる携帯電話などの番号を入力してください。',
      gender: '該当する項目を一つ選んでください。',
      birthday: '生年月日を選んでください。日付が自動で入ったときは、ご自身の生年月日に直してください。',
      license_no: '運転免許証に記載された12桁の番号を半角で入力してください。JAFライセンス番号は別の欄に入力します。',
      license_expiry: '運転免許証に記載された有効期限の最終日を選んでください。',
      jaf_license_no: 'JAFライセンスをお持ちの方は、記載された12桁の番号を半角で入力できます。空欄でも登録できます。',
      jaf_license_type: 'JAFライセンスに記載された種別を選んでください。この欄は省略できます。',
      jaf_membership_auto_debit: 'JAFの会費を自動振替で支払う手続きが済んでいれば「登録済」を選んでください。',
      club_abbrev: '所属クラブの略称を入力し、候補からご自身のクラブを選んでください。',
      club_code: '略称を選ぶとクラブコードが入ります。所属クラブのコードと合っているか確認してください。',
      personal_membership: 'JMRC近畿の個人会員としての登録状況を選んでください。「今回入会」を選ぶと、下に入会の確認欄が出ます。',
      jmrc_join_member: '入会を希望する場合にチェックします。所属クラブの略称とコード、見舞金受取人の情報が必要です。',
      jmrc_mutual_aid: '近畿ジムカーナ部会の救済基金への加入状況や希望に合わせて、一つ選んでください。',
      beneficiary_name: '見舞金を受け取る方の名字と名前を入力してください。',
      beneficiary_relation: 'ご本人から見た受取人との関係を「父」「母」「配偶者」などと入力してください。',
      beneficiary_postcode: '見舞金を受け取る方の郵便番号を7桁の数字で入力してください。',
      beneficiary_address: '見舞金を受け取る方の住所を、番地や部屋番号まで入力してください。',
      beneficiary_phone: '見舞金を受け取る方に連絡が取れる電話番号を入力してください。',
      smsc_number: 'SMSCまたはMCOMの会員番号を入力した場合は、会員有効年も選んでください。',
      smsc_expiry: '会員証に記載された有効期限の年を選んでください。',
      school_name: '在学中の学校名を入力した場合は、卒業見込年も選んでください。',
      graduation_year: '今の学校を卒業する予定の年を選んでください。',
      agree_privacy: '「個人情報の取扱い」を開いて内容を読み、同意する場合はチェックしてください。',
      submit: '入力内容を送信します。届いた認証メールのリンクを開いて、アカウントの登録を完了してください。'
    };
  }
  const entryText = entry ? entryDescriptions() : null;
  // 同じ項目名でも画面ごとに処理が違う。画面別の説明を共通の説明より優先する。
  const fields = {
    year: '手続きの対象となる年度を選んでください。',
    reason: '変更が必要な理由を、後で確認できるように書いてください。',
    reference: '銀行の明細にある取引番号を入力してください。同じ入金を二重に登録しないために使います。',
    amount: '銀行の明細で確認した入金額を円単位で入力してください。',
    club_name: 'JAFの登録内容に合わせてクラブや団体の正式名称を入力してください。',
    club_short: 'クラブや団体が正式に使っている略称を入力してください。',
    club_postcode: 'クラブ所在地の郵便番号を入力してください。',
    club_address: 'クラブの所在地を番地や建物名まで入力してください。',
    company: '会社やショップの名前がある場合に入力してください。空欄でも申請できます。',
    club_phone: 'クラブに連絡がつく電話番号を入力してください。',
    rep_name: 'クラブの代表者の姓と名を入力してください。',
    rep_kana: '代表者の姓と名の読み方を入力してください。',
    rep_postcode: '代表者の住所の郵便番号を入力してください。',
    rep_address: '代表者の住所を番地や建物名まで入力してください。',
    rep_phone: '代表者の電話番号を入力してください。携帯電話だけでも申請できます。',
    rep_mobile: '代表者の携帯電話番号を入力してください。電話番号を入力した場合は省略できます。',
    rep_email: '代表者本人が受信できるメールアドレスを入力してください。',
    contact_name: '事務局からの連絡を受ける担当者の姓と名を入力してください。',
    contact_kana: '連絡担当者の姓と名の読み方を入力してください。',
    contact_postcode: '連絡先の住所の郵便番号を入力してください。',
    contact_address: '連絡先の住所を番地や建物名まで入力してください。',
    contact_phone: '連絡先の電話番号を入力してください。携帯電話だけでも申請できます。',
    contact_mobile: '連絡先の携帯電話番号を入力してください。電話番号を入力した場合は省略できます。',
    contact_email: '担当者が事務局からの連絡を受け取れるメールアドレスを入力してください。',
  };
  const pages = {
    'staff-roles': {
      email: '担当者がサインインに使うメールアドレスを入力してください。初めての方は招待を送りたいアドレスを入力します。',
      confirm_email: '送信先を間違えないよう、検索したメールアドレスをもう一度入力してください。',
      role: '事務局と運営委員の登録は承認者が、承認者の登録は運営委員が承認します。',
      last_day: '担当できる最後の日を選んでください。翌日の午前0時に権限が切れます。空欄なら期限はありません。',
      reason: '承認する人に事情が伝わるように、担当者の交代などの理由を書いてください。',
    },
    'staff-invite': {
      password: 'ご本人が使うパスワードを決めてください。半角英数字なら12～72文字です。',
      password_confirm: '入力間違いを防ぐため、上の欄と同じパスワードをもう一度入力してください。',
    },
    'club-register': {
      q: 'クラブ名、正式略称、6桁のクラブコードのいずれかで探せます。',
      candidate_ref: '自分のクラブを選ぶと登録情報が入力されます。候補が見つからない場合は選ばずに入力できます。',
      registration_kind: '前年度の登録を続ける場合は「更新」、初めての登録や再加入は「新規入会」を選んでください。',
      jaf_number: 'JAFの登録番号を先頭の0も含めて5桁で入力してください。クラブの区分を表す1桁は含めません。番号のない賛助の関連団体・企業だけは空欄で提出できます。',
      jaf_kind: 'JAFに登録したクラブや団体の区分を選んでください。会費の計算に使います。',
      membership_kind: 'JMRC近畿での会員区分を選んでください。JAFの登録区分とは別に選びます。',
      same_contact: '代表者が連絡も受ける場合は「代表者と同じ」を選ぶと、連絡先の入力を省けます。',
      region: '所属する支部を選んでください。近畿の6支部以外の場合は「他地区」を選びます。',
      region_other: '「他地区」を選んだ場合は、所属する支部の名前を入力してください。',
      jaf_confirmed: 'JAFで登録または更新を済ませてからチェックしてください。会費だけならチェックせずに確認できます。',
      target_ref: '申請内容と登録履歴を照合して同じクラブを選びます。新規クラブの場合は選択不要です。',
      fixed_code: '申請欄が空欄の場合は、JAFに問い合わせて回答の5桁を入力してください。',
      checked: '申請者、クラブ、区分、登録履歴、コードと、画面に表示された確認事項を照合してからチェックしてください。',
      list_year: '一覧に表示する年度を選んでください。申請の年度は変わりません。',
      list_state: '差し戻し中など、確認したい申請の状況を選んでください。',
      confirmed: '対象年度と、訂正の再申請を終了するか再開するかを確認してからチェックしてください。',
    },
    'club-finance': {
      received_on: '銀行の明細に記載された入金日を選んでください。',
      allocation: '金額や請求先を訂正するため、取り消す入金の割り当てを選んでください。',
      payment: 'すでに記録した入金から選びます。取引番号と残額を確認してください。',
      reason: '入金の割り当てを取り消す理由と訂正内容を書いてください。',
      split_checked: '元の入金と今回の請求を照合し、この請求に使う金額を確認してください。',
      checked: '銀行の明細で全額の入金を確認し、申請内容と照合してからチェックしてください。',
      state: '請求や入金の状況を選んで、確認が必要なクラブを探せます。',
    },
    'bank-settings': {
      purpose_code: 'この口座で受け取る会費や保険料などの用途を選んでください。',
      display_name: '担当者が口座を見分けられる名前を入力してください。',
      details: '振り込む方に案内する金融機関、支店、口座番号、名義などを入力してください。',
      payment_url: 'この用途で使うペイメントコアの決済ページのURLを入力してください。',
      valid_from: 'この設定を使い始める日時を日本時間で指定してください。',
      valid_until: '指定した日時からこの設定を使わなくなります。日本時間で指定してください。',
      enabled: 'この設定を使うかどうかを選んでください。保存すると選択が反映されます。',
      source_id: 'この振込先と同じ口座の明細を取り込むための取込元を選びます。',
      mapping_verified: '振込先とCSVの取込元が同じ口座を指すことを確認してからチェックしてください。',
      code: '銀行口座を区別するために使うコードを入力してください。',
      physical_verified: '登録する取込元と実際の銀行口座を照合してからチェックしてください。',
    },
    bank: {
      source: 'ダウンロードした明細がどの口座のものか確認して選んでください。',
      encoding: '文字化けを防ぐため、銀行から取得したCSVの文字コードに合わせます。',
      csv: 'ゆうちょ銀行から取得した入出金明細のCSVファイルを選んでください。',
      mode: '入金を新しく登録するか、記録済みの入金に結び付けるか、重複として扱うかを選びます。',
      invoice: '新規登録や照合の対象となる請求の番号を入力してください。',
      payment: '記録済みの入金と結び付ける場合や重複の場合に、既存の入金番号を入力します。',
      date: '明細で確認した実際の入金日を選んでください。',
      reason: '明細のどこを確認し、なぜこの処理を選んだかを書いてください。',
      legacy_checked: 'オンラインエントリーや手入力ですでに登録していないか確認してください。',
      separate_transfer: '同じ日付と金額でも、明細で別の入金と確認できた場合だけチェックします。',
      manual_date_checked: '記録日と入金日が違う場合に、明細で同じ取引と確認できたらチェックします。',
      reference: '同じ日付・金額の入金と区別できる取引番号などを入力してください。',
    },
    clubs: {
      club_id: '年度登録の内容を確認するクラブを選んでください。',
      year: '登録する年度を西暦で入力してください。',
      category_digit: 'クラブコードの先頭に付く区分を選びます。',
      name_full: 'クラブや団体の正式名称を入力してください。',
      name_short: '正式に使っている略称を入力してください。',
      postcode: 'クラブの郵便番号を入力してください。',
      address: 'クラブの住所を入力してください。',
      phone: '連絡がつく電話番号を入力してください。',
      email: '連絡を受け取れるメールアドレスを入力してください。',
    },
    memberships: {
      last_name: '申請するご本人の姓を入力します。',
      first_name: '申請するご本人の名を入力します。',
      birthday: 'ご本人が生まれた年月日を選んでください。',
      entry_name: '競技会で使う名前です。JAFライセンスの登録名とは別に記入します。',
      postcode: 'ご本人の郵便番号を7桁で入力します。',
      address: '都道府県から番地、建物名、部屋番号まで入力します。',
      phone: 'ご本人につながる携帯電話か自宅の番号を入力します。',
      beneficiary: '見舞金を受け取る方の氏名を入力します。ご本人は指定できません。',
      beneficiary_relation: '受取人がご本人から見てどなたかを記入します。例「母」「配偶者」',
      beneficiary_postcode: '受取人の郵便番号を7桁で入力します。',
      beneficiary_address: '受取人の住所を都道府県から入力します。同居の場合も省略しないでください。',
      beneficiary_phone: '受取人につながる電話番号を入力します。',
      club_checked: '年度と所属の選択を確認してください。所属しない場合は「所属クラブなし」を選びます。',
      club_year_id: '申請する年度に所属するクラブを選んでください。',
      identifier_id: '今回の申請に使うご本人のJAFライセンスを選んでください。',
      competition_type: '持っている競技ライセンスをすべて選びます。持っていない場合は「なし」だけを選びます。',
      official_type: '持っている審判員ライセンスをすべて選びます。持っていない場合は「なし」だけを選びます。',
      event_id: '参加するイベントを選んでください。Temporaryで申請できるのは同じ日に1イベントまでです。',
    },
    licenses: {
      number: 'ご本人のJAFライセンスに記載された番号を入力してください。競技と審判員で共通です。',
      jaf_entry_name: 'JAFに届け出た競技会用の名前があれば、その表記で入力します。空欄でも保存できます。',
      registered_name: 'JAFに登録したカタカナかローマ字の名前を入力します。照会用CSVの出力に必要です。',
      license_types: 'お持ちの種類を1つ以上選んでください。複数選べます。',
      issued_on: 'ライセンスに記載された発行日を選んでください。有効期限とは別の日付です。',
    },
    'license-export': {
      confirmed: 'ファイルには個人情報が含まれます。照会の目的と保管方法を確認してからチェックしてください。',
    },
    billing: {
      id: '入金を割り当てる請求の番号を入力してください。',
      payment: '割り当てをやり直す入金の番号を入力してください。',
      reason: '元の割り当てを取り消す理由を書いてください。',
    },
    insurance: {
      membership_id: '加入を希望する年度のご本人の会員登録を選びます。',
      consent: '加入を希望し、画面の条件を確認した場合にチェックします。',
      club_year_id: '申請を確認するクラブと年度を選びます。',
      request_ids: '確認用のExcelに載せる人を1回につき24名まで選べます。',
    },
    'profile-correct': {
      user: '訂正する人の共通ユーザーIDを入力してください。表示された氏名を確認してから訂正します。',
      last_name: '訂正後の姓を入力してください。',
      first_name: '訂正後の名を入力してください。',
      birthday: '訂正後の生年月日を選んでください。',
      reason: 'どの項目をなぜ訂正するのかを書いてください。',
      last_year: '最後に会員登録した年度を指定します。候補を確認してもデータは消えません。',
    },
    editor: {
      item_key: '同じ資料の訂正版には同じキーを使います。半角英数字と「-」「_」が使えます。',
      title: '一覧で内容が分かるように件名を入力してください。',
      date: '資料や予定に対応する日付を選んでください。',
      category: '予定表で使う分類を選んでください。',
      description: '予定の内容や参加者に伝えることを書いてください。',
      purpose: 'どの案内に使う文面か選んでください。',
      body: '案内の文案を入力してください。保存してもメールは送られません。',
      csv: '結果のCSVファイルを選ばない場合は、ここに内容を貼り付けます。',
    },
    preparation: {
      id: '画面に指定された番号を入力してください。対象の登録内容や接続状況を確認できます。',
      category: '会費を計算するクラブや団体の区分を選んでください。',
      membership: '正会員と賛助会員のどちらの会費を確認するか選びます。',
      registration: '入会金を計算するため、登録方法を選んでください。',
      year: 'クラブ受付の日程を確認する年度を西暦で入力してください。',
    },
  };

  // 表示されている操作の違いを説明する。送信や確定が伴う場面を明示する。
  const actions = {
    'サインアウト': '利用を終えてサインイン画面に戻ります。入力途中の内容は先に保存してください。',
    'オンラインエントリーへ': '競技会を選んで参加を申し込む画面に移ります。',
    'マイページへ戻る': '利用できる機能の一覧に戻ります。',
    '検索する': '登録済みかどうかを確認します。この操作ではメールは届きません。',
    '招待メールを送る': '入力したアドレスに招待を1通送ります。本人が24時間以内にパスワードを設定すると承認待ちになります。',
    '招待を取り消す': '送ったリンクを無効にします。再度招待する場合は新しくメールを送ってください。',
    'パスワードを設定して役職を申請する': 'アカウントを作成して役職を申請します。別の担当者が承認すると業務を始められます。',
    '登録を申請する': '選んだ役職の追加を申請します。承認されるまでは今の権限のままです。',
    '役職を申請する': '自分の役職を申請します。別の担当者の承認が必要です。',
    '登録を承認する': '承認すると、画面に表示された担当者がその役職を使えるようになります。',
    'この役職登録を承認する': '本人が申請した役職を有効にします。',
    '解除を承認する': 'この役職の権限がなくなります。アカウントと兼任する他の役職は残ります。',
    '見送る': '申請を承認せずに終了します。現在の権限は変わりません。',
    '申請を取り下げる': '自分が出した申請を承認前に取り消します。現在の権限は変わりません。',
    '変更履歴を見る': '過去の申請と、誰がいつ判断したかを確認できます。',
    '承認待ちに戻る': '判断が済んでいない申請の一覧に戻ります。',
    '次の20件を見る': '続きの申請を最大20件表示します。',
    '更新候補を探す': '入力した条件で名簿を検索します。見つからない場合もクラブ名を直接入力して申請できます。',
    '会費だけ確認する': '入会金と年会費を計算します。申請の提出や請求の発行はしません。',
    '申請を提出する': 'クラブの登録内容を事務局に送ります。提出後は申請番号と確認状況を確認してください。',
    '申請内容を訂正する': '提出済みの申請に訂正した内容を保存します。',
    '訂正して再申請する': '差し戻された申請を、訂正した内容でもう一度事務局に送ります。',
    '理由を添えて差し戻す': '申請者に訂正を求めます。訂正後にもう一度申請してもらいます。',
    '照合結果を年度登録へ接続する': '確認したクラブと申請を結び付け、年度登録の手続きを進めます。',
    '一覧を絞り込む': '選んだ年度や状況に合うものだけを表示します。登録内容は変わりません。',
    '選んだ年度の訂正再申請を終了する': '指定した年度の全クラブについて、訂正後の再申請を締め切ります。',
    '理由を記録して訂正受付を再開する': '指定年度の訂正後の再申請だけを再開します。新規申請の締切は変わりません。',
    '請求と振込案内を発行する': 'クラブが請求額と振込先を確認できるようにします。',
    '銀行明細と照合して記録する': '新しい入金として記録します。振込額が請求額より少ない場合は、不足分が未払いになります。',
    '元の充当を取り消す': 'この請求への割り当てを取り消します。元の入金記録は残ります。',
    '同じ請求へ再充当する': '記録済みの入金を元の請求にもう一度割り当てます。',
    '新しい入金を作らず、表示中の請求へ充当する': '記録済みの入金のうち、まだ使っていない金額をこの請求に割り当てます。',
    '年度登録を承認する': '全額の入金を確認したクラブの年度登録を承認します。個人会員の資格は変わりません。',
    '年度情報を開く': '選んだクラブの指定年度の登録内容を確認します。',
    '登録情報を保存': '入力したクラブの年度登録情報を保存します。',
    '年会費請求を表示・発行': '発行済みの請求があれば表示し、なければ年会費を請求します。',
    '入金確認済みの年度登録を承認': '入金を確認したクラブの年度登録を承認します。',
    '口座設定を保存': '用途に応じた振込先、決済ページ、利用期間の設定を保存します。',
    '取込元を保存': '銀行の明細を取り込む口座の設定を保存します。',
    'CSVを取込む': '選んだファイルの明細を読み込みます。入金先を特定できない明細は手動で確認します。',
    '確認して記録する': '選んだ処理で明細を記録します。新規登録を選ぶと入金が追加されます。',
    '別取引として確認待ちにする': '別の振込として確認待ちに戻します。ここでは入金を確定しません。',
    '請求を表示・発行': '発行済みの請求を表示します。未発行の場合は請求を作成します。',
    '確認して充当': '入金を記録し、指定した請求の支払いに割り当てます。',
    '逆仕訳して再判定': '元の割り当てを取り消し、支払い状況と会員資格を判定し直します。',
    '元の請求へ再充当': '元の入金を同じ請求の支払いにもう一度割り当てます。',
    '所属を承認': '申請者がこのクラブに所属していることを承認します。資格の有効化には入金の確認も必要です。',
    'Generalを申請': '選んだクラブとライセンスで個人会員の登録を申請します。',
    'Temporaryを申請': '選んだイベントの参加に限って申請します。主催クラブの承認が必要です。',
    '承認する': '主催クラブとして、このイベントのTemporary申請を承認します。',
    '会員証を表示・発行する': '現在の資格を確認し、本人用の会員証と照会用のQRコードを表示します。',
    'この年度のQRを失効する': 'この年度の会員証にあるQRコードを使えなくします。',
    '最新の資格を照会する': '今の資格をもう一度確認します。本人確認は別に行ってください。',
    '保存する': '入力したライセンス情報を保存します。会員証に使う番号と種類を確認してください。',
    '照会用CSVをダウンロード': 'JAFへの照会に使うファイルを端末に保存します。個人情報の取り扱いに注意してください。',
    '加入意思を記録する': '保険に入りたいという希望を記録します。加入手続きはまだ完了しません。',
    '申請を確認する': '選んだ年度とクラブの加入希望者を表示します。',
    '指定Excel形式で確認用出力': '選んだ人の情報を確認用のExcelにまとめます。保険の申請先には送りません。',
    '対象を確認する': '入力したIDに該当する会員を表示します。登録内容はまだ変わりません。',
    '訂正を保存する': '訂正した内容と理由を記録します。対象の会員をもう一度確認してください。',
    '削除候補を確認する': '指定した年度の削除候補を一覧で確認します。個人情報は削除しません。',
    '現在の状態を確認する': '選んだ条件で現在の登録状況や設定を調べます。データは変更しません。',
    '日程を確認する': '選んだ年度の受付開始と締切を確認します。受付の設定は変わりません。',
    '訂正版を保存する': '同じ資料の訂正版を保存します。一般には公開されません。',
    '下書きを保存する': '作成中の内容を保存します。一般公開やメールの送信は行いません。',
  };
  const links = {
    'サインインする': '招待を受けたメールアドレスと、今設定したパスワードでサインインします。',
    '年度・入金先の設定': '年度や入金先の設定を確認します。ここでは変更できません。',
    '個人会員の受付準備': '受付の開始日時、年会費、振込先を確認できます。ここでは受付を開始できません。',
    'クラブ受付の日程・手順': '受付期間や、登録から承認までの手順を確認します。',
    'クラブ請求の事前確認': '会費を計算して確認します。実際の請求は発行しません。',
    '既存イベントとの接続': 'オンラインエントリーのイベントを指定して、連携状況を確認します。',
    '個人情報の保存先': '指定した人の情報がどこに保存されているかを確認します。削除はしません。',
    '照会時点の個人会員資格': '指定した人の現在の会員資格を調べます。',
    '行事予定': '日付や予定の内容を下書きする画面を開きます。',
    'メール文面': '通知メールの下書きを開きます。保存しても送信されません。',
    '結果CSV': '競技結果のCSVを下書きとして登録する画面を開きます。',
    '資料PDF': 'PDFファイルを選んで下書きとして保存できます。',
    '既存エントリーのクラブ情報を使う': 'オンラインエントリーに登録済みのクラブ情報を入力に使います。提出前に内容を確認してください。',
    'クラブ会費・承認状況': '申請したクラブの請求額や入金、承認の状況を確認します。',
    '振込先・入金・承認状況を確認する': '請求後の振込先と、入金の確認や承認がどこまで進んだかを確認します。',
    '申請内容・照合・差し戻し': 'クラブの申請を開いて内容を確認します。訂正が必要な場合は差し戻せます。',
    '入金先口座の設定': '会費などの振込先として案内する口座を確認します。',
    'ペイメントコアで支払う': '決済サービスのページを開きます。金額と支払い先を確認してください。',
    '会員情報を確認・訂正': '会員を指定して登録内容を確認し、必要な項目を訂正できます。',
    '削除候補を確認': '最終登録年度から候補を探します。この操作では情報は消えません。',
    '競技の登録': '競技ライセンスの入力欄を開きます。',
    '審判員の登録': '審判員ライセンスの入力欄を開きます。',
    'このアカウントの既存JAF登録情報を入力欄へ表示する': '既存の登録内容を入力欄に表示します。内容を確認してから保存してください。',
    '会員証へ': '本人用の会員証を表示する画面に移ります。',
    '会員申請へ': '年度や所属クラブを指定して個人会員を申請する画面に移ります。',
    '保存した設定を確認': '登録済みの口座や決済ページの設定を確認します。',
    '口座の新規登録': '用途と振込先を新しく登録する画面を開きます。',
    '取込元の新規登録': '銀行のCSVを取り込む口座の登録画面を開きます。',
    '以前の履歴': 'この一覧より前の変更記録を表示します。',
    '対象の設定へ': '履歴に記録された口座や取込元の設定を開きます。',
    'CSV取込・入金照合へ': '銀行の明細を取り込み、請求と入金を照合する画面に移ります。',
    '既存の個人登録情報を使う': 'オンラインエントリーに登録した本人情報と所属候補を確認します。',
    '既存のJAFライセンス情報を確認する': '登録済みのJAFライセンスの内容を確認します。',
    '申請状況を確認': '申請した内容と、手続きがどこまで進んだかを確認します。',
    '会費・入金状況へ': '請求額や入金の確認状況を表示します。',
    '発行済みの請求を確認': 'すでに発行した請求の内容を表示します。',
    '個人会員の申請へ': '個人会員の申請内容や状況を確認できます。',
    'クラブ会費・承認へ': 'クラブの請求、入金、年度登録の承認状況を確認します。',
    '最新の資格・入金明細を表示': '今の会員資格と、請求に対して記録された入金を確認します。',
    '決済ページへ': '請求に対応する決済サービスのページを開きます。',
    '役職の申請・承認': '担当者の登録や解除の申請と承認状況を確認できます。',
    '検証サイトを開く（別タブ）': '架空のクラブで登録から承認まで試せます。実際の個人情報は入力しないでください。',
    '操作手順・確認結果を開く（別タブ）': '操作の順番を確認し、試した結果を共有シートに記入できます。',
    '残る確認事項へ回答する（別タブ）': '運営側の判断が必要な項目を共有シートで確認して回答します。',
    'クラブ登録の申請': 'クラブの登録や更新を申請する画面を開きます。',
    'クラブ会費・承認': 'クラブ会費と年度登録の承認状況を確認します。',
    '入金先・決済URLの設定': '振込先と決済ページを用途ごとに確認できます。',
    '保存したPDFをダウンロード': '保存済みの資料をPDFで端末に保存します。',
    'この下書きを開く': '保存済みの内容を確認し、訂正版を作成できます。',
    '本人用のライセンス入力項目を確認する': 'ライセンスの登録画面で、本人が入力する項目を確認します。',
  };

  // 入力済みの値や招待情報を説明に転記しない。該当する説明のない操作は変更しない。
  function description(control) {
    if (control.matches('input,select,textarea')) {
      if (control.name === 'attachment') return control.accept.includes('pdf')
        ? '下書きに添付するPDFファイルを選んでください。'
        : '競技結果のCSVを選んでください。ファイルを使わない場合は上の欄に貼り付けます。';
      if (control.id === 'allocation-id') return '訂正する割り当ての番号を入力してください。請求番号とは別の番号です。';
      if (['reallocate-amount','split-amount'].includes(control.id)) return '元の入金から今回の請求に使う金額を円単位で入力してください。';
      if (control.id === 'close-reason') return 'すべての申請を確認した記録と、訂正受付を終了する理由を書いてください。';
      if (control.id === 'reopen-reason') return 'この年度の訂正受付をもう一度開く理由を書いてください。';
      if (page === 'club-register' && control.name === 'reason') return '申請者が直す箇所と、どう直すかを具体的に書いてください。';
      const key = control.name.replace(/\[\]$/, '');
      return pages[page]?.[key] || fields[key];
    }
    if (control.matches('.menu-link')) {
      const title = control.querySelector('.menu-title')?.textContent;
      if (title === 'ユーザー・権限管理') return 'メールアドレスで担当者を探して、招待や役職の登録・解除を申請できます。';
      return links[title] || control.querySelector('.menu-description')?.textContent;
    }
    const title = control.textContent.trim();
    if (page === 'staff-roles' && title.endsWith('の解除を申請する')) return '表示された役職の解除を申請します。別の担当者が承認するまで権限は残ります。';
    if (page === 'club-finance' && title.endsWith('の追加請求を発行する')) return '入会金を追加で請求します。発行前に対象のクラブと金額を確認してください。';
    if (page === 'club-finance' && title.includes('残額')) return 'この請求を選び、未払いの金額と入金の内訳を確認します。';
    return actions[title] || links[title];
  }

  // 説明はフォーム外に置く。既存の注意書きへの関連付けとラベルのクリック動作を残す。
  let active = null;
  let timer;
  function close() {
    clearTimeout(timer);
    if (!active) return;
    active.tip.hidden = true;
    active.trigger.setAttribute('aria-expanded', 'false');
    active = null;
  }
  function position() {
    if (!active) return;
    const {anchor, tip} = active;
    const rect = anchor.getBoundingClientRect();
    const view = window.visualViewport;
    const left = view?.offsetLeft || 0;
    const top = view?.offsetTop || 0;
    const right = left + (view?.width || innerWidth);
    const bottom = top + (view?.height || innerHeight);
    if (rect.bottom < top || rect.top > bottom || !anchor.getClientRects().length) return close();
    tip.style.maxWidth = 'min(22rem, ' + Math.max(1, right - left - 24) + 'px)';
    const box = tip.getBoundingClientRect();
    // 入力を続ける人の次の項目を隠さないよう、入力欄では上の余白を優先する。
    const above = rect.top - box.height - 8;
    const below = rect.bottom + 8;
    const preferAbove = anchor.matches('input,select,textarea,label,.license-choice');
    const y = (preferAbove && above >= top + 8) || below + box.height > bottom - 8 ? above : below;
    tip.style.left = Math.max(left + 12, Math.min(rect.left, right - box.width - 12)) + 'px';
    tip.style.top = Math.max(top + 8, Math.min(y, bottom - box.height - 8)) + 'px';
  }
  function show(item, pinned = false) {
    close();
    active = item;
    item.pinned = pinned;
    item.tip.hidden = false;
    item.trigger.setAttribute('aria-expanded', 'true');
    position();
  }
  function leave(item) {
    if (active !== item || active.pinned) return;
    clearTimeout(timer);
    timer = setTimeout(close, 180);
  }
  // 入力欄は移動させない。入力エラーの表示やクラブ候補の位置を保ち、説明ボタンはラベルの横に置く。
  function entryLabel(control, index) {
    if (!control.matches('input,select')) return control;
    if (control.labels.length) return control.labels[0];
    let label = control.previousElementSibling;
    if (!label?.matches('label.form-label')) {
      // 口座の各欄は入力例しかないので、入力後も項目名を確認できるようにする。
      label = document.createElement('label');
      label.className = 'form-label';
      label.textContent = control.placeholder.split('（')[0];
      control.before(label);
    }
    if (!control.id) control.id = 'entry-field-' + index;
    label.htmlFor = control.id;
    return label;
  }
  function attach(control, index) {
    const text = entry ? entryText[control.getAttribute('href') || control.name || control.id || control.type] : description(control);
    if (!text || typeof text !== 'string') return;
    const tip = document.createElement('div');
    tip.className = 'operation-tip';
    tip.id = 'operation-tip-' + index;
    tip.hidden = true;
    tip.setAttribute('role', 'tooltip');
    tip.textContent = text;
    document.body.append(tip);
    const old = control.getAttribute('aria-describedby');
    control.setAttribute('aria-describedby', old ? old + ' ' + tip.id : tip.id);

    // ラベルの中に別のボタンを入れず、説明を開いても送信やチェックが起きないようにする。
    const anchor = entry ? entryLabel(control, index) : control.closest('label') || control.closest('.license-choice')
      || (control.type === 'checkbox' && control.labels?.[0]) || control;
    const pair = anchor.parentElement.classList.contains('operation-pair') ? anchor.parentElement : document.createElement('span');
    pair.className = 'operation-pair';
    if (anchor.classList.contains('office-wide')) pair.classList.add('office-wide');
    if (!entry && control.matches('input,select,textarea,.menu-link') && !(control.type === 'checkbox' && !anchor.contains(control))) pair.classList.add('operation-field');
    if (entry && control.matches('a.btn')) control.classList.add('flex-fill');
    if (control.matches('.menu-link')) pair.classList.add('operation-menu');
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'operation-help';
    trigger.setAttribute('aria-label', '操作の説明');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-controls', tip.id);
    trigger.setAttribute('aria-describedby', tip.id);
    trigger.textContent = '?';
    if (pair !== anchor.parentElement) {
      anchor.before(pair);
      pair.append(anchor);
    }
    pair.append(trigger);
    const item = {anchor, trigger, tip};
    function enter(e) {
      if (e.pointerType !== 'mouse' || active?.pinned) return;
      clearTimeout(timer);
      timer = setTimeout(() => show(item), 300);
    }
    function exit(e) {
      if (e.pointerType !== 'mouse') return;
      if (!active?.pinned) clearTimeout(timer);
      leave(item);
    }
    // エントリーでは入力欄とラベルが別々のため、どちらでも説明を開けるようにする。
    for (const target of pair.contains(control) ? [pair] : [pair, control]) {
      target.addEventListener('pointerenter', enter);
      target.addEventListener('pointerleave', exit);
      target.addEventListener('focusin', e => {
        if (keyboard && (e.target === control || e.target === trigger)) show(item);
      });
      target.addEventListener('focusout', e => {
        if (!pair.contains(e.relatedTarget) && active === item) close();
      });
    }
    tip.addEventListener('pointerenter', () => clearTimeout(timer));
    tip.addEventListener('pointerleave', () => leave(item));
    trigger.addEventListener('click', () => {
      if (active === item && item.pinned) close();
      else show(item, true);
    });
  }
  let keyboard = false;
  document.addEventListener('keydown', e => {
    if (e.key === 'Tab') keyboard = true;
    if (e.key === 'Escape') close();
  });
  document.addEventListener('pointerdown', e => {
    keyboard = false;
    if (e.target !== active?.trigger && e.target !== active?.tip) close();
  }, true);
  // 入力が始まったら説明を閉じる。マウスを止めたまま入力した場合の遅延表示も止める。
  document.addEventListener('input', close, true);
  window.addEventListener('resize', position);
  window.addEventListener('scroll', position, true);
  window.visualViewport?.addEventListener('resize', position);
  const selector = entry
    ? '.container.py-4 :is(form input:not([type=hidden]),form select,form button.btn,a[href^="/entry/"])'
    : 'input:not([type=hidden]),select,textarea,button,a.office-button,a.menu-link,a.entry-link,a[href*="staff-roles.php"],a[href^="?view="]';
  document.querySelectorAll(selector).forEach(attach);
})();
