<?php

namespace Lzhx00\RagCore\TextSplitter;

use Normalizer;

/**
 * Characters that look like ordinary Chinese characters but are other code points: Kangxi radicals
 * (⽰ U+2F70 for 示), CJK radical supplement forms (⻑ for 長), compatibility ideographs, and the
 * Latin ligatures (ﬁ) the same fonts use. PDF
 * fonts often map their glyphs to these, and a passage holding "⽂件" is not found by "文件".
 *
 * Only these blocks are changed. NFKC on the whole text would also turn full-width punctuation and
 * letters into half-width ones.
 */
final class CjkCompatibility
{
    /** Radical supplement forms with an ordinary character of the same meaning (Unicode's EquivalentUnifiedIdeograph). */
    private const RADICALS = [
        '⺅' => '亻', '⺆' => '冂', '⺊' => '卜', '⺌' => '小', '⺎' => '兀', '⺏' => '尣', '⺐' => '尢', '⺒' => '巳',
        '⺓' => '幺', '⺔' => '彑', '⺖' => '忄', '⺗' => '心', '⺘' => '扌', '⺙' => '攵', '⺛' => '旡', '⺟' => '母',
        '⺠' => '民', '⺡' => '氵', '⺢' => '氺', '⺣' => '灬', '⺤' => '爫', '⺦' => '丬', '⺧' => '牛', '⺨' => '犭',
        '⺩' => '王', '⺪' => '疋', '⺫' => '目', '⺬' => '示', '⺭' => '礻', '⺯' => '糹', '⺰' => '纟', '⺱' => '罓',
        '⺲' => '罒', '⺷' => '羊', '⺹' => '耂', '⺺' => '肀', '⺻' => '聿', '⺼' => '肉', '⺽' => '臼', '⺾' => '艹',
        '⻁' => '虎', '⻂' => '衤', '⻃' => '覀', '⻄' => '西', '⻅' => '见', '⻆' => '角', '⻈' => '讠', '⻉' => '贝',
        '⻋' => '车', '⻍' => '辶', '⻐' => '钅', '⻑' => '長', '⻒' => '镸', '⻓' => '长', '⻔' => '门', '⻖' => '阝',
        '⻗' => '雨', '⻘' => '青', '⻙' => '韦', '⻚' => '页', '⻛' => '风', '⻜' => '飞', '⻝' => '食', '⻟' => '飠',
        '⻠' => '饣', '⻢' => '马', '⻣' => '骨', '⻤' => '鬼', '⻥' => '鱼', '⻦' => '鸟', '⻧' => '卤', '⻨' => '麦',
        '⻩' => '黄', '⻪' => '黾', '⻫' => '斉', '⻬' => '齐', '⻭' => '歯', '⻮' => '齿', '⻯' => '竜', '⻰' => '龙',
        '⻱' => '龜', '⻲' => '亀', '⻳' => '龟',
    ];

    /** Latin ligatures from the same fonts: "ﬁle" is not found by "file". */
    private const LIGATURES = ['ﬀ' => 'ff', 'ﬁ' => 'fi', 'ﬂ' => 'fl', 'ﬃ' => 'ffi', 'ﬄ' => 'ffl', 'ﬅ' => 'st', 'ﬆ' => 'st'];

    /** The 214 Kangxi radicals, U+2F00 to U+2FD5, and the characters they stand for (their NFKC forms). */
    private const KANGXI      = '⼀⼁⼂⼃⼄⼅⼆⼇⼈⼉⼊⼋⼌⼍⼎⼏⼐⼑⼒⼓⼔⼕⼖⼗⼘⼙⼚⼛⼜⼝⼞⼟⼠⼡⼢⼣⼤⼥⼦⼧⼨⼩⼪⼫⼬⼭⼮⼯⼰⼱⼲⼳⼴⼵⼶⼷⼸⼹⼺⼻⼼⼽⼾⼿⽀⽁⽂⽃⽄⽅⽆⽇⽈⽉⽊⽋⽌⽍⽎⽏⽐⽑⽒⽓⽔⽕⽖⽗⽘⽙⽚⽛⽜⽝⽞⽟⽠⽡⽢⽣⽤⽥⽦⽧⽨⽩⽪⽫⽬⽭⽮⽯⽰⽱⽲⽳⽴⽵⽶⽷⽸⽹⽺⽻⽼⽽⽾⽿⾀⾁⾂⾃⾄⾅⾆⾇⾈⾉⾊⾋⾌⾍⾎⾏⾐⾑⾒⾓⾔⾕⾖⾗⾘⾙⾚⾛⾜⾝⾞⾟⾠⾡⾢⾣⾤⾥⾦⾧⾨⾩⾪⾫⾬⾭⾮⾯⾰⾱⾲⾳⾴⾵⾶⾷⾸⾹⾺⾻⾼⾽⾾⾿⿀⿁⿂⿃⿄⿅⿆⿇⿈⿉⿊⿋⿌⿍⿎⿏⿐⿑⿒⿓⿔⿕';
    private const KANGXI_AS   = '一丨丶丿乙亅二亠人儿入八冂冖冫几凵刀力勹匕匚匸十卜卩厂厶又口囗土士夂夊夕大女子宀寸小尢尸屮山巛工己巾干幺广廴廾弋弓彐彡彳心戈戶手支攴文斗斤方无日曰月木欠止歹殳毋比毛氏气水火爪父爻爿片牙牛犬玄玉瓜瓦甘生用田疋疒癶白皮皿目矛矢石示禸禾穴立竹米糸缶网羊羽老而耒耳聿肉臣自至臼舌舛舟艮色艸虍虫血行衣襾見角言谷豆豕豸貝赤走足身車辛辰辵邑酉釆里金長門阜隶隹雨靑非面革韋韭音頁風飛食首香馬骨高髟鬥鬯鬲鬼魚鳥鹵鹿麥麻黃黍黑黹黽鼎鼓鼠鼻齊齒龍龜龠';

    private static ?array $table = null;

    public static function normalize(string $text): string
    {
        if (!preg_match('/[\x{2E80}-\x{2EFF}\x{2F00}-\x{2FDF}\x{F900}-\x{FAFF}\x{FB00}-\x{FB06}]/u', $text)) {
            return $text;
        }

        self::$table ??= array_combine(mb_str_split(self::KANGXI, 1, 'UTF-8'), mb_str_split(self::KANGXI_AS, 1, 'UTF-8')) + self::RADICALS + self::LIGATURES;
        $text = strtr($text, self::$table);

        // Compatibility ideographs (U+F900 to U+FAFF) each have a single-character canonical form;
        // without the intl extension they are left as they are.
        if (!class_exists(Normalizer::class)) return $text;

        return (string) preg_replace_callback(
            '/[\x{F900}-\x{FAFF}]/u',
            fn(array $m) => Normalizer::normalize($m[0], Normalizer::FORM_KC) ?: $m[0],
            $text,
        );
    }
}
