<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 炼丹池 —— 药引 / 丹方 / 品阶 数据源
 * 这里存放所有“随机碰撞”的基础素材：主题、风格、情绪、场景、天时、排毒，
 * 以及“丹方（配方）”与“品阶（稀有度）”。模型只负责把抽到的药引炼成作品。
 */

if(!function_exists('alchemy_data')) {

	// 君：核心主题
	$GLOBALS['alchemy_themes'] = array(
		'失恋', '暗恋', '重逢', '告别', '漂泊', '归乡', '童年', '青春', '孤独', '自由',
		'星空', '深海', '赛博都市', '废土', '江湖', '山海', '太空拾荒', '时间旅行', '机械觉醒', '雨夜',
		'盛夏', '旧胶片', '末班地铁', '失眠', '梦想', '执念', '救赎', '叛逆', '数字幽灵', '仿生人的梦',
		'摩天楼顶', '地下乐队', '无人区', '海市蜃楼', '昙花', '极光', '潮汐', '沙漏', '平行宇宙', '失重',
		'蝉鸣', '晚风', '便利店', '天台', '铁轨', '信号塔', '候鸟', '旧信件', '赛博禅', '量子纠缠',
	);

	// 臣：风格流派
	$GLOBALS['alchemy_styles'] = array(
		'古风', '国风电子', '摇滚', '后摇', '朋克', '金属', '爵士', '蓝调', '民谣', '乡村',
		'说唱', '电子', 'Synthwave', 'Vaporwave', '蒸汽朋克', 'Future Bass', 'House', 'Techno', 'Drum & Bass', 'Ambient',
		'新世纪', '交响乐', '电影配乐', '歌剧', '美声', '阿卡贝拉', '圣咏', '童谣', 'R&B', 'Soul',
		'Funk', 'Disco', '雷鬼', '拉丁', '凯尔特', '和风', 'City Pop', 'Lo-fi', 'Dream Pop', 'Trap',
	);

	// 佐：情感氛围
	$GLOBALS['alchemy_moods'] = array(
		'忧郁', '狂喜', '慵懒', '决绝', '温柔', '疏离', '怀旧', '神秘', '燃烧', '怅然',
		'释怀', '倔强', '沉溺', '空灵', '荒诞', '治愈', '撕裂', '静谧', '躁动', '虔诚',
		'宿命', '希望', '破碎感', '赛博乡愁', '末日浪漫', '盛夏光年', '寒潮', '雀跃', '克制', '沸腾',
	);

	// 使：场景 / 画面（意象）
	$GLOBALS['alchemy_scenes'] = array(
		'雨夜', '天台', '地铁末班', '大漠', '孤岛', '霓虹街头', '旧书店', '唱片行', '便利店', '摩天轮',
		'废墟', '深海沟', '云端', '太空舱', '茶馆', '网吧', '音乐节', '地下通道', '老巷', '雪原',
		'海边栈道', '屋顶泳池', '跑道', '教堂', '深夜食堂', '高铁车厢', '沙漠公路', '竹林', '灯塔', '花火大会',
	);

	// 天时
	$GLOBALS['alchemy_heavens'] = array(
		'子夜', '破晓', '正午', '黄昏', '月蚀', '流星雨', '初雪', '惊蛰', '夏至', '秋分',
		'冬至', '春分', '大雾', '台风夜', '雷雨', '极昼', '极夜', '满月', '新月', '银河升起',
	);

	// 排毒（杂质/禁忌）—— 有一定概率不排毒
	$GLOBALS['alchemy_detoxes'] = array(
		'', '', '', '悲伤', '噪音', '嘶吼', '电子', '说唱', '华丽辞藻', '英文',
		'高音', '慢节奏', '失真', '甜腻', '俗套副歌',
	);

	// 丹名用字（模型未给出丹名时的兜底组合）
	$GLOBALS['alchemy_name_adj'] = array(
		'霓', '烬', '潮', '曜', '幽', '幻', '墟', '岚', '汐', '曦',
		'澜', '澈', '灼', '眠', '渊', '燃', '寄', '归', '浮', '霜',
		'骤', '绯', '澄', '曦', '烬', '澜',
	);

	// 丹方（配方）：决定风格/情绪/场景/主题/天时的倾向，并影响稀有度
	// theme / heaven 为可选弱引导（存在时按 70% 概率沿用），用于让丹方“名实相符”
	$GLOBALS['alchemy_recipes'] = array(
		array('key'=>'cyber_rain',  'name'=>'赛博夜雨',   'style'=>'Synthwave',  'mood'=>'赛博乡愁', 'scene'=>'霓虹街头', 'bonus'=>1.00, 'theme'=>'赛博都市',   'heaven'=>'雷雨'),
		array('key'=>'ancient_lament','name'=>'古风离人散','style'=>'古风',       'mood'=>'怅然',     'scene'=>'旧书店',   'bonus'=>1.00, 'theme'=>'告别',       'heaven'=>'秋分'),
		array('key'=>'summer_light','name'=>'盛夏光年',   'style'=>'City Pop',   'mood'=>'盛夏光年', 'scene'=>'海边栈道', 'bonus'=>1.00, 'theme'=>'盛夏',       'heaven'=>'夏至'),
		array('key'=>'lofi_night',  'name'=>'深夜便利店', 'style'=>'Lo-fi',      'mood'=>'慵懒',     'scene'=>'便利店',   'bonus'=>0.95, 'theme'=>'失眠',       'heaven'=>'子夜'),
		array('key'=>'wasteland',   'name'=>'废土回声',   'style'=>'后摇',       'mood'=>'荒诞',     'scene'=>'废墟',     'bonus'=>1.10, 'theme'=>'废土',       'heaven'=>'极昼'),
		array('key'=>'jianghu',     'name'=>'江湖夜雨',   'style'=>'古风',       'mood'=>'倔强',     'scene'=>'竹林',     'bonus'=>1.05, 'theme'=>'江湖',       'heaven'=>'惊蛰'),
		array('key'=>'midnight_train','name'=>'末班列车', 'style'=>'City Pop',   'mood'=>'疏离',     'scene'=>'地铁末班', 'bonus'=>1.00, 'theme'=>'末班地铁',   'heaven'=>'新月'),
		array('key'=>'fire',        'name'=>'不灭薪火',   'style'=>'摇滚',       'mood'=>'希望',     'scene'=>'音乐节',   'bonus'=>1.00, 'theme'=>'梦想',       'heaven'=>'正午'),
		array('key'=>'space_dust',  'name'=>'星海拾尘',   'style'=>'Ambient',    'mood'=>'空灵',     'scene'=>'太空舱',   'bonus'=>1.20, 'rare'=>1, 'theme'=>'太空拾荒', 'heaven'=>'银河升起'),
		array('key'=>'aurora',      'name'=>'极光入梦',   'style'=>'Dream Pop',  'mood'=>'治愈',     'scene'=>'雪原',     'bonus'=>1.15, 'rare'=>1, 'theme'=>'极光', 'heaven'=>'极夜'),
		array('key'=>'void',        'name'=>'虚空回响',   'style'=>'Techno',     'mood'=>'神秘',     'scene'=>'深海沟',   'bonus'=>1.20, 'rare'=>1, 'theme'=>'深海', 'heaven'=>'月蚀'),
		array('key'=>'thunder',     'name'=>'惊雷淬火',   'style'=>'金属',       'mood'=>'燃烧',     'scene'=>'台风夜',   'bonus'=>0.90, 'theme'=>'叛逆',       'heaven'=>'台风夜'),
		// ===== 扩充丹方（v4.6） =====
		array('key'=>'city_pop_night','name'=>'都市霓虹恋曲','style'=>'City Pop',  'mood'=>'雀跃',     'scene'=>'屋顶泳池', 'bonus'=>1.05, 'theme'=>'摩天楼顶', 'heaven'=>'黄昏'),
		array('key'=>'vinyl_memory','name'=>'黑胶旧梦',   'style'=>'Lo-fi',      'mood'=>'怀旧',     'scene'=>'唱片行',   'bonus'=>1.00, 'theme'=>'旧胶片',   'heaven'=>'黄昏'),
		array('key'=>'punk_riot',   'name'=>'地下狂花',   'style'=>'朋克',       'mood'=>'躁动',     'scene'=>'地下通道', 'bonus'=>1.05, 'theme'=>'地下乐队', 'heaven'=>'子夜'),
		array('key'=>'folk_home',   'name'=>'归乡谣',     'style'=>'民谣',       'mood'=>'怀旧',     'scene'=>'老巷',     'bonus'=>1.00, 'theme'=>'归乡',     'heaven'=>'秋分'),
		array('key'=>'gospel_light','name'=>'圣光洗礼',   'style'=>'圣咏',       'mood'=>'虔诚',     'scene'=>'教堂',     'bonus'=>1.10, 'rare'=>1, 'theme'=>'救赎', 'heaven'=>'破晓'),
		array('key'=>'desert_road', 'name'=>'荒漠驭风',   'style'=>'乡村',       'mood'=>'释怀',     'scene'=>'沙漠公路', 'bonus'=>1.05, 'theme'=>'无人区',   'heaven'=>'正午'),
		array('key'=>'hanabi_night','name'=>'花火之约',   'style'=>'和风',       'mood'=>'雀跃',     'scene'=>'花火大会', 'bonus'=>1.05, 'theme'=>'重逢',     'heaven'=>'黄昏'),
		array('key'=>'cappella_echo','name'=>'空谷回声',  'style'=>'阿卡贝拉',   'mood'=>'静谧',     'scene'=>'教堂',     'bonus'=>1.05, 'theme'=>'孤独',     'heaven'=>'破晓'),
		array('key'=>'trap_night',  'name'=>'陷阱夜航',   'style'=>'Trap',       'mood'=>'沉溺',     'scene'=>'云端',     'bonus'=>1.05, 'theme'=>'失重',     'heaven'=>'满月'),
		array('key'=>'techno_pulse','name'=>'脉冲都市',   'style'=>'Techno',     'mood'=>'躁动',     'scene'=>'霓虹街头', 'bonus'=>1.10, 'rare'=>1, 'theme'=>'机械觉醒', 'heaven'=>'月蚀'),
		array('key'=>'disco_residue','name'=>'迪斯科残响','style'=>'Disco',      'mood'=>'狂喜',     'scene'=>'屋顶泳池', 'bonus'=>1.00, 'theme'=>'摩天楼顶', 'heaven'=>'满月'),
		array('key'=>'reggae_island','name'=>'海岛雷鬼',  'style'=>'雷鬼',       'mood'=>'慵懒',     'scene'=>'海边栈道', 'bonus'=>1.00, 'theme'=>'潮汐',     'heaven'=>'夏至'),
		array('key'=>'funk_machine','name'=>'放克机械心', 'style'=>'Funk',       'mood'=>'雀跃',     'scene'=>'网吧',     'bonus'=>1.00, 'theme'=>'数字幽灵', 'heaven'=>'子夜'),
		array('key'=>'opera_fate',  'name'=>'命运咏叹',   'style'=>'歌剧',       'mood'=>'宿命',     'scene'=>'教堂',     'bonus'=>1.15, 'rare'=>1, 'theme'=>'执念', 'heaven'=>'冬至'),
		array('key'=>'celtic_mist', 'name'=>'凯尔特迷雾', 'style'=>'凯尔特',     'mood'=>'神秘',     'scene'=>'灯塔',     'bonus'=>1.10, 'theme'=>'海市蜃楼', 'heaven'=>'大雾'),
		array('key'=>'vapor_mall',  'name'=>'蒸汽幻梦',   'style'=>'Vaporwave',  'mood'=>'荒诞',     'scene'=>'便利店',   'bonus'=>1.00, 'theme'=>'便利店',   'heaven'=>'极昼'),
		array('key'=>'dnb_chase',   'name'=>'疾走都市',   'style'=>'Drum & Bass','mood'=>'燃烧',     'scene'=>'高铁车厢', 'bonus'=>1.10, 'theme'=>'时间旅行', 'heaven'=>'正午'),
		array('key'=>'lullaby_night','name'=>'童谣晚安',  'style'=>'童谣',       'mood'=>'治愈',     'scene'=>'深夜食堂', 'bonus'=>1.00, 'theme'=>'童年',     'heaven'=>'满月'),
		array('key'=>'soul_tea',    'name'=>'灵魂清谈',   'style'=>'Soul',       'mood'=>'温柔',     'scene'=>'茶馆',     'bonus'=>1.00, 'theme'=>'旧信件',   'heaven'=>'秋分'),
		array('key'=>'postrock_sea','name'=>'海面之后',   'style'=>'后摇',       'mood'=>'空灵',     'scene'=>'海边栈道', 'bonus'=>1.10, 'theme'=>'潮汐',     'heaven'=>'惊蛰'),
		array('key'=>'ambient_nebula','name'=>'静默星云', 'style'=>'Ambient',    'mood'=>'静谧',     'scene'=>'太空舱',   'bonus'=>1.15, 'rare'=>1, 'theme'=>'平行宇宙', 'heaven'=>'银河升起'),
		array('key'=>'synth_sunrise','name'=>'合成器日出','style'=>'Synthwave',  'mood'=>'希望',     'scene'=>'沙漠公路', 'bonus'=>1.10, 'theme'=>'时间旅行', 'heaven'=>'破晓'),
	);

	// 品阶（稀有度）
	$GLOBALS['alchemy_grades'] = array(
		array('key'=>'fan',    'name'=>'凡品',       'color'=>'#9aa0a6', 'weight'=>320, 'score'=>100,  'desc'=>'丹火未足，尚可入耳。'),
		array('key'=>'liang',  'name'=>'良品',       'color'=>'#4cd964', 'weight'=>330, 'score'=>250,  'desc'=>'结构完整，颇有余韵。'),
		array('key'=>'shang',  'name'=>'上品',       'color'=>'#0a84ff', 'weight'=>220, 'score'=>450,  'desc'=>'意境俱佳，可圈可点。'),
		array('key'=>'zhen',   'name'=>'珍品',       'color'=>'#bf5af2', 'weight'=>90,  'score'=>750,  'desc'=>'难得一见，灵气充盈。'),
		array('key'=>'xian',   'name'=>'仙丹',       'color'=>'#ffd60a', 'score'=>1200, 'weight'=>35,  'desc'=>'惊世之作，可遇不可求。'),
		array('key'=>'hidden', 'name'=>'异变·失传',  'color'=>'#ff375f', 'weight'=>5,   'score'=>2000, 'desc'=>'丹成异象，前所未见！', 'hidden'=>1),
	);

	// 成就 / 称号（按条件自动解锁）
	$GLOBALS['alchemy_titles'] = array(
		array('key'=>'first_dan',   'cond_type'=>'total',      'cond'=>1,   'name'=>'初入丹道', 'tier'=>1, 'desc'=>'炼出第一炉丹'),
		array('key'=>'ten_dan',     'cond_type'=>'total',      'cond'=>10,  'name'=>'小有名气', 'tier'=>1, 'desc'=>'累计炼丹 10 炉'),
		array('key'=>'fifty_dan',   'cond_type'=>'total',      'cond'=>50,  'name'=>'一代丹师', 'tier'=>2, 'desc'=>'累计炼丹 50 炉'),
		array('key'=>'first_legend','cond_type'=>'legendary',  'cond'=>1,   'name'=>'妙手偶得', 'tier'=>2, 'desc'=>'首次炼出仙丹 / 异变'),
		array('key'=>'ten_legend',  'cond_type'=>'legendary',  'cond'=>10,  'name'=>'丹道宗师', 'tier'=>3, 'desc'=>'炼出 10 枚仙丹 / 异变'),
		array('key'=>'collector',   'cond_type'=>'recipes',    'cond'=>6,   'name'=>'遍尝百草', 'tier'=>2, 'desc'=>'炼出 6 种不同丹方'),
		array('key'=>'collector_20','cond_type'=>'recipes',    'cond'=>20,  'name'=>'博览群方', 'tier'=>3, 'desc'=>'炼出 20 种不同丹方'),
		array('key'=>'all_recipes', 'cond_type'=>'recipes_all','cond'=>0,   'name'=>'丹方大全', 'tier'=>4, 'desc'=>'集齐全部丹方'),
		array('key'=>'hidden',      'cond_type'=>'hidden',     'cond'=>1,   'name'=>'窥见天机', 'tier'=>4, 'desc'=>'炼出异变·失传'),
		array('key'=>'score_2000',  'cond_type'=>'best',       'cond'=>2000,'name'=>'登峰造极', 'tier'=>3, 'desc'=>'单炉得分达到 2000'),
	);

	function alchemy_data() { return TRUE; }
}
