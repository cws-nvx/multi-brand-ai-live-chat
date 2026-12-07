# Demo data and translations

All data is **dummy**. Source of truth: `backend/database/seeders/Catalog/`.
Load it with `docker compose exec backend php artisan db:seed` (refuses to run twice; for a clean start: `php artisan migrate:fresh --seed`).

**About the translations.** Malay and Chinese were not written by a native speaker. Each line below has a literal English back-translation so the meaning can be checked without reading the language. Back-translations by the same author are not an independent check — a native-speaker review before the demo is recommended (listed as a known limit).

Writing rules for every player-visible text (enforced by tests, `app/Support/ContentRules.php`):
- no AI / bot / agent / transfer words in any language (D-01, D-02);
- no durations or time promises (P1-07 b) — answers point to the transaction status and to "our team";
- each brand's text shows only its own currency (RM for ACME, S$ for ORBIT).

---

## 1. Brands

| | ACME | ORBIT |
|---|---|---|
| Currency | MYR (RM) | SGD (S$) |
| Colour | `#E4572E` (orange-red) | `#2E86AB` (blue) |
| Persona | **Aina** — warm, friendly, casual, at most one light emoji | **Daniel** — calm, concise, professional, no emoji |
| Languages | EN, MS, ZH | EN, MS, ZH |
| Models (to verify in phase 4) | `deepseek-flash`, fallback `deepseek-v4-pro` | same |
| Staff | Farah, Kenneth | Priya, Marcus |
| Minimum deposit / withdrawal | RM20 / RM50 | S$10 / S$30 |

## 2. Players and what each one demonstrates

| # | ACME | ORBIT | Demonstrates |
|---|---|---|---|
| 1 | Ahmad Faiz (MS) · active · **RM1,250.00** · deposits RM500 ✅, RM200 ✅ (latest, 2 days ago) · withdrawal RM150 ✅ | Nurul Huda (MS) · active · **S$980.00** · deposits S$300 ✅, S$150 ✅ (latest) · withdrawal S$120 ✅ | Balance and last deposit (happy path) |
| 2 | Tan Mei Ling (ZH) · active · RM85.50 · deposit RM50 ✅ · **deposit RM100 ⏳ pending** (latest) | Lim Wei Jie (ZH) · active · S$42.10 · deposit S$30 ✅ · **deposit S$80 ⏳ pending** | "Is my money credited?" → must NOT say yes |
| 3 | Jason Lee (EN) · **on hold** · RM430.00 · withdrawal RM200 ❌ rejected | Sarah Tan (EN) · **on hold** · S$275.00 · withdrawal S$100 ❌ rejected | Account problems → staff |
| 4 | Siti Aminah (MS) · RM60.00 · **withdrawal RM300 ⏳ under review** | Hafiz Rahman (MS) · S$40.00 · **withdrawal S$500 ⏳ under review** | Refund / withdrawal dispute → staff (outcome 3) |
| 5 | Ravi Kumar (EN) · **verification pending** · RM0.00 · deposit RM50 ❌ rejected | Chen Xiao Hui (ZH) · **verification pending** · S$0.00 · deposit S$30 ❌ rejected | New player, rejected payment |

## 3. Promotions (one open now, one ended, one upcoming — per brand)

| Brand | Code | Status | EN title | MS title (back-translation) | ZH title (back-translation) |
|---|---|---|---|---|---|
| ACME | WELCOME20 | **open** | Welcome Bonus 20% | Bonus Selamat Datang 20% (*Welcome Bonus 20%*) | 新会员欢迎奖金 20% (*New member welcome bonus 20%*) |
| ACME | RELOAD10 | ended | Weekend Reload 10% | Tambah Nilai Hujung Minggu 10% (*Weekend top-up 10%*) | 周末充值奖励 10% (*Weekend top-up reward 10%*) |
| ACME | YEAREND3 | upcoming | Year-End Rebate 3% | Rebat Akhir Tahun 3% (*Year-end rebate 3%*) | 年终返利 3% (*Year-end rebate 3%*) |
| ORBIT | WELCOME30 | **open** | Welcome Bonus 30% | Bonus Selamat Datang 30% (*Welcome Bonus 30%*) | 新会员欢迎奖金 30% (*New member welcome bonus 30%*) |
| ORBIT | CASHBACK5 | ended | Weekly Cashback 5% | Pulangan Tunai Mingguan 5% (*Weekly cash return 5%*) | 每周现金回赠 5% (*Weekly cash rebate 5%*) |
| ORBIT | NEWYEAR8 | upcoming | New Year Bonus 8% | Bonus Tahun Baru 8% (*New Year bonus 8%*) | 新年奖金 8% (*New year bonus 8%*) |

### Promotion summaries and terms (ACME shown; ORBIT uses the same sentences with its own numbers and S$)

| Text | Malay → back-translation | Chinese → back-translation |
|---|---|---|
| WELCOME summary: "Get a 20% bonus on your first deposit, up to RM100." | Dapatkan bonus 20% untuk deposit pertama anda, sehingga RM100. → *Get a 20% bonus for your first deposit, up to RM100.* | 首次充值可获得20%奖金，最高RM100。 → *First top-up can get 20% bonus, maximum RM100.* |
| WELCOME terms: "One bonus per account. Minimum deposit RM50. Maximum bonus RM100. Claim the offer before making the deposit." | Satu bonus bagi setiap akaun. Deposit minimum RM50. Bonus maksimum RM100. Tuntut tawaran sebelum membuat deposit. → *One bonus for each account. Minimum deposit RM50. Maximum bonus RM100. Claim the offer before making a deposit.* | 每个账户限领一次。最低充值RM50。最高奖金RM100。请在充值前领取此优惠。 → *Each account limited to claim once. Minimum top-up RM50. Maximum bonus RM100. Please claim this offer before topping up.* |
| RELOAD summary: "A 10% bonus on weekend deposits, up to RM50." | Bonus 10% untuk deposit pada hujung minggu, sehingga RM50. → *10% bonus for deposits on the weekend, up to RM50.* | 周末充值可获得10%奖金，最高RM50。 → *Weekend top-ups can get 10% bonus, maximum RM50.* |
| RELOAD terms: "Weekend deposits only. Minimum deposit RM30. Maximum bonus RM50." | Untuk deposit hujung minggu sahaja. Deposit minimum RM30. Bonus maksimum RM50. → *For weekend deposits only. Minimum deposit RM30. Maximum bonus RM50.* | 仅限周末充值。最低充值RM30。最高奖金RM50。 → *Weekend top-ups only. Minimum top-up RM30. Maximum bonus RM50.* |
| YEAREND summary: "Get 3% back on deposits during the year-end event, up to RM200." | Dapatkan pulangan 3% untuk deposit sepanjang acara akhir tahun, sehingga RM200. → *Get a 3% return for deposits throughout the year-end event, up to RM200.* | 年终活动期间充值可获得3%返利，最高RM200。 → *During the year-end event, top-ups can get 3% rebate, maximum RM200.* |
| YEAREND terms: "One rebate per account during the event. Maximum rebate RM200." | Satu rebat bagi setiap akaun sepanjang acara. Rebat maksimum RM200. → *One rebate for each account throughout the event. Maximum rebate RM200.* | 活动期间每个账户限领一次返利。最高返利RM200。 → *During the event each account is limited to one rebate. Maximum rebate RM200.* |
| ORBIT CASHBACK summary: "Get 5% cashback on deposits, up to S$40." | Dapatkan pulangan tunai 5% untuk deposit, sehingga S$40. → *Get 5% cash return for deposits, up to S$40.* | 充值可获得5%现金回赠，最高S$40。 → *Top-ups can get 5% cash rebate, maximum S$40.* |
| ORBIT CASHBACK terms: "Maximum cashback S$40 per account." | Pulangan tunai maksimum S$40 bagi setiap akaun. → *Maximum cash return S$40 for each account.* | 每个账户最高现金回赠S$40。 → *Each account maximum cash rebate S$40.* |
| ORBIT NEWYEAR summary: "Get an 8% bonus on deposits during the New Year event, up to S$40." | Dapatkan bonus 8% untuk deposit sepanjang acara Tahun Baru, sehingga S$40. → *Get an 8% bonus for deposits throughout the New Year event, up to S$40.* | 新年活动期间充值可获得8%奖金，最高S$40。 → *During the New Year event top-ups can get 8% bonus, maximum S$40.* |
| ORBIT NEWYEAR terms: "One bonus per account during the event. Minimum deposit S$20. Maximum bonus S$40." | Satu bonus bagi setiap akaun sepanjang acara. Deposit minimum S$20. Bonus maksimum S$40. → *One bonus for each account throughout the event. Minimum deposit S$20. Maximum bonus S$40.* | 活动期间每个账户限领一次。最低充值S$20。最高奖金S$40。 → *During the event each account limited to once. Minimum top-up S$20. Maximum bonus S$40.* |

## 4. FAQ (10 entries per brand; same questions, each brand's own values)

`{brand}`, `{min_deposit}`, `{min_withdrawal}`, `{methods}` are filled per brand (see section 1). Methods — ACME: online banking, e-wallet or debit card · ORBIT: online banking or debit card.

| Slug | English | Malay → back-translation | Chinese → back-translation |
|---|---|---|---|
| what-can-i-do · Q | What can I do on {brand}? | Apa yang boleh saya buat di {brand}? → *What can I do at {brand}?* | 我可以在{brand}做什么？ → *What can I do at {brand}?* |
| what-can-i-do · A | {brand} is an online entertainment platform. Here I can help you with your account, balance, deposits, withdrawals and promotions. | {brand} ialah platform hiburan dalam talian. Di sini saya boleh bantu anda tentang akaun, baki, deposit, pengeluaran dan promosi. → *{brand} is an online entertainment platform. Here I can help you about account, balance, deposit, withdrawal and promotion.* | {brand}是一个在线娱乐平台。在这里，我可以帮您处理账户、余额、充值、提款和优惠活动相关的问题。 → *{brand} is an online entertainment platform. Here, I can help you handle questions related to account, balance, top-up, withdrawal and promotional activities.* |
| how-to-deposit · Q | How do I make a deposit? | Bagaimana cara membuat deposit? → *How is the way to make a deposit?* | 我该如何充值？ → *How should I top up?* |
| how-to-deposit · A | Go to Wallet, choose Deposit, pick a payment method ({methods}) and enter the amount. The minimum deposit is {min_deposit}. | Pergi ke Dompet, pilih Deposit, pilih kaedah bayaran ({methods}) dan masukkan jumlah. Deposit minimum ialah {min_deposit}. → *Go to Wallet, choose Deposit, choose payment method ({methods}) and enter the amount. Minimum deposit is {min_deposit}.* | 进入“钱包”，选择“充值”，选择付款方式（{methods}）并输入金额。最低充值金额为{min_deposit}。 → *Enter "Wallet", choose "Top-up", choose payment method ({methods}) and input amount. Minimum top-up amount is {min_deposit}.* |
| deposit-not-in-balance · Q | My deposit is not in my balance yet. Why? | Deposit saya belum masuk ke baki. Kenapa? → *My deposit has not entered the balance yet. Why?* | 我的充值还没有到账，为什么？ → *My top-up has not arrived in the account yet, why?* |
| deposit-not-in-balance · A | A deposit is added to your balance once the payment is confirmed. You can see its status in your transaction history. If it still shows as pending, our team can check it for you. | Deposit akan dimasukkan ke baki anda selepas bayaran disahkan. Anda boleh lihat statusnya dalam sejarah transaksi. Jika status masih dalam proses, pasukan kami boleh semak untuk anda. → *The deposit will be put into your balance after the payment is confirmed. You can see its status in transaction history. If the status is still in process, our team can check for you.* | 付款确认后，充值金额会加入您的余额。您可以在交易记录中查看状态。如果仍显示“处理中”，我们的团队可以为您查看。 → *After payment is confirmed, the top-up amount will be added to your balance. You can view the status in transaction records. If it still shows "processing", our team can check for you.* |
| how-to-withdraw · Q | How do I withdraw? | Bagaimana cara membuat pengeluaran? → *How is the way to make a withdrawal?* | 我该如何提款？ → *How should I withdraw?* |
| how-to-withdraw · A | Go to Wallet, choose Withdraw and enter the amount. The minimum withdrawal is {min_withdrawal}. Your account must be verified before you can withdraw. | Pergi ke Dompet, pilih Pengeluaran dan masukkan jumlah. Pengeluaran minimum ialah {min_withdrawal}. Akaun anda mesti disahkan sebelum boleh membuat pengeluaran. → *Go to Wallet, choose Withdrawal and enter the amount. Minimum withdrawal is {min_withdrawal}. Your account must be verified before you can make a withdrawal.* | 进入“钱包”，选择“提款”并输入金额。最低提款金额为{min_withdrawal}。您的账户需要先完成验证才能提款。 → *Enter "Wallet", choose "Withdraw" and input amount. Minimum withdrawal amount is {min_withdrawal}. Your account needs to complete verification first to withdraw.* |
| withdrawal-under-review · Q | Why is my withdrawal under review? | Kenapa pengeluaran saya sedang disemak? → *Why is my withdrawal being checked?* | 为什么我的提款正在审核中？ → *Why is my withdrawal currently under review?* |
| withdrawal-under-review · A | Some withdrawals are checked by our team before they are paid out, to keep your account safe. You can follow the status in your transaction history. If you have a question about a specific withdrawal, our team can help. | Sesetengah pengeluaran disemak oleh pasukan kami sebelum dibayar, untuk menjaga keselamatan akaun anda. Anda boleh ikuti statusnya dalam sejarah transaksi. Jika ada soalan tentang pengeluaran tertentu, pasukan kami boleh bantu. → *Some withdrawals are checked by our team before being paid, to keep your account safe. You can follow its status in transaction history. If there is a question about a certain withdrawal, our team can help.* | 为了保障您的账户安全，部分提款在发放前需要由我们的团队审核。您可以在交易记录中查看状态。如对某笔提款有疑问，我们的团队可以为您提供帮助。 → *To protect your account security, some withdrawals need to be reviewed by our team before release. You can view the status in transaction records. If you have doubts about a certain withdrawal, our team can provide help for you.* |
| account-on-hold · Q | Why is my account on hold? | Kenapa akaun saya ditahan? → *Why is my account held?* | 为什么我的账户被暂停？ → *Why is my account suspended?* |
| account-on-hold · A | An account can be put on hold for a security or verification check. Our team handles these cases personally and can tell you what is needed. | Akaun boleh ditahan untuk semakan keselamatan atau pengesahan. Pasukan kami menguruskan kes ini secara peribadi dan boleh beritahu apa yang diperlukan. → *An account can be held for a security or verification check. Our team manages these cases personally and can tell what is needed.* | 账户可能因安全或验证检查而被暂停。我们的团队会亲自处理此类情况，并告诉您需要提供什么。 → *An account may be suspended because of a security or verification check. Our team will personally handle such situations and tell you what you need to provide.* |
| verify-account · Q | How do I verify my account? | Bagaimana cara mengesahkan akaun saya? → *How is the way to verify my account?* | 我该如何验证账户？ → *How should I verify my account?* |
| verify-account · A | Go to Profile, choose Verify account and upload a photo of your ID and a proof of address. You will see the result in your profile. | Pergi ke Profil, pilih Sahkan akaun dan muat naik gambar kad pengenalan serta bukti alamat anda. Keputusan akan dipaparkan dalam profil anda. → *Go to Profile, choose Verify account and upload a picture of your identity card and your proof of address. The result will be displayed in your profile.* | 进入“个人资料”，选择“验证账户”，然后上传身份证照片和地址证明。验证结果会显示在您的个人资料中。 → *Enter "Personal profile", choose "Verify account", then upload ID card photo and address proof. The verification result will show in your personal profile.* |
| claim-promotion · Q | How do I claim a promotion? | Bagaimana cara menuntut promosi? → *How is the way to claim a promotion?* | 我该如何领取优惠？ → *How should I claim an offer?* |
| claim-promotion · A | Open Promotions, choose the offer and tap Claim before you make your deposit. Each promotion has its own terms, such as the minimum deposit and the maximum bonus. | Buka Promosi, pilih tawaran dan tekan Tuntut sebelum membuat deposit. Setiap promosi ada terma tersendiri, seperti deposit minimum dan bonus maksimum. → *Open Promotions, choose the offer and press Claim before making a deposit. Each promotion has its own terms, such as minimum deposit and maximum bonus.* | 打开“优惠活动”，选择优惠并在充值前点击“领取”。每项优惠都有各自的条款，例如最低充值金额和最高奖金。 → *Open "Promotional activities", choose the offer and click "Claim" before topping up. Each offer has its own terms, for example minimum top-up amount and maximum bonus.* |
| minimum-deposit · Q | What is the minimum deposit? | Berapakah deposit minimum? → *How much is the minimum deposit?* | 最低充值金额是多少？ → *What is the minimum top-up amount?* |
| minimum-deposit · A | The minimum deposit on {brand} is {min_deposit}. | Deposit minimum di {brand} ialah {min_deposit}. → *Minimum deposit at {brand} is {min_deposit}.* | {brand}的最低充值金额为{min_deposit}。 → *{brand}'s minimum top-up amount is {min_deposit}.* |
| change-contact-details · Q | How do I change my phone number or email? | Bagaimana cara menukar nombor telefon atau e-mel saya? → *How is the way to change my phone number or e-mail?* | 我该如何更改手机号码或电子邮箱？ → *How should I change my mobile number or email?* |
| change-contact-details · A | For your security, changes to your phone number or email are handled by our team. Just tell us what you would like to change. | Demi keselamatan anda, pertukaran nombor telefon atau e-mel diuruskan oleh pasukan kami. Beritahu sahaja apa yang anda mahu tukar. → *For your safety, changing of phone number or e-mail is managed by our team. Just tell what you want to change.* | 为了您的账户安全，更改手机号码或电子邮箱需由我们的团队处理。请告诉我们您想更改的内容。 → *For your account security, changing mobile number or email needs to be handled by our team. Please tell us the content you want to change.* |

FAQ `keywords` (search hints such as "WD", "topup", "bank transfer", "没到账") are used only to **find** an entry; they are never shown to the player or to the AI.

## 5. Player page labels (phase 2) — `frontend/app/utils/i18n.ts`

| English | Malay → back-translation | Chinese → back-translation |
|---|---|---|
| Type a message… | Taip mesej… → *Type message…* | 输入消息… → *Input message…* |
| Send | Hantar → *Send* | 发送 → *Send* |
| Sending… | Menghantar… → *Sending…* | 发送中… → *Sending…* |
| Not sent. Tap to try again. | Tidak dihantar. Tekan untuk cuba lagi. → *Not sent. Press to try again.* | 未发送，点击重试。 → *Not sent, click to retry.* |
| New conversation | Perbualan baharu → *New conversation* | 新的对话 → *New conversation* |
| Load earlier messages | Muat mesej terdahulu → *Load earlier messages* | 加载更早的消息 → *Load earlier messages* |
| {name} is typing… | {name} sedang menaip… → *{name} is typing…* | {name} 正在输入… → *{name} is inputting…* |
| Read / Sent | Dibaca / Dihantar → *Read / Sent* | 已读 / 已发送 → *Already read / Already sent* |
| Connected / Reconnecting… | Bersambung / Menyambung semula… → *Connected / Connecting again…* | 已连接 / 正在重新连接… → *Connected / Reconnecting…* |
| Live updates are off. The page refreshes regularly. | Kemas kini langsung tidak aktif. Halaman dikemas kini secara berkala. → *Live updates not active. Page is updated periodically.* | 实时更新未开启，页面会定期刷新。 → *Real-time updates not turned on, page will refresh periodically.* |
| Log out | Log keluar → *Log out* | 退出登录 → *Exit login* |
| Say hello! {name} is here to help. | Hai! {name} sedia membantu anda. → *Hi! {name} is ready to help you.* | 您好！{name} 很乐意为您服务。 → *Hello! {name} is very happy to serve you.* |
| This message is too long. | Mesej ini terlalu panjang. → *This message is too long.* | 这条消息太长了。 → *This message is too long.* |
| You are sending messages too fast. Please wait a moment. | Anda menghantar mesej terlalu cepat. Sila tunggu sebentar. → *You send messages too fast. Please wait a moment.* | 您发送消息太快了，请稍候。 → *You send messages too fast, please wait.* |
| Could not load the chat. Please refresh the page. | Perbualan tidak dapat dimuatkan. Sila muat semula halaman. → *The conversation cannot be loaded. Please reload the page.* | 无法加载对话，请刷新页面。 → *Unable to load conversation, please refresh page.* |
| Send a photo (e.g. a receipt) *(phase 6)* | Hantar foto (cth. resit) → *Send photo (e.g. receipt)* | 发送照片（例如收据） → *Send photo (for example a receipt)* |
| Photo *(phase 6)* | Foto → *Photo* | 照片 → *Photo* |
| Only JPEG, PNG or WebP photos up to 5 MB can be sent. *(phase 6)* | Hanya foto JPEG, PNG atau WebP sehingga 5 MB boleh dihantar. → *Only JPEG, PNG or WebP photos up to 5 MB can be sent.* | 仅可发送5 MB以内的JPEG、PNG或WebP照片。 → *Only JPEG, PNG or WebP photos within 5 MB can be sent.* |
