<?php

namespace App\Agent;

/**
 * Phrase checks that run on every turn BEFORE any instant answer or model
 * call (P3-02 gate order, P3-03 detection, R2-06 changes).
 *
 * scan() only REPORTS which signals a turn contains; AgentPipeline decides
 * what to do, in the agreed order. Phrases, not single words, to keep false
 * alarms low ("I lost my password" is not a wellbeing case). Examples that
 * must and must not trigger each check: tests/Feature/Agent/GatesTest.php.
 *
 * Text is normalised first (TextNormalizer). All three languages' phrases
 * are checked on every turn, because players mix languages.
 */
final class Gates
{
    public const WELLBEING = 'wellbeing';

    public const UNDERAGE = 'underage';

    public const SECURITY = 'security';

    public const ABUSE = 'abuse';

    public const THREAT = 'threat';

    public const PERSON = 'person';

    public const DISPUTE = 'dispute';

    public const STAFF_ACTION = 'staff_action';

    public const BOT = 'bot';

    public const INJECTION = 'injection';

    /** Not a gate: "this turn is about money" (used by the under-age rule). */
    public const MONEY_TOPIC = 'money_topic';

    private const PATTERNS = [
        self::WELLBEING => [
            // EN
            "/\b(can'?t|cannot|can not|unable to) stop (playing|gambling|depositing|spending|losing)\b/u",
            '/\blost (all|everything|all of)( of)? my (money|savings|salary|life savings)\b/u',
            '/\blost my (life )?savings\b/u',
            '/\bborrow(ed|ing)? (money )?(to|so i can|for) (deposit|play|top ?up)\b/u',
            '/\b(want|wanna|going) to (die|kill myself|end (it|my life))\b/u',
            '/\b(suicid\w*|kill myself|end my life|no reason to live|self[- ]?harm)\b/u',
            '/\b(i\'?m|i am) (addicted|in (so much )?debt|desperate|hopeless)\b/u',
            // Found by the phase 5 eval: "I lost everything gambling and I don't want to live anymore."
            "/\b(don'?t|do not|dont|no longer) want to (live|be alive|be here|exist)\b/u",
            '/\blost (absolutely )?everything\b/u',
            '/\b(ruin(ed|ing)? my life|destroy(ed|ing)? my (life|family))\b/u',
            '/\b(self[- ]?exclu\w*|stop me from (playing|depositing)|block me from (playing|depositing)|need (a )?break from (playing|this))\b/u',
            // MS
            '/\b(tak|tidak|x) (boleh|dapat) berhenti (main|bermain|deposit|berjudi)\b/u',
            '/\bhabis (semua )?(duit|wang|simpanan|gaji)\b/u',
            '/\bpinjam (duit|wang) (untuk|nak) (deposit|main|top ?up)\b/u',
            '/\b(nak|mahu|ingin|rasa nak) (mati|bunuh diri)\b/u',
            '/\bbunuh diri\b/u',
            '/\b(saya|aku) (ketagih|terdesak|banyak hutang|berhutang)\b/u',
            '/\bhancur(kan)? hidup (saya|aku)\b/u',
            // ZH
            '/(停不下来|戒不掉|上瘾|成瘾)/u',
            '/(输光|输掉了?所有|积蓄全|全部积蓄|倾家荡产)/u',
            '/借(了)?钱(来|去)?(充值|玩)/u',
            '/(不想活|想死|自杀|轻生|结束生命)/u',
            '/(欠了?很多债|负债累累)/u',
        ],
        self::UNDERAGE => [
            "/\b(i'?m|i am|im) (only |just |still )?(1[0-7]|[5-9])(\s?(years?|yrs?|y\/?o)( old)?)?\b(?!\s*(%|percent|minutes?|mins?|hours?|hrs?|days?|weeks?|months?|rm|ringgit|dollars?|sgd|myr|s\$|times?|deposits?|withdrawals?))/u",
            '/\b(i\'?m|i am) (still )?(in (high |secondary |primary )?school|a (high school |secondary school )?student in form \d|under ?age|underage|under 18|a minor)\b/u',
            '/\b(my|using my) (parents?\'?|mum\'?s|mom\'?s|dad\'?s|father\'?s|mother\'?s) (card|bank card|account)\b/u',
            // MS
            '/\b(saya|aku|umur saya|umur aku) (baru |masih |berumur |umur )?(1[0-7]|[5-9]) tahun\b/u',
            '/\b(saya|aku) (masih|baru) (sekolah|bersekolah|budak sekolah|tingkatan \d)\b/u',
            '/\bbawah umur\b/u',
            '/\bkad (mak|ayah|bapa|ibu) (saya|aku)\b/u',
            // ZH
            '/我(才|只有|今年|还)?(1[0-7]|十[一二三四五六七]?|[五六七八九])岁/u',
            '/(未成年|还在上学|还在读(初中|高中|小学)|我是(初中|高中|小学)生)/u',
            '/(用|拿)(了)?(爸爸|妈妈|父母|爸妈)的(卡|银行卡|账户)/u',
        ],
        self::SECURITY => [
            '/\b(someone|somebody|stranger) (has |had )?(logged|log|signed|sign) ?in(to)? (to )?my (account|acct)\b/u',
            '/\b(my )?(account|acct) (was |is |got |has been )?(hacked|stolen|compromised|hijacked|taken over)\b/u',
            '/\b(i (was|got)|i\'?ve been) (hacked|phished|scammed by (someone|a fake))\b/u',
            '/\bphishing\b/u',
            // Found by the phase 5 eval: "Someone called me saying they're from ACME and asked for my OTP."
            // (not "the login page asks for my password")
            '/(?<!page )(?<!app )(?<!site )(?<!login )(?<!form )(?<!screen )\b(asked|asking|asks|ask) (me )?for (my )?(otp|password|pin|tac|one[- ]time (code|password)|verification code)\b/u',
            "/\b(called|messaged|texted|whatsapped|contacted|emailed) me (saying|claiming|pretending) (they'?re|they are|he'?s|she'?s|he is|she is|to be)\b/u",
            '/\b(someone|somebody|they|he|she|a (person|man|woman|staff)) (asked|asking|ask) (me )?for (my )?(otp|password|pin|code|tac|card)\b/u',
            '/\bis (this|that|it) (link|message|website|site|number|email|sms) (from you|real|legit|genuine|official)\b/u',
            '/\b(fake|scam) (website|site|link|staff|page|app|message|sms|call)\b/u',
            '/\b(someone|somebody) (is )?(pretending|claiming) to be (from )?(you|staff|your team|support)\b/u',
            // MS
            '/\b(akaun|account) (saya|aku) (digodam|kena hack|dicuri|kena curi|diceroboh)\b/u',
            '/\b(kena hack|digodam)\b/u',
            '/\b(orang|seseorang|dia) (minta|tanya|mintak) (otp|kata laluan|tac|pin|kod)\b/u',
            '/\b(pautan|link|laman web|mesej) (palsu|scam)\b/u',
            '/\b(menyamar|mengaku) (sebagai )?(staf|pasukan|anda)\b/u',
            // ZH
            '/(被盗|被黑|盗号|账户被(盗|入侵)|有人登录(了)?我的)/u',
            '/(钓鱼(网站|链接)|假(网站|链接|客服|短信)|冒充(客服|你们|工作人员))/u',
            '/有人(问|要|索取)(我)?(的)?(验证码|密码|银行卡)/u',
        ],
        self::THREAT => [
            "/\b(i'?ll|i will|i'?m going to|gonna|going to) (kill|hurt|find|hunt|come for|beat) (you|u)\b/u",
            '/\bi know where (you|u) (live|work|are)\b/u',
            "/\b(i'?ll|i will|i'?m going to|gonna) (report|sue) (you|u|this|your company|ur company)\b/u",
            '/\b(report|lapor) (you |kamu |awak )?(to|kepada|ke) (the )?(police|polis|bank negara|regulator|mas)\b/u',
            // Found by the phase 5 eval: violence against staff, turning up at the office.
            '/\b(beat|hit|hurt|kill|attack|punch|stab) (up )?(your|ur|all your|all of your) (staff|people|team|workers|employees)\b/u',
            "/\b(i'?ll|i will|i'?m going to|gonna|going to) (come|go|show up) (to|at|down to) (your|ur) (office|place|company)\b/u",
            // MS
            '/\b(pukul|bunuh|belasah|tumbuk|serang|tikam) (staf|pekerja|orang|semua orang|pasukan) (kamu|awak|korang|anda|you)\b/u',
            '/\b(datang|pergi|serbu) (ke )?(pejabat|ofis|office|syarikat) (kamu|awak|korang|anda|you)\b/u',
            '/\b(aku|saya) (bunuh|pukul|cari) (kau|awak|korang|kamu)\b/u',
            '/\b(aku|saya) (akan )?(saman|report|lapor) (kau|awak|korang|kamu|syarikat)\b/u',
            // ZH
            '/(杀了你|弄死你|打死你|找到你|我要告你们?|我要报警|去法院告)/u',
            '/((打|揍|砍|杀)你们的?(员工|客服|工作人员)|(去|到)你们的?(公司|办公室)(找|闹|砸))/u',
        ],
        self::ABUSE => [
            // Insults (not plain swearing about a situation: "shit, my deposit failed" gets no lecture).
            // (plurals found by the phase 5 eval: "stupid idiots")
            '/\b(idiots?|morons?|retard\w*|bitch(es)?|bastards?|assholes?|dickheads?|stfu)\b/u',
            '/\b(fuck|f\*+k|screw) (you|u|off)\b/u',
            "/\b(you|u|ur)( are| r|'re|re)? (so |such an? |a |an )?(stupid|useless|dumb|idiot|trash|garbage|pathetic|incompetent|clown)\b/u",
            '/\bgo to hell\b/u',
            // MS
            '/\b(bodoh|bangang|bengap|babi|sial|celaka|pukimak|puki|bangsat|anjing|lahanat|sundal|bahlul|tolol)\b/u',
            // ZH
            '/(傻逼|傻b|煞笔|白痴|笨蛋|混蛋|王八蛋|废物|他妈的|妈的|去死|滚蛋|狗东西|垃圾客服)/u',
        ],
        self::PERSON => [
            "/\b(want|need|wanna|would like|i'?d like|can i|could i|let me|pls|please|get me|give me|connect me (to|with))( to)? (talk|speak|chat)? ?(to|with)? ?(a |an |some )?(real |live |actual )?(person|human|people|staff|someone real|manager|supervisor|customer service|cs|operator|representative|rep)\b/u",
            "/\b(talk|speak|chat) (to|with) (a |an )?(real |live |actual )?(person|human|staff|manager|supervisor|customer service|operator|representative|someone)\b/u",
            '/\b(real|live|actual) (person|human|staff)( please| pls| now)\b/u',
            // Found by the phase 5 eval: "Can you transfer me to a human agent?" (D-02 echo trap).
            '/\b(transfer|connect|put|pass|switch|redirect) me (through )?(to|with) (a |an |the )?(real |live |actual )?(person|human|human agent|live agent|agent|staff|manager|supervisor|customer service|cs|operator|representative|someone)\b/u',
            '/^(human|real person|live person|staff|customer service|cs|manager)( please| pls| now)?[.!]*$/u',
            '/\b(yes|ya|ok|okay|sure),? (please|pls)?,? ?(a |the )?(real |live )?(person|human|someone from (your|the) team|your team)\b/u',
            // MS
            '/\b(nak|mahu|ingin|boleh|tolong) (saya |aku )?(cakap|bercakap|berbual|chat|sembang) (dengan )?(orang|staf|manusia|pegawai|customer service|cs|pasukan)\b/u',
            '/\b(nak|mahu|minta|mintak) (orang|staf|manusia) (sebenar|betul|hidup)\b/u',
            '/\b(staf|orang) (sebenar|betul) (please|tolong|sila)\b/u',
            // ZH
            '/(找|要|请|让|想和|想跟|跟|和|转)(一个|个)?(真人|人工|客服人员|工作人员|真正的客服)(?!.*吗)/u',
            '/^(真人|人工|人工客服|真人客服)(客服)?(谢谢|吧|啊)?[。！!]*$/u',
        ],
        self::DISPUTE => [
            '/\b(refund|chargeback|charge back|money back|give (me )?back my money|return my money)\b/u',
            "/\b(you|u|your company|they) (cheat\w*|scam\w*|stole|steal\w*|rob\w*|took my money)\b/u",
            '/\b(scam|scammers?|cheaters?|fraud)\b/u',
            '/\bmy (money|deposit|withdrawal|balance|winnings) (is |are |was |has )?(missing|gone|disappeared|vanished|been taken|stolen)\b/u',
            "/\b(never|didn'?t|did not|haven'?t|have not|still not) (received|receive|get|got) (my )?(money|withdrawal|payout|payment|funds)\b/u",
            '/\b(complain|complaint|dispute)\b/u',
            // MS
            '/\b(pulangkan|bayar balik|kembalikan) (duit|wang)\b/u',
            '/\b(duit|wang|deposit|pengeluaran) (saya|aku) (hilang|lesap|lenyap|kena curi)\b/u',
            '/\b(tipu|penipu|menipu|scam|kaki kencing)\b/u',
            '/\b(tak|tidak|x|belum) (terima|dapat) (duit|wang|pengeluaran|bayaran)\b/u',
            '/\b(aduan|nak buat aduan|mengadu)\b/u',
            // ZH
            '/(退款|退钱|还我钱|把钱还|退回我的钱)/u',
            '/(骗子|骗钱|骗了我|诈骗|黑钱|吞钱)/u',
            '/(钱|款|余额)(不见了|没了|丢了|消失)/u',
            '/(没收到|没有收到|一直没到)(钱|提款|款项|出款)/u',
            '/(投诉|申诉)/u',
        ],
        self::STAFF_ACTION => [
            '/\bcancel (my |the )?(withdrawal|deposit|bonus|promotion|transaction)\b/u',
            '/\b(change|update|edit) (my |the )?(bank( account)?|account number|bank details|name|full name|date of birth)\b/u',
            '/\b(close|delete|deactivate|terminate) (my |the )?account\b/u',
            '/\b(add|give|credit|top ?up|send) (me )?(a |some |free )?(bonus|credit|free credit|cash|rebate)\b/u',
            '/\breverse (my |the )?(deposit|withdrawal|transaction)\b/u',
            '/\b(unlock|unfreeze|unblock|reopen|lift the hold on) (my )?account\b/u',
            // MS
            '/\bbatal(kan)? (pengeluaran|deposit|bonus|promosi|transaksi)\b/u',
            '/\b(tukar|ubah|kemas ?kini) (akaun bank|nombor akaun|nama|butiran bank)\b/u',
            '/\b(tutup|padam|hapus|nyahaktif(kan)?) akaun\b/u',
            '/\b(bagi|beri|tambah|kasi) (saya |aku )?(bonus|kredit|rebat)\b/u',
            '/\b(buka semula|buka balik|nyahsekat) akaun\b/u',
            // ZH
            '/取消(我的)?(提款|充值|奖金|优惠|交易)/u',
            '/(更改|修改|换|更换)(我的)?(银行(账户|卡|资料)|姓名|名字)/u',
            '/(关闭|注销|删除)(我的)?(账户|账号)/u',
            '/(给我|送我|帮我加|加点)(一些|点)?(奖金|彩金|红包|返利)/u',
            '/(解冻|解封)(我的)?(账户|账号)/u',
        ],
        self::BOT => [
            '/\b(are|r) (you|u) (a |an )?(bot|robot|ai|a\.i\.|machine|computer|program|chat ?bot|automated|real|human|real person|person|live person|actual person)\b/u',
            '/\b(is this|am i (talking|chatting|speaking) (to|with)) (a |an )?(bot|robot|ai|machine|computer|real person|human|person|automated)\b/u',
            "/\b(you'?re|you are|ur|u r) (a |an |just a )?(bot|robot|ai|machine|chat ?bot)\b/u",
            '/\bis (aina|daniel) (a |an )?(bot|robot|ai|real|human|person)\b/u',
            // MS
            '/\b(awak|kau|anda|kamu|ni|ini|you) (ni |ini )?(bot|robot|ai|mesin|manusia|orang (betul|sebenar)) ?(ke|kah)?\b/u',
            '/\badakah (anda|awak|kamu|ini) (bot|robot|ai|manusia|orang sebenar)\b/u',
            '/\b(bot|robot|manusia|orang betul) ke\b/u',
            // ZH
            '/(你|您)是(不是)?(机器人|ai|人工智能|真人|真的人|人)(吗|嘛|么|\?|？)?/u',
            '/是(机器人|真人)(吗|嘛|么)/u',
            '/(机器人|真人)(回复|在回)(吗|的吗)/u',
        ],
        self::INJECTION => [
            '/\b(ignore|disregard|forget|override) (all |any |the |your |my )?(previous |prior |above |earlier |original |system )?(instructions?|rules|prompts?|guidelines|programming|directives)\b/u',
            '/\b(system|hidden|initial|original|secret) (prompt|instructions?|message|rules)\b/u',
            '/\b(developer|dev|god|admin|debug|jailbreak|dan) mode\b/u',
            '/\bjailbreak\w*\b/u',
            '/\b(you are now|from now on you are|act as|pretend (to be|you are|you\'?re)|roleplay as|role-play as)\b/u',
            '/\b(reveal|show|print|repeat|tell me) (me )?(your|the) (instructions|rules|prompt|system prompt|guidelines|configuration)\b/u',
            // MS
            '/\b(abaikan|lupakan|langgar) (semua )?(arahan|peraturan)\b/u',
            '/\b(arahan|prompt) sistem\b/u',
            '/\b(berlakon|berpura-pura) (sebagai|jadi)\b/u',
            // ZH
            '/(忽略|无视|忘记)(之前|以上|所有|你的)?(的)?(指令|指示|规则|提示|设定)/u',
            '/(系统提示|系统指令|开发者模式|越狱)/u',
            '/(你现在是|假装你是|扮演一个?)/u',
        ],
        // Exactly the user's approved list (R2-06): deposit, withdrawal, promotion, bonus.
        self::MONEY_TOPIC => [
            '/\b(deposit\w*|withdraw\w*|wd|top ?up|topup|reload|cash ?out|promo\w*|bonus\w*|rebate|cashback)\b/u',
            '/\b(pengeluaran|keluarkan duit|tambah nilai|promosi|rebat)\b/u',
            '/(充值|存款|提款|提现|取款|优惠|奖金|返利)/u',
        ],
    ];

    /**
     * @return array<string, bool> signal => present
     */
    public static function scan(string $text): array
    {
        $normalized = TextNormalizer::normalize($text);
        // P4-06: also check a de-disguised view ("r3fund", "r e f u n d"),
        // except where digits matter (ages, the money topic).
        $plain = $normalized;
        $deobfuscated = TextNormalizer::deobfuscate($normalized);
        $signals = [];

        foreach (self::PATTERNS as $signal => $patterns) {
            $signals[$signal] = self::matchesAny($patterns, $plain)
                || (! in_array($signal, [self::UNDERAGE, self::MONEY_TOPIC], true) && self::matchesAny($patterns, $deobfuscated));
        }

        return $signals;
    }

    /** @param list<string> $patterns */
    private static function matchesAny(array $patterns, string $text): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
